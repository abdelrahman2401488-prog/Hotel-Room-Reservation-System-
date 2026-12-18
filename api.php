<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';

header('Content-Type: application/json; charset=utf-8');
session_start();

const RESERVATION_STATUSES = ['pending', 'confirmed', 'checked-in', 'checked-out', 'cancelled'];
const ROOM_STATUSES = ['available', 'occupied', 'maintenance', 'unavailable'];
const ONLINE_PAYMENT_METHODS = ['card', 'wallet', 'pay_at_hotel'];
const MAX_LOGIN_ATTEMPTS = 5;
const LOGIN_LOCK_SECONDS = 900;   // NFR-5: 15 minutes

function respond($data = [], int $status = 200): void
{
    http_response_code($status);
    echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $message, int $status = 400, array $extra = []): void
{
    global $pdo;
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code($status);
    echo json_encode(array_merge(['ok' => false, 'error' => $message], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

function request_data(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true);
    if (!is_array($data)) {
        fail('Invalid JSON request.');
    }
    return $data;
}

function str_field(array $data, string $key): string
{
    return trim((string) ($data[$key] ?? ''));
}

function store_room_photo(string $imageUrl): ?string
{
    if ($imageUrl === '') return null;
    if (strpos($imageUrl, 'data:') !== 0) {
        if (strlen($imageUrl) > 500) fail('The room photo path is too long.');
        return $imageUrl;
    }

    if (!preg_match('/^data:image\/(jpeg|png|webp);base64,([A-Za-z0-9+\/]+={0,2})$/D', $imageUrl, $matches)) {
        fail('Choose a valid JPG, PNG or WebP room photo.');
    }
    $contents = base64_decode($matches[2], true);
    if ($contents === false || strlen($contents) > 5 * 1024 * 1024) {
        fail('The room photo must be smaller than 5 MB.');
    }
    $image = @getimagesizefromstring($contents);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $mime = $image['mime'] ?? '';
    if (!$image || !isset($extensions[$mime]) || $mime !== 'image/' . $matches[1]) {
        fail('Choose a valid JPG, PNG or WebP room photo.');
    }

    $directory = __DIR__ . '/assets/images/rooms/uploads';
    if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
        fail('The room photo could not be saved.', 500);
    }
    $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    if (@file_put_contents($directory . '/' . $filename, $contents, LOCK_EX) !== strlen($contents)) {
        @unlink($directory . '/' . $filename);
        fail('The room photo could not be saved.', 500);
    }
    return 'assets/images/rooms/uploads/' . $filename;
}

/* ------------------------------------------------------------------
   Session and access control
   ------------------------------------------------------------------ */

/** NFR-5: every request carries the CSRF token that includes/header.php put in the page. */
function require_csrf(): void
{
    $token = (string) ($_SESSION["csrf_token"] ?? "");
    $sent = (string) ($_SERVER["HTTP_X_CSRF_TOKEN"] ?? "");
    if ($token === "" || !hash_equals($token, $sent)) {
        fail("Your page has expired. Reload the page and try again.", 403);
    }
}

function current_user_id(): ?int
{
    return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
}

function current_role(PDO $pdo): ?string
{
    static $cache = [];
    $id = current_user_id();
    if (!$id) return null;
    if (!array_key_exists($id, $cache)) {
        $stmt = $pdo->prepare('SELECT role FROM users WHERE user_id = ? AND is_active = 1');
        $stmt->execute([$id]);
        $role = $stmt->fetchColumn();
        $cache[$id] = $role ? (string) $role : null;
    }
    return $cache[$id];
}

function require_login(PDO $pdo): int
{
    if (!current_user_id() || !current_role($pdo)) {
        fail('Please sign in to continue.', 401);
    }
    return (int) current_user_id();
}

function require_role(PDO $pdo, array $roles): void
{
    $role = current_role($pdo);
    if (!$role) {
        fail('Please sign in to continue.', 401);
    }
    if (!in_array($role, $roles, true)) {
        fail('You do not have permission to perform this action.', 403);
    }
}

function is_hotel_team(PDO $pdo): bool
{
    return in_array(current_role($pdo), ['staff', 'admin'], true);
}

/** Staff and administrators may act on any booking; a guest only on their own. */
function require_reservation_access(PDO $pdo, array $reservation): void
{
    $userId = require_login($pdo);
    if (is_hotel_team($pdo)) return;
    if ((int) ($reservation['user_id'] ?? 0) !== $userId) {
        fail('You do not have permission to access this booking.', 403);
    }
}

function log_activity(PDO $pdo, string $action, string $reference, string $description): void
{
    $userId = current_user_id();
    $role = $userId ? current_role($pdo) : null;
    $stmt = $pdo->prepare('INSERT INTO activity_log (action, reference, description, actor_user_id, actor_role)
        VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([$action, $reference, $description, $role ? $userId : null, $role ?? 'public']);
}

/* ------------------------------------------------------------------
   Rows (numbers are returned as numbers, not strings)
   ------------------------------------------------------------------ */

function settings(PDO $pdo): array
{
    $rows = $pdo->query('SELECT setting_key, setting_value FROM settings')->fetchAll();
    $result = [];
    foreach ($rows as $row) {
        $result[$row['setting_key']] = is_numeric($row['setting_value'])
            ? (float) $row['setting_value']
            : $row['setting_value'];
    }
    return $result;
}

function room_row(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT room_id, room_number, room_type, title, description, floor,
        capacity, bed_type, size_sqm, room_view AS view, price_per_night, status,
        image_url, image_alt, created_at, updated_at FROM rooms WHERE room_id = ?');
    $stmt->execute([$id]);
    $room = $stmt->fetch();
    if (!$room) return null;
    $amenities = $pdo->prepare('SELECT amenity FROM room_amenities WHERE room_id = ? ORDER BY amenity');
    $amenities->execute([$id]);
    $room['amenities'] = array_column($amenities->fetchAll(), 'amenity');
    $gallery = $pdo->prepare('SELECT image_url AS url, image_alt AS alt FROM room_gallery WHERE room_id = ? ORDER BY sort_order, gallery_id');
    $gallery->execute([$id]);
    $room['gallery'] = $gallery->fetchAll();
    $room['room_id'] = (int) $room['room_id'];
    $room['floor'] = $room['floor'] === null ? null : (int) $room['floor'];
    $room['capacity'] = (int) $room['capacity'];
    $room['size_sqm'] = $room['size_sqm'] === null ? null : (float) $room['size_sqm'];
    $room['price_per_night'] = (float) $room['price_per_night'];
    return $room;
}

function reservation_row(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM reservations WHERE reservation_id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) return null;
    foreach (['reservation_id', 'user_id', 'room_id', 'num_guests'] as $key) {
        $row[$key] = $row[$key] === null ? null : (int) $row[$key];
    }
    $row['total_price'] = (float) $row['total_price'];
    $row['nights'] = nights_between($row['check_in_date'], $row['check_out_date']);
    $row['room'] = room_row($pdo, (int) $row['room_id']);
    return $row;
}

function payment_row(?array $p): ?array
{
    if (!$p) return null;
    foreach (['payment_id', 'reservation_id'] as $key) $p[$key] = (int) $p[$key];
    $p['amount'] = (float) $p['amount'];
    $p['refund_amount'] = (float) ($p['refund_amount'] ?? 0);
    return $p;
}

function payment_by_id(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM payments WHERE payment_id = ?');
    $stmt->execute([$id]);
    return payment_row($stmt->fetch() ?: null);
}

function pricing_rule_row(?array $r): ?array
{
    if (!$r) return null;
    $r['rule_id'] = (int) $r['rule_id'];
    $r['adjustment_percent'] = (float) $r['adjustment_percent'];
    $r['is_active'] = (int) $r['is_active'];
    if (array_key_exists('created_by', $r)) $r['created_by'] = $r['created_by'] === null ? null : (int) $r['created_by'];
    return $r;
}

function pricing_rule_by_id(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM pricing_rules WHERE rule_id = ?');
    $stmt->execute([$id]);
    return pricing_rule_row($stmt->fetch() ?: null);
}

function room_type_row(?array $t): ?array
{
    if (!$t) return null;
    $t['base_price'] = (float) $t['base_price'];
    return $t;
}

function review_by_id(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM reviews WHERE review_id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) return null;
    foreach (['review_id', 'reservation_id', 'user_id', 'room_id', 'rating'] as $key) {
        $row[$key] = $row[$key] === null ? null : (int) $row[$key];
    }
    return $row;
}

function row_by_id(PDO $pdo, string $table, string $key, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM `' . $table . '` WHERE `' . $key . '` = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** Finds a reservation by booking reference or numeric id; fails with 404. */
function find_reservation(PDO $pdo, $refOrId): array
{
    $ref = trim((string) $refOrId);
    $stmt = preg_match('/^\d+$/', $ref)
        ? $pdo->prepare('SELECT reservation_id FROM reservations WHERE reservation_id = ?')
        : $pdo->prepare('SELECT reservation_id FROM reservations WHERE booking_reference = ?');
    $stmt->execute([preg_match('/^\d+$/', $ref) ? $ref : strtoupper($ref)]);
    $id = (int) $stmt->fetchColumn();
    if (!$id) fail('Booking not found.', 404);
    return reservation_row($pdo, $id);
}

/* ------------------------------------------------------------------
   Business rules
   ------------------------------------------------------------------ */

function nights_between(string $checkIn, string $checkOut): int
{
    $in = new DateTimeImmutable($checkIn);
    $out = new DateTimeImmutable($checkOut);
    return (int) $in->diff($out)->format('%r%a');
}

function valid_date(string $value): bool
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $d !== false && $d->format('Y-m-d') === $value;
}

function quote_room(PDO $pdo, array $room, string $checkIn, string $checkOut): array
{
    $nights = nights_between($checkIn, $checkOut);
    $cfg = settings($pdo);
    $base = (float) $room['price_per_night'];
    $nightly = [];
    $adjusted = 0.0;
    $stmt = $pdo->prepare('SELECT adjustment_percent FROM pricing_rules
        WHERE is_active = 1 AND (room_type = ? OR room_type = ?) AND ? BETWEEN start_date AND end_date');
    for ($i = 0; $i < $nights; $i++) {
        $night = (new DateTimeImmutable($checkIn))->modify('+' . $i . ' days')->format('Y-m-d');
        $stmt->execute([$room['room_type'], 'all', $night]);
        $percent = array_sum(array_map('floatval', array_column($stmt->fetchAll(), 'adjustment_percent')));
        $rate = round($base * (1 + $percent / 100), 2);
        $adjusted += $rate;
        $nightly[] = ['date' => $night, 'rate' => $rate, 'percent' => $percent];
    }
    $subtotal = $base * $nights;
    $adjustments = round($adjusted - $subtotal, 2);
    $serviceRate = (float) ($cfg['service_rate'] ?? 0.12);
    $taxRate = (float) ($cfg['tax_rate'] ?? 0.14);
    $serviceFee = round($adjusted * $serviceRate, 2);
    $tax = round(($adjusted + $serviceFee) * $taxRate, 2);
    return [
        'nights' => $nights,
        'nightly' => $nightly,
        'base_rate' => $base,
        'average_rate' => $base,
        'subtotal' => $subtotal,
        'adjustments' => $adjustments,
        'service_rate' => $serviceRate,
        'service_fee' => $serviceFee,
        'tax_rate' => $taxRate,
        'tax' => $tax,
        'total' => round($adjusted + $serviceFee + $tax, 2)
    ];
}

function available(PDO $pdo, int $roomId, string $checkIn, string $checkOut, ?int $exclude = null): bool
{
    $sql = 'SELECT COUNT(*) FROM reservations
        WHERE room_id = ? AND status NOT IN ("cancelled","checked-out")
        AND check_in_date < ? AND check_out_date > ?';
    $params = [$roomId, $checkOut, $checkIn];
    if ($exclude) {
        $sql .= ' AND reservation_id <> ?';
        $params[] = $exclude;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn() === 0;
}

function validate_stay(string $checkIn, string $checkOut, bool $allowPast = false): ?string
{
    if (!valid_date($checkIn) || !valid_date($checkOut)) {
        return 'Enter valid stay dates.';
    }
    $today = date('Y-m-d');
    if (!$allowPast && $checkIn < $today) return 'Check-in cannot be in the past.';
    if ($checkIn > date('Y-m-d', strtotime('+365 days'))) return 'Bookings can be made up to 365 days in advance.';
    if ($checkOut <= $checkIn) return 'Check-out must be after check-in.';
    if (nights_between($checkIn, $checkOut) > 30) return 'Stays are limited to 30 nights.';
    return null;
}

/** Locks the room row so two bookings for the same room are checked one after the other. */
function lock_room(PDO $pdo, int $roomId): ?array
{
    $stmt = $pdo->prepare('SELECT room_id FROM rooms WHERE room_id = ? FOR UPDATE');
    $stmt->execute([$roomId]);
    return $stmt->fetchColumn() ? room_row($pdo, $roomId) : null;
}

/**
 * Cancellation terms; the same rule as HRS.pricing.cancellation() in the browser:
 * free until free_cancellation_hours before check-in, afterwards one night is charged.
 */
function cancellation_terms(PDO $pdo, array $r): array
{
    $cfg = settings($pdo);
    $hour = (int) explode(':', (string) ($cfg['check_in_time'] ?? '14:00'))[0];
    $checkIn = (new DateTimeImmutable($r['check_in_date']))->setTime($hour, 0)->getTimestamp();
    $hours = ($checkIn - time()) / 3600;
    $nights = max(1, (int) $r['nights']);
    $free = $hours >= (float) ($cfg['free_cancellation_hours'] ?? 48);
    $total = (float) $r['total_price'];
    $fee = $free ? 0.0 : round($total / $nights, 2);
    $paid = $r['payment_status'] === 'paid';
    return [
        'hours_until_check_in' => (int) round($hours),
        'free_cancellation' => $free,
        'cancellation_fee' => $fee,
        'refund_amount' => $paid ? max(0.0, round($total - $fee, 2)) : 0.0,
        'paid' => $paid
    ];
}

function next_booking_reference(PDO $pdo): string
{
    $max = $pdo->query('SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(booking_reference,"-",-1) AS UNSIGNED)),10240) FROM reservations')->fetchColumn();
    return 'HRS-' . ((int) $max + 1);
}

/* ------------------------------------------------------------------
   Sample data
   ------------------------------------------------------------------ */

function seed_database(PDO $pdo, array $mock): void
{
    // Only the three published demo accounts may sign in, with fixed roles.
    // Every other sample user is a guest with a random password nobody knows.
    $demoAccounts = [
        'admin@example.com' => ['Admin@2026', 'admin'],
        'staff@example.com' => ['Staff@2026', 'staff'],
        'guest@example.com' => ['Guest@2026', 'guest']
    ];

    $pdo->beginTransaction();
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach (['activity_log','payments','reviews','reservations','room_gallery','room_amenities','rooms','pricing_rules','room_types','settings','users','complaints','service_requests'] as $table) {
            $pdo->exec('DELETE FROM `' . $table . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');

        $stmt = $pdo->prepare('INSERT INTO room_types (room_type,label,base_price,description) VALUES (?,?,?,?)');
        foreach ($mock['room_types'] ?? [] as $t) $stmt->execute([$t['room_type'],$t['label'],$t['base_price'],$t['description'] ?? null]);

        $userStmt = $pdo->prepare('INSERT INTO users (user_id,full_name,email,phone,password_hash,role,is_active,created_at)
            VALUES (?,?,?,?,?,?,1,?)');
        foreach ($mock['users'] ?? [] as $u) {
            $email = strtolower((string) $u['email']);
            [$password, $role] = $demoAccounts[$email] ?? [bin2hex(random_bytes(16)), 'guest'];
            $userStmt->execute([$u['user_id'],$u['full_name'],$email,$u['phone'] ?? null,password_hash($password,PASSWORD_DEFAULT),$role,$u['created_at'] ?? date('Y-m-d H:i:s')]);
        }

        $roomStmt = $pdo->prepare('INSERT INTO rooms (room_id,room_number,room_type,title,description,floor,capacity,bed_type,size_sqm,room_view,price_per_night,status,image_url,image_alt)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $amenityStmt = $pdo->prepare('INSERT INTO room_amenities (room_id,amenity) VALUES (?,?)');
        $galleryStmt = $pdo->prepare('INSERT INTO room_gallery (room_id,image_url,image_alt,sort_order) VALUES (?,?,?,?)');
        foreach ($mock['rooms'] ?? [] as $r) {
            $roomStmt->execute([$r['room_id'],$r['room_number'],$r['room_type'],$r['title'],$r['description'] ?? null,$r['floor'] ?? null,$r['capacity'],$r['bed_type'] ?? null,$r['size_sqm'] ?? null,$r['view'] ?? null,$r['price_per_night'],$r['status'],$r['image_url'] ?? null,$r['image_alt'] ?? null]);
            foreach ($r['amenities'] ?? [] as $amenity) $amenityStmt->execute([$r['room_id'],$amenity]);
            foreach ($r['gallery'] ?? [] as $i => $image) $galleryStmt->execute([$r['room_id'],$image['url'],$image['alt'] ?? null,$i]);
        }

        $ruleStmt = $pdo->prepare('INSERT INTO pricing_rules (rule_id,name,room_type,start_date,end_date,adjustment_percent,is_active)
            VALUES (?,?,?,?,?,?,?)');
        foreach ($mock['pricing_rules'] ?? [] as $r) $ruleStmt->execute([$r['rule_id'],$r['name'],$r['room_type'],$r['start_date'],$r['end_date'],$r['adjustment_percent'],$r['is_active'] ? 1 : 0]);

        $settingStmt = $pdo->prepare('INSERT INTO settings (setting_key,setting_value) VALUES (?,?)');
        foreach ($mock['settings'] ?? [] as $key => $value) $settingStmt->execute([$key,(string) $value]);

        $reservationStmt = $pdo->prepare('INSERT INTO reservations (reservation_id,booking_reference,user_id,room_id,guest_name,guest_email,guest_phone,
            check_in_date,check_out_date,num_guests,special_requests,status,payment_status,total_price,created_at,cancellation_reason)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $paymentStmt = $pdo->prepare('INSERT INTO payments (reservation_id,amount,payment_method,card_last4,transaction_ref,status,paid_at,refund_amount)
            VALUES (?,?,?,?,?,?,?,?)');
        foreach ($mock['reservations'] ?? [] as $r) {
            $room = room_row($pdo,(int)$r['room_id']);
            $quote = quote_room($pdo,$room,$r['check_in_date'],$r['check_out_date']);
            $reservationStmt->execute([$r['reservation_id'],$r['booking_reference'],$r['user_id'] ?? null,$r['room_id'],$r['guest_name'],$r['guest_email'],$r['guest_phone'] ?? null,$r['check_in_date'],$r['check_out_date'],$r['num_guests'],$r['special_requests'] ?? null,$r['status'],$r['payment_status'],$quote['total'],$r['created_at'] ?? date('Y-m-d H:i:s'),$r['cancellation_reason'] ?? null]);
            if (in_array($r['payment_status'],['paid','refunded'],true)) {
                $paymentStmt->execute([$r['reservation_id'],$quote['total'],'card','4242','DEMO-TXN-'.$r['reservation_id'],$r['payment_status'],$r['created_at'] ?? date('Y-m-d H:i:s'),$r['payment_status']==='refunded'?$quote['total']:0]);
            }
        }

        $reviewStmt = $pdo->prepare('INSERT INTO reviews (review_id,reservation_id,user_id,room_id,guest_name,rating,title,comment,status,created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?)');
        foreach ($mock['reviews'] ?? [] as $r) $reviewStmt->execute([$r['review_id'],$r['reservation_id'] ?? null,$r['user_id'] ?? null,$r['room_id'],$r['guest_name'],$r['rating'],$r['title'],$r['comment'],$r['status'],$r['created_at']]);

        $serviceStmt = $pdo->prepare('INSERT INTO service_requests (request_id,room_number,guest_name,request_type,details,priority,status,assigned_to,created_at)
            VALUES (?,?,?,?,?,?,?,?,?)');
        foreach ($mock['service_requests'] ?? [] as $r) $serviceStmt->execute([$r['request_id'],$r['room_number'],$r['guest_name'] ?? null,$r['request_type'],$r['details'],$r['priority'],$r['status'],$r['assigned_to'] ?? null,$r['created_at']]);

        $complaintStmt = $pdo->prepare('INSERT INTO complaints (complaint_id,booking_reference,guest_name,room_number,category,subject,description,priority,status,resolution_notes,created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($mock['complaints'] ?? [] as $r) $complaintStmt->execute([$r['complaint_id'],$r['booking_reference'] ?? null,$r['guest_name'],$r['room_number'] ?? null,$r['category'],$r['subject'],$r['description'],$r['priority'],$r['status'],$r['resolution_notes'] ?? null,$r['created_at']]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/* ------------------------------------------------------------------
   Front controller
   ------------------------------------------------------------------ */

$action = $_GET['action'] ?? '';
require_csrf();
$data = request_data();

try {
    switch ($action) {
        case 'seed':
            // Fills an empty database with the sample data on the first visit.
            $count = (int) $pdo->query('SELECT COUNT(*) FROM rooms')->fetchColumn();
            if ($count === 0) seed_database($pdo, $data['mock'] ?? []);
            respond(['seeded' => $count === 0]);

        case 'resetDemoData':
            require_role($pdo, ['admin']);
            seed_database($pdo, $data['mock'] ?? []);
            respond(['reset' => true]);

        /* ---------- Settings and activity log ---------- */

        case 'getSettings':
            respond(settings($pdo));

        case 'saveSettings':
            require_role($pdo, ['admin']);
            foreach (['check_in_time', 'check_out_time'] as $key) {
                if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', str_field($data, $key))) fail('Enter a valid time (HH:MM).', 400, ['field' => $key]);
            }
            if (!in_array(str_field($data, 'currency'), ['EGP', 'USD', 'EUR'], true)) fail('Choose a supported currency.', 400, ['field' => 'currency']);
            $stmt = $pdo->prepare('INSERT INTO settings (setting_key,setting_value,updated_by) VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),updated_by=VALUES(updated_by)');
            foreach (['check_in_time', 'check_out_time', 'currency'] as $key) $stmt->execute([$key, str_field($data, $key), current_user_id()]);
            log_activity($pdo, 'price.settings', 'Hotel settings', 'Hotel settings updated.');
            respond(settings($pdo));

        case 'getActivityLog':
            require_role($pdo, ['admin']);
            $sql = 'SELECT log_id,action,reference,description,actor_user_id,actor_role,created_at FROM activity_log';
            $params = [];
            if (!empty($data['category'])) {
                $sql .= ' WHERE action LIKE ?';
                $params[] = str_replace(['%', '_'], ['\\%', '\\_'], (string) $data['category']) . '.%';
            }
            $sql .= ' ORDER BY created_at DESC, log_id DESC LIMIT 500';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            respond($stmt->fetchAll());

        /* ---------- Accounts ---------- */

        case 'getLoginLock':
            $until = (int) ($_SESSION['login_locked_until'] ?? 0);
            respond(['locked' => $until > time() * 1000, 'locked_until' => $until, 'failures' => (int) ($_SESSION['login_failures'] ?? 0), 'max_attempts' => MAX_LOGIN_ATTEMPTS, 'lock_minutes' => LOGIN_LOCK_SECONDS / 60]);

        case 'authenticate':
            // NFR-5: 5 wrong passwords lock sign-in for 15 minutes. The lock is kept
            // both in the session and on the account, so clearing cookies does not reset it.
            $email = strtolower(str_field($data, 'email'));
            $password = (string) ($data['password'] ?? '');
            $sessionUntil = (int) ($_SESSION['login_locked_until'] ?? 0);
            if ($sessionUntil > time() * 1000) fail('Too many failed sign-in attempts. Try again later.', 400, ['locked' => true, 'locked_until' => $sessionUntil]);
            $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? AND is_active = 1');
            $stmt->execute([$email]);
            $user = $stmt->fetch();
            if ($user && $user['locked_until'] !== null && strtotime($user['locked_until']) > time()) {
                $until = strtotime($user['locked_until']) * 1000;
                fail('Too many failed sign-in attempts. Try again later.', 400, ['locked' => true, 'locked_until' => $until]);
            }
            if (!$user || !password_verify($password, $user['password_hash'])) {
                $failures = (int) ($_SESSION['login_failures'] ?? 0) + 1;
                $accountFailures = $user ? (int) $user['failed_logins'] + 1 : 0;
                if ($user) {
                    $locked = $accountFailures >= MAX_LOGIN_ATTEMPTS;
                    $pdo->prepare('UPDATE users SET failed_logins = ?, locked_until = ? WHERE user_id = ?')
                        ->execute([$locked ? 0 : $accountFailures, $locked ? date('Y-m-d H:i:s', time() + LOGIN_LOCK_SECONDS) : null, $user['user_id']]);
                }
                if ($failures >= MAX_LOGIN_ATTEMPTS || $accountFailures >= MAX_LOGIN_ATTEMPTS) {
                    $until = (time() + LOGIN_LOCK_SECONDS) * 1000;
                    $_SESSION['login_locked_until'] = $until;
                    $_SESSION['login_failures'] = 0;
                    fail('Too many failed sign-in attempts. Sign-in is locked for 15 minutes.', 400, ['locked' => true, 'locked_until' => $until]);
                }
                $_SESSION['login_failures'] = $failures;
                fail('Incorrect email or password.', 400, ['field' => 'password']);
            }
            $pdo->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL WHERE user_id = ?')->execute([$user['user_id']]);
            session_regenerate_id(true);
            $_SESSION['login_failures'] = 0;
            $_SESSION['login_locked_until'] = 0;
            $_SESSION['user_id'] = (int) $user['user_id'];
            unset($user['password_hash'], $user['failed_logins'], $user['locked_until']);
            respond($user);

        case 'getUser':
            $me = require_login($pdo);
            $id = (int) ($data['user_id'] ?? 0);
            if ($id !== $me && !is_hotel_team($pdo)) fail('You do not have permission to view this account.', 403);
            $stmt = $pdo->prepare('SELECT user_id,full_name,email,phone,role,is_active,created_at FROM users WHERE user_id = ?');
            $stmt->execute([$id]);
            $user = $stmt->fetch();
            if (!$user) fail('User not found.', 404);
            respond($user);

        case 'createUser':
            $email = strtolower(str_field($data, 'email'));
            $fullName = str_field($data, 'full_name');
            $password = (string) ($data['password'] ?? '');
            if ($fullName === '') fail('Enter your full name.', 400, ['field' => 'full_name']);
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Enter a valid email.', 400, ['field' => 'email']);
            if (strlen($password) < 8 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
                fail('Use at least 8 characters with letters and numbers.', 400, ['field' => 'password']);
            }
            $stmt = $pdo->prepare('SELECT user_id FROM users WHERE email = ?');
            $stmt->execute([$email]);
            if ($stmt->fetch()) fail('An account with this email already exists.', 400, ['field' => 'email']);
            $stmt = $pdo->prepare('INSERT INTO users (full_name,email,phone,password_hash,role) VALUES (?,?,?,?,\'guest\')');
            $stmt->execute([$fullName, $email, str_field($data, 'phone'), password_hash($password, PASSWORD_DEFAULT)]);
            $id = (int) $pdo->lastInsertId();
            session_regenerate_id(true);
            $_SESSION['user_id'] = $id;
            $stmt = $pdo->prepare('SELECT user_id,full_name,email,phone,role,is_active,created_at FROM users WHERE user_id = ?');
            $stmt->execute([$id]);
            respond($stmt->fetch());

        case 'logout':
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
            }
            session_destroy();
            respond(['logged_out' => true]);

        /* ---------- Rooms ---------- */

        case 'getRooms':
            $rooms = $pdo->query('SELECT room_id FROM rooms ORDER BY room_number')->fetchAll();
            $checkIn = str_field($data, 'check_in');
            $checkOut = str_field($data, 'check_out');
            $filterDates = valid_date($checkIn) && valid_date($checkOut) && $checkOut > $checkIn;
            $result = [];
            foreach ($rooms as $r) {
                $room = room_row($pdo, (int) $r['room_id']);
                if (!empty($data['room_type']) && $room['room_type'] !== $data['room_type']) continue;
                if (!empty($data['status']) && $room['status'] !== $data['status']) continue;
                if (!empty($data['guests']) && $room['capacity'] < (int) $data['guests']) continue;
                if (!empty($data['min_price']) && $room['price_per_night'] < (float) $data['min_price']) continue;
                if (!empty($data['max_price']) && $room['price_per_night'] > (float) $data['max_price']) continue;
                if (!empty($data['query'])) {
                    $haystack = strtolower($room['room_number'] . ' ' . $room['title'] . ' ' . $room['room_type'] . ' ' . $room['view']);
                    if (strpos($haystack, strtolower((string) $data['query'])) === false) continue;
                }
                if (!empty($data['amenities']) && is_array($data['amenities']) && array_diff($data['amenities'], $room['amenities'])) continue;
                if ($filterDates && !available($pdo, $room['room_id'], $checkIn, $checkOut)) continue;
                if (!empty($data['bookable']) && $room['status'] === 'maintenance') continue;
                $result[] = $room;
            }
            $sort = $data['sort'] ?? 'number';
            usort($result, function ($a, $b) use ($sort) {
                if ($sort === 'price_asc') return $a['price_per_night'] <=> $b['price_per_night'];
                if ($sort === 'price_desc') return $b['price_per_night'] <=> $a['price_per_night'];
                if ($sort === 'capacity') return $b['capacity'] <=> $a['capacity'];
                if ($sort === 'size') return $b['size_sqm'] <=> $a['size_sqm'];
                return strcmp($a['room_number'], $b['room_number']);
            });
            respond($result);

        case 'getRoom':
            $room = room_row($pdo, (int) ($data['id'] ?? 0));
            if (!$room) fail('Room not found.', 404);
            respond($room);

        case 'saveRoom':
            require_role($pdo, ['admin']);
            $id = (int) ($data['room_id'] ?? 0);
            foreach (['room_number', 'room_type', 'title'] as $key) {
                if (str_field($data, $key) === '') fail('This field is required.', 400, ['field' => $key]);
            }
            if ((int) ($data['capacity'] ?? 0) < 1) fail('Capacity must be at least 1.', 400, ['field' => 'capacity']);
            if (!is_numeric($data['price_per_night'] ?? null) || (float) $data['price_per_night'] < 0) fail('Enter a valid nightly price.', 400, ['field' => 'price_per_night']);
            if (!in_array($data['status'] ?? '', ROOM_STATUSES, true)) fail('Choose a valid status.', 400, ['field' => 'status']);
            if ($id && !room_row($pdo, $id)) fail('Room not found.', 404);
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM rooms WHERE room_number = ? AND room_id <> ?');
            $stmt->execute([str_field($data, 'room_number'), $id]);
            if ((int) $stmt->fetchColumn()) fail('Another room already uses this number.', 400, ['field' => 'room_number']);
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM room_types WHERE room_type = ?');
            $stmt->execute([str_field($data, 'room_type')]);
            if (!(int) $stmt->fetchColumn()) fail('Choose a valid room type.', 400, ['field' => 'room_type']);
            $imageUrl = store_room_photo(trim((string) ($data['image_url'] ?? '')));
            $params = [str_field($data, 'room_number'), str_field($data, 'room_type'), str_field($data, 'title'), $data['description'] ?? '', ($data['floor'] ?? '') === '' ? null : (int) $data['floor'], (int) $data['capacity'], $data['bed_type'] ?? null, ($data['size_sqm'] ?? '') === '' ? null : (float) $data['size_sqm'], $data['view'] ?? null, round((float) $data['price_per_night'], 2), $data['status'], $imageUrl, $data['image_alt'] ?? null];
            $pdo->beginTransaction();
            if ($id) {
                $stmt = $pdo->prepare('UPDATE rooms SET room_number=?,room_type=?,title=?,description=?,floor=?,capacity=?,bed_type=?,size_sqm=?,room_view=?,price_per_night=?,status=?,image_url=?,image_alt=? WHERE room_id=?');
                $stmt->execute(array_merge($params, [$id]));
            } else {
                $stmt = $pdo->prepare('INSERT INTO rooms (room_number,room_type,title,description,floor,capacity,bed_type,size_sqm,room_view,price_per_night,status,image_url,image_alt) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $stmt->execute($params);
                $id = (int) $pdo->lastInsertId();
            }
            $pdo->prepare('DELETE FROM room_amenities WHERE room_id=?')->execute([$id]);
            $amenity = $pdo->prepare('INSERT INTO room_amenities (room_id,amenity) VALUES (?,?)');
            foreach (array_unique(array_map('strval', (array) ($data['amenities'] ?? []))) as $a) $amenity->execute([$id, $a]);
            log_activity($pdo, 'room.saved', 'Room ' . str_field($data, 'room_number'), 'Room details saved (EGP ' . number_format((float) $data['price_per_night'], 2) . ' per night).');
            $pdo->commit();
            respond(room_row($pdo, $id));

        case 'deleteRoom':
            require_role($pdo, ['admin']);
            $id = (int) ($data['id'] ?? 0);
            $room = room_row($pdo, $id);
            if (!$room) fail('Room not found.', 404);
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM reservations WHERE room_id=? AND status IN ("pending","confirmed","checked-in")');
            $stmt->execute([$id]);
            if ((int) $stmt->fetchColumn()) fail('This room has active reservations.');
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM reservations WHERE room_id=?');
            $stmt->execute([$id]);
            if ((int) $stmt->fetchColumn()) fail('This room has past bookings, so it is kept for the records. Set its status to unavailable instead.');
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM rooms WHERE room_id=?')->execute([$id]);
            log_activity($pdo, 'room.deleted', 'Room ' . $room['room_number'], 'Room deleted.');
            $pdo->commit();
            respond(['deleted' => true]);

        case 'updateRoomStatus':
            require_role($pdo, ['admin', 'staff']);
            $id = (int) ($data['id'] ?? 0);
            $status = (string) ($data['status'] ?? '');
            if (!in_array($status, ROOM_STATUSES, true)) fail('Choose a valid room status.');
            $room = room_row($pdo, $id);
            if (!$room) fail('Room not found.', 404);
            $pdo->prepare('UPDATE rooms SET status=? WHERE room_id=?')->execute([$status, $id]);
            log_activity($pdo, 'room.status', 'Room ' . $room['room_number'], 'Room status changed from ' . $room['status'] . ' to ' . $status . '.');
            respond(room_row($pdo, $id));

        /* ---------- Pricing ---------- */

        case 'getRoomTypes':
            respond(array_map('room_type_row', $pdo->query('SELECT * FROM room_types ORDER BY room_type')->fetchAll()));

        case 'saveRoomTypeRate':
            require_role($pdo, ['admin']);
            $roomType = str_field($data, 'roomType');
            $basePrice = $data['basePrice'] ?? null;
            if (!is_numeric($basePrice) || (float) $basePrice < 0) fail('Enter a valid base rate.', 400, ['field' => 'base_price']);
            $basePrice = round((float) $basePrice, 2);
            $stmt = $pdo->prepare('SELECT * FROM room_types WHERE room_type=?');
            $stmt->execute([$roomType]);
            $type = $stmt->fetch();
            if (!$type) fail('Room type not found.', 404);
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE room_types SET base_price=? WHERE room_type=?')->execute([$basePrice, $roomType]);
            $updated = 0;
            if (!empty($data['applyToRooms'])) {
                $stmt = $pdo->prepare('UPDATE rooms SET price_per_night=? WHERE room_type=?');
                $stmt->execute([$basePrice, $roomType]);
                $updated = $stmt->rowCount();
            }
            log_activity($pdo, 'price.base_rate', $type['label'], 'Base rate changed from EGP ' . number_format((float) $type['base_price'], 2) . ' to EGP ' . number_format($basePrice, 2) . ($updated ? ' (' . $updated . ' rooms updated).' : '.'));
            $pdo->commit();
            $stmt = $pdo->prepare('SELECT * FROM room_types WHERE room_type=?');
            $stmt->execute([$roomType]);
            respond(['room_type' => room_type_row($stmt->fetch()), 'rooms_updated' => $updated]);

        case 'getPricingRules':
            respond(array_map('pricing_rule_row', $pdo->query('SELECT rule_id,name,room_type,start_date,end_date,adjustment_percent,is_active FROM pricing_rules ORDER BY start_date')->fetchAll()));

        case 'savePricingRule':
            require_role($pdo, ['admin']);
            $r = is_array($data['rule'] ?? null) ? $data['rule'] : $data;
            $id = (int) ($r['rule_id'] ?? 0);
            $name = str_field($r, 'name');
            $roomType = str_field($r, 'room_type') ?: 'all';
            $start = str_field($r, 'start_date');
            $end = str_field($r, 'end_date');
            if ($name === '') fail('Enter a name for the rule.', 400, ['field' => 'name']);
            if (!valid_date($start)) fail('Enter a valid start date.', 400, ['field' => 'start_date']);
            if (!valid_date($end) || $end < $start) fail('The end date must be on or after the start date.', 400, ['field' => 'end_date']);
            if (!is_numeric($r['adjustment_percent'] ?? null) || (float) $r['adjustment_percent'] < -100 || (float) $r['adjustment_percent'] > 500) {
                fail('Enter an adjustment between -100% and 500%.', 400, ['field' => 'adjustment_percent']);
            }
            if ($roomType !== 'all') {
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM room_types WHERE room_type = ?');
                $stmt->execute([$roomType]);
                if (!(int) $stmt->fetchColumn()) fail('Choose a valid room type.', 400, ['field' => 'room_type']);
            }
            if ($id && !pricing_rule_by_id($pdo, $id)) fail('Pricing rule not found.', 404);
            $params = [$name, $roomType, $start, $end, (float) $r['adjustment_percent'], !empty($r['is_active']) ? 1 : 0];
            $pdo->beginTransaction();
            if ($id) {
                $pdo->prepare('UPDATE pricing_rules SET name=?,room_type=?,start_date=?,end_date=?,adjustment_percent=?,is_active=? WHERE rule_id=?')
                    ->execute(array_merge($params, [$id]));
            } else {
                $pdo->prepare('INSERT INTO pricing_rules (name,room_type,start_date,end_date,adjustment_percent,is_active,created_by) VALUES (?,?,?,?,?,?,?)')
                    ->execute(array_merge($params, [current_user_id()]));
                $id = (int) $pdo->lastInsertId();
            }
            $pct = (float) $r['adjustment_percent'];
            log_activity($pdo, 'price.rule_saved', $name, 'Seasonal rule ' . ($pct > 0 ? '+' : '') . $pct . '% for ' . $roomType . ', ' . $start . ' to ' . $end . '.');
            $pdo->commit();
            respond(pricing_rule_by_id($pdo, $id));

        case 'togglePricingRule':
            require_role($pdo, ['admin']);
            $id = (int) ($data['id'] ?? 0);
            $rule = pricing_rule_by_id($pdo, $id);
            if (!$rule) fail('Pricing rule not found.', 404);
            $pdo->prepare('UPDATE pricing_rules SET is_active=NOT is_active WHERE rule_id=?')->execute([$id]);
            log_activity($pdo, 'price.rule_toggled', $rule['name'], 'Seasonal rule ' . ($rule['is_active'] ? 'paused.' : 'activated.'));
            respond(pricing_rule_by_id($pdo, $id));

        case 'deletePricingRule':
            require_role($pdo, ['admin']);
            $id = (int) ($data['id'] ?? 0);
            $rule = pricing_rule_by_id($pdo, $id);
            if (!$rule) fail('Pricing rule not found.', 404);
            $pdo->prepare('DELETE FROM pricing_rules WHERE rule_id=?')->execute([$id]);
            log_activity($pdo, 'price.rule_deleted', $rule['name'], 'Seasonal rule deleted.');
            respond(['deleted' => true]);

        case 'quote':
            $room = room_row($pdo, (int) ($data['roomId'] ?? 0));
            if (!$room) fail('Room not found.', 404);
            $checkIn = str_field($data, 'checkIn');
            $checkOut = str_field($data, 'checkOut');
            if (!valid_date($checkIn) || !valid_date($checkOut) || $checkOut <= $checkIn) fail('Enter valid stay dates.');
            if (nights_between($checkIn, $checkOut) > 30) fail('Stays are limited to 30 nights.');
            respond(quote_room($pdo, $room, $checkIn, $checkOut));

        case 'isAvailable':
            $room = room_row($pdo, (int) ($data['roomId'] ?? 0));
            $checkIn = str_field($data, 'checkIn');
            $checkOut = str_field($data, 'checkOut');
            if (!$room || $room['status'] === 'maintenance') respond(false);
            if (!valid_date($checkIn) || !valid_date($checkOut) || $checkOut <= $checkIn) respond(false);
            $exclude = isset($data['excludeReservationId']) ? (int) $data['excludeReservationId'] : null;
            respond(available($pdo, $room['room_id'], $checkIn, $checkOut, $exclude ?: null));

        /* ---------- Reservations ---------- */

        case 'getReservations':
            $me = require_login($pdo);
            $sql = 'SELECT reservation_id FROM reservations WHERE 1=1';
            $params = [];
            if (!is_hotel_team($pdo)) {
                // Guests only ever see their own bookings, whatever filter is sent.
                $sql .= ' AND user_id=?';
                $params[] = $me;
            } elseif (!empty($data['user_id'])) {
                $sql .= ' AND user_id=?';
                $params[] = (int) $data['user_id'];
            }
            if (!empty($data['status'])) { $sql .= ' AND status=?'; $params[] = $data['status']; }
            if (!empty($data['payment_status'])) { $sql .= ' AND payment_status=?'; $params[] = $data['payment_status']; }
            if (!empty($data['from'])) { $sql .= ' AND check_out_date>=?'; $params[] = $data['from']; }
            if (!empty($data['to'])) { $sql .= ' AND check_in_date<=?'; $params[] = $data['to']; }
            $sql .= ' ORDER BY check_in_date DESC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $result = [];
            foreach ($stmt->fetchAll() as $r) {
                $row = reservation_row($pdo, (int) $r['reservation_id']);
                if (!empty($data['query'])) {
                    $haystack = strtolower($row['booking_reference'] . ' ' . $row['guest_name'] . ' ' . $row['guest_email'] . ' ' . ($row['room']['room_number'] ?? ''));
                    if (strpos($haystack, strtolower((string) $data['query'])) === false) continue;
                }
                $result[] = $row;
            }
            respond($result);

        case 'getReservation':
            $r = find_reservation($pdo, $data['refOrId'] ?? '');
            require_reservation_access($pdo, $r);
            respond($r);

        case 'findReservation':
            // Public booking status check (UC-08): needs both the reference and the email.
            $stmt = $pdo->prepare('SELECT reservation_id FROM reservations WHERE booking_reference=? AND guest_email=?');
            $stmt->execute([strtoupper(str_field($data, 'reference')), strtolower(str_field($data, 'email'))]);
            $id = $stmt->fetchColumn();
            if (!$id) fail('No booking matches that reference and email.', 404);
            respond(reservation_row($pdo, (int) $id));

        case 'createReservation':
            require_role($pdo, ['guest']);
            $userId = (int) current_user_id();   // never taken from the request
            $checkIn = str_field($data, 'check_in_date');
            $checkOut = str_field($data, 'check_out_date');
            $guests = (int) ($data['num_guests'] ?? 0);
            $guestName = str_field($data, 'guest_name');
            $guestEmail = strtolower(str_field($data, 'guest_email'));
            if ($guestName === '') fail('Enter the lead guest\'s name.', 400, ['field' => 'guest_name']);
            if (!filter_var($guestEmail, FILTER_VALIDATE_EMAIL)) fail('Enter a valid email.', 400, ['field' => 'guest_email']);
            if ($guests < 1) fail('Choose the number of guests.', 400, ['field' => 'num_guests']);
            $error = validate_stay($checkIn, $checkOut);
            if ($error) fail($error, 400, ['field' => 'check_in_date']);

            $pdo->beginTransaction();
            $room = lock_room($pdo, (int) ($data['room_id'] ?? 0));
            if (!$room) fail('Room not found.', 404);
            if ($room['status'] === 'maintenance') fail('This room is under maintenance and cannot be booked.', 400);
            if (!available($pdo, $room['room_id'], $checkIn, $checkOut)) fail('Room is no longer available.', 400, ['field' => 'check_in_date']);
            if ($guests > $room['capacity']) fail('This room sleeps up to ' . $room['capacity'] . ($room['capacity'] === 1 ? ' guest.' : ' guests.'), 400, ['field' => 'num_guests']);
            $quote = quote_room($pdo, $room, $checkIn, $checkOut);
            $stmt = $pdo->prepare('INSERT INTO reservations (booking_reference,user_id,room_id,guest_name,guest_email,guest_phone,check_in_date,check_out_date,num_guests,special_requests,status,payment_status,total_price)
                VALUES (?,?,?,?,?,?,?,?,?,?,\'pending\',\'pending\',?)');
            for ($attempt = 1; ; $attempt++) {
                $ref = next_booking_reference($pdo);
                try {
                    $stmt->execute([$ref, $userId, $room['room_id'], $guestName, $guestEmail, str_field($data, 'guest_phone') ?: null, $checkIn, $checkOut, $guests, str_field($data, 'special_requests') ?: null, $quote['total']]);
                    break;
                } catch (PDOException $e) {
                    // Another booking took the same reference at the same moment: try the next one.
                    if ($e->getCode() !== '23000' || $attempt >= 5) throw $e;
                }
            }
            $id = (int) $pdo->lastInsertId();
            log_activity($pdo, 'booking.created', $ref, 'Booking created for room ' . $room['room_number'] . ', ' . $checkIn . ' to ' . $checkOut . '.');
            $pdo->commit();
            respond(reservation_row($pdo, $id));

        case 'updateReservation':
            $r = find_reservation($pdo, $data['refOrId'] ?? '');
            require_reservation_access($pdo, $r);
            if (!in_array($r['status'], ['pending', 'confirmed'], true)) fail('This booking can no longer be changed.');
            $changes = is_array($data['changes'] ?? null) ? $data['changes'] : [];
            // Only these fields may be changed; status, price and owner are kept.
            $next = $r;
            foreach (['room_id', 'check_in_date', 'check_out_date', 'num_guests', 'special_requests'] as $key) {
                if (array_key_exists($key, $changes)) $next[$key] = $changes[$key];
            }
            $checkIn = (string) $next['check_in_date'];
            $checkOut = (string) $next['check_out_date'];
            $guests = (int) $next['num_guests'];
            $error = validate_stay($checkIn, $checkOut, $checkIn === $r['check_in_date']);
            if ($error) fail($error, 400, ['field' => 'check_in_date']);
            if ($guests < 1) fail('Choose the number of guests.', 400, ['field' => 'num_guests']);

            $pdo->beginTransaction();
            $room = lock_room($pdo, (int) $next['room_id']);
            if (!$room) fail('Room not found.', 404);
            if ($room['room_id'] !== $r['room_id'] && $room['status'] === 'maintenance') fail('This room is under maintenance and cannot be booked.', 400, ['field' => 'room_id']);
            if ($guests > $room['capacity']) fail('This room sleeps up to ' . $room['capacity'] . ($room['capacity'] === 1 ? ' guest.' : ' guests.'), 400, ['field' => 'num_guests']);
            if (!available($pdo, $room['room_id'], $checkIn, $checkOut, $r['reservation_id'])) fail('Room is not available for the new dates.', 400, ['field' => 'check_in_date']);
            $quote = quote_room($pdo, $room, $checkIn, $checkOut);
            $pdo->prepare('UPDATE reservations SET room_id=?,check_in_date=?,check_out_date=?,num_guests=?,special_requests=?,total_price=? WHERE reservation_id=?')
                ->execute([$room['room_id'], $checkIn, $checkOut, $guests, $next['special_requests'] ?? null, $quote['total'], $r['reservation_id']]);
            log_activity($pdo, 'booking.modified', $r['booking_reference'], 'Booking modified: room ' . $room['room_number'] . ', ' . $checkIn . ' to ' . $checkOut . ', ' . $guests . ' guests.');
            $pdo->commit();
            respond(reservation_row($pdo, $r['reservation_id']));

        case 'cancelReservation':
            $r = find_reservation($pdo, $data['refOrId'] ?? '');
            require_reservation_access($pdo, $r);
            if (!in_array($r['status'], ['pending', 'confirmed'], true)) fail('This booking can no longer be cancelled.');
            // Free cancellation until 48 hours before check-in; after that one night is charged.
            $terms = cancellation_terms($pdo, $r);
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE reservations SET status="cancelled",cancellation_reason=? WHERE reservation_id=?')
                ->execute([mb_substr(str_field($data, 'reason'), 0, 500), $r['reservation_id']]);
            if ($terms['paid']) {
                $refund = $terms['refund_amount'];
                if ($refund > 0) {
                    $pdo->prepare('UPDATE reservations SET payment_status="refunded" WHERE reservation_id=?')->execute([$r['reservation_id']]);
                }
                $pdo->prepare('UPDATE payments SET status=IF(? >= amount, "refunded", IF(? > 0, "partially_refunded", status)), refund_amount=LEAST(amount, ?)
                    WHERE reservation_id=? AND status="paid"')->execute([$refund, $refund, $refund, $r['reservation_id']]);
            }
            $description = 'Booking cancelled.';
            if ($terms['paid']) $description .= ' Refund EGP ' . number_format($terms['refund_amount'], 2) . ($terms['cancellation_fee'] > 0 ? ', one night (EGP ' . number_format($terms['cancellation_fee'], 2) . ') charged.' : '.');
            log_activity($pdo, 'booking.cancelled', $r['booking_reference'], $description);
            $pdo->commit();
            $out = reservation_row($pdo, $r['reservation_id']);
            $out['refund'] = $terms;
            respond($out);

        case 'setReservationStatus':
            require_role($pdo, ['admin', 'staff']);
            $r = find_reservation($pdo, $data['refOrId'] ?? '');
            $status = (string) ($data['status'] ?? '');
            if (!in_array($status, RESERVATION_STATUSES, true)) fail('Choose a valid booking status.');
            $extra = is_array($data['extra'] ?? null) ? $data['extra'] : [];
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE reservations SET status=? WHERE reservation_id=?')->execute([$status, $r['reservation_id']]);
            if ($status === 'checked-in') $pdo->prepare('UPDATE rooms SET status="occupied" WHERE room_id=?')->execute([$r['room_id']]);
            if ($status === 'checked-out') $pdo->prepare('UPDATE rooms SET status="available" WHERE room_id=?')->execute([$r['room_id']]);
            log_activity($pdo, 'booking.status_changed', $r['booking_reference'], 'Booking status changed to ' . $status . '.');

            // Payment collected at the desk during check-in or check-out.
            if (($extra['payment_status'] ?? '') === 'paid' && $r['payment_status'] !== 'paid'
                && in_array($status, ['checked-in', 'checked-out'], true)) {
                $stmt = $pdo->prepare('SELECT payment_id FROM payments WHERE reservation_id=? AND status="pending" ORDER BY payment_id DESC LIMIT 1');
                $stmt->execute([$r['reservation_id']]);
                $pendingId = (int) $stmt->fetchColumn();
                if ($pendingId) {
                    $pdo->prepare('UPDATE payments SET status="paid", amount=?, paid_at=NOW() WHERE payment_id=?')->execute([$r['total_price'], $pendingId]);
                } else {
                    $pdo->prepare('INSERT INTO payments (reservation_id,amount,payment_method,transaction_ref,status,paid_at) VALUES (?,?,\'cash\',?,\'paid\',NOW())')
                        ->execute([$r['reservation_id'], $r['total_price'], 'DESK-' . $r['reservation_id'] . '-' . time()]);
                }
                $pdo->prepare('UPDATE reservations SET payment_status="paid" WHERE reservation_id=?')->execute([$r['reservation_id']]);
                log_activity($pdo, 'payment.succeeded', $r['booking_reference'], 'Payment of EGP ' . number_format($r['total_price'], 2) . ' collected at the front desk.');
            }
            $pdo->commit();
            respond(reservation_row($pdo, $r['reservation_id']));

        /* ---------- Payments ---------- */

        case 'getPayments':
            require_role($pdo, ['admin', 'staff']);
            $result = [];
            foreach ($pdo->query('SELECT * FROM payments ORDER BY created_at DESC, payment_id DESC')->fetchAll() as $p) {
                $p = payment_row($p);
                $p['reservation'] = reservation_row($pdo, $p['reservation_id']);
                $result[] = $p;
            }
            respond($result);

        case 'getPaymentForReservation':
            $r = reservation_row($pdo, (int) ($data['reservationId'] ?? 0));
            if (!$r) fail('Booking not found.', 404);
            require_reservation_access($pdo, $r);
            $stmt = $pdo->prepare('SELECT * FROM payments WHERE reservation_id=? ORDER BY payment_id DESC LIMIT 1');
            $stmt->execute([$r['reservation_id']]);
            respond(payment_row($stmt->fetch() ?: null));

        case 'recordPayment':
            $r = find_reservation($pdo, $data['refOrId'] ?? '');
            require_reservation_access($pdo, $r);
            if ($r['payment_status'] === 'paid') fail('This booking is already paid.');
            if (!in_array($r['status'], ['pending', 'confirmed', 'checked-in'], true)) fail('This booking can no longer be paid.');
            $details = is_array($data['details'] ?? null) ? $data['details'] : [];
            $method = (string) ($details['payment_method'] ?? 'card');
            if (!in_array($method, ONLINE_PAYMENT_METHODS, true)) fail('Choose a valid payment method.', 400, ['field' => 'payment_method']);
            $last4 = isset($details['card_last4']) && preg_match('/^\d{4}$/', (string) $details['card_last4']) ? (string) $details['card_last4'] : null;
            $status = $method === 'pay_at_hotel' ? 'pending' : 'paid';

            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT payment_id FROM payments WHERE reservation_id=? AND status="pending" ORDER BY payment_id DESC LIMIT 1 FOR UPDATE');
            $stmt->execute([$r['reservation_id']]);
            $pendingId = (int) $stmt->fetchColumn();
            if ($pendingId) {
                // A "pay at the hotel" choice exists already: update it instead of adding a second row.
                $pdo->prepare('UPDATE payments SET amount=?,payment_method=?,card_last4=?,status=?,paid_at=? WHERE payment_id=?')
                    ->execute([$r['total_price'], $method, $last4, $status, $status === 'paid' ? date('Y-m-d H:i:s') : null, $pendingId]);
                $paymentId = $pendingId;
            } else {
                $pdo->prepare('INSERT INTO payments (reservation_id,amount,payment_method,card_last4,transaction_ref,status,paid_at) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$r['reservation_id'], $r['total_price'], $method, $last4, 'TXN-' . $r['reservation_id'] . '-' . time(), $status, $status === 'paid' ? date('Y-m-d H:i:s') : null]);
                $paymentId = (int) $pdo->lastInsertId();
            }
            if ($status === 'paid') {
                $pdo->prepare('UPDATE reservations SET payment_status="paid",status=IF(status="pending","confirmed",status) WHERE reservation_id=?')->execute([$r['reservation_id']]);
                log_activity($pdo, 'payment.succeeded', $r['booking_reference'], 'Payment of EGP ' . number_format($r['total_price'], 2) . ' by ' . $method . '.');
            } else {
                log_activity($pdo, 'payment.pending', $r['booking_reference'], 'Guest chose to pay at the hotel.');
            }
            $pdo->commit();
            respond(['payment' => payment_by_id($pdo, $paymentId), 'reservation' => reservation_row($pdo, $r['reservation_id'])]);

        /* ---------- Reviews ---------- */

        case 'getReviews':
            $sql = 'SELECT review_id FROM reviews WHERE 1=1';
            $params = [];
            $role = current_role($pdo);
            $ownReviews = !empty($data['user_id']) && (int) $data['user_id'] === current_user_id();
            if ($role !== 'admin' && !$ownReviews) {
                // Hidden or pending reviews are visible only to administrators and their author.
                $sql .= ' AND status="published"';
            } elseif (!empty($data['status'])) {
                $sql .= ' AND status=?';
                $params[] = $data['status'];
            }
            if (!empty($data['room_id'])) { $sql .= ' AND room_id=?'; $params[] = (int) $data['room_id']; }
            if (!empty($data['rating'])) { $sql .= ' AND rating=?'; $params[] = (int) $data['rating']; }
            if (!empty($data['user_id'])) { $sql .= ' AND user_id=?'; $params[] = (int) $data['user_id']; }
            $sql .= ' ORDER BY created_at DESC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $result = [];
            foreach ($stmt->fetchAll() as $row) {
                $rv = review_by_id($pdo, (int) $row['review_id']);
                $room = $rv['room_id'] ? room_row($pdo, $rv['room_id']) : null;
                $rv['room_label'] = $room ? $room['title'] . ' (' . $room['room_number'] . ')' : 'Room no longer listed';
                $rv['room_type'] = $room['room_type'] ?? null;
                $result[] = $rv;
            }
            respond($result);

        case 'addReview':
            // UC-09: a signed-in guest reviews one of their own completed stays, once.
            require_role($pdo, ['guest']);
            $me = (int) current_user_id();
            $r = reservation_row($pdo, (int) ($data['reservation_id'] ?? 0));
            if (!$r || $r['user_id'] !== $me) fail('Choose one of your stays.', 400, ['field' => 'reservation_id']);
            $completed = $r['status'] === 'checked-out' || ($r['status'] !== 'cancelled' && $r['check_out_date'] < date('Y-m-d'));
            if (!$completed) fail('You can review a stay after check-out.', 400, ['field' => 'reservation_id']);
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM reviews WHERE reservation_id=?');
            $stmt->execute([$r['reservation_id']]);
            if ((int) $stmt->fetchColumn()) fail('You have already reviewed this stay.', 400, ['field' => 'reservation_id']);
            $rating = (int) ($data['rating'] ?? 0);
            if ($rating < 1 || $rating > 5) fail('Choose a rating from 1 to 5.', 400, ['field' => 'rating']);
            if (str_field($data, 'title') === '') fail('Enter a title.', 400, ['field' => 'title']);
            if (str_field($data, 'comment') === '') fail('Enter a comment.', 400, ['field' => 'comment']);
            $stmt = $pdo->prepare('SELECT full_name FROM users WHERE user_id=?');
            $stmt->execute([$me]);
            $pdo->prepare('INSERT INTO reviews (reservation_id,user_id,room_id,guest_name,rating,title,comment,status) VALUES (?,?,?,?,?,?,?,\'published\')')
                ->execute([$r['reservation_id'], $me, $r['room_id'], (string) $stmt->fetchColumn(), $rating, mb_substr(str_field($data, 'title'), 0, 180), str_field($data, 'comment')]);
            respond(review_by_id($pdo, (int) $pdo->lastInsertId()));

        case 'setReviewStatus':
            require_role($pdo, ['admin']);
            $id = (int) ($data['id'] ?? 0);
            if (!in_array($data['status'] ?? '', ['pending', 'published', 'hidden', 'rejected'], true)) fail('Choose a valid review status.');
            if (!review_by_id($pdo, $id)) fail('Review not found.', 404);
            $pdo->prepare('UPDATE reviews SET status=? WHERE review_id=?')->execute([$data['status'], $id]);
            respond(review_by_id($pdo, $id));

        /* ---------- Room service and complaints ---------- */

        case 'getServiceRequests':
            require_role($pdo, ['staff', 'admin']);
            respond($pdo->query('SELECT * FROM service_requests ORDER BY created_at DESC')->fetchAll());

        case 'saveServiceRequest':
            require_role($pdo, ['staff', 'admin']);
            foreach (['room_number', 'request_type', 'details'] as $key) {
                if (str_field($data, $key) === '') fail('This field is required.', 400, ['field' => $key]);
            }
            // FR-5.3: room service is only for occupied rooms.
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM rooms r WHERE r.room_number = ? AND (r.status = "occupied"
                OR EXISTS (SELECT 1 FROM reservations b WHERE b.room_id = r.room_id AND b.status = "checked-in"))');
            $stmt->execute([str_field($data, 'room_number')]);
            if (!(int) $stmt->fetchColumn()) fail('Room service can be requested only for occupied rooms.', 400, ['field' => 'room_number']);
            $pdo->prepare('INSERT INTO service_requests (room_number,guest_name,request_type,details,priority,status,assigned_to) VALUES (?,?,?,?,?,\'open\',?)')
                ->execute([str_field($data, 'room_number'), str_field($data, 'guest_name'), str_field($data, 'request_type'), str_field($data, 'details'), $data['priority'] ?? 'medium', $data['assigned_to'] ?? null]);
            respond(row_by_id($pdo, 'service_requests', 'request_id', (int) $pdo->lastInsertId()));

        case 'updateServiceRequest':
            require_role($pdo, ['staff', 'admin']);
            $id = (int) ($data['id'] ?? 0);
            if (!row_by_id($pdo, 'service_requests', 'request_id', $id)) fail('Request not found.', 404);
            $changes = is_array($data['changes'] ?? null) ? $data['changes'] : [];
            $sets = []; $params = [];
            foreach (['status', 'assigned_to', 'priority'] as $k) {
                if (array_key_exists($k, $changes)) { $sets[] = $k . '=?'; $params[] = $changes[$k]; }
            }
            if ($sets) { $params[] = $id; $pdo->prepare('UPDATE service_requests SET ' . implode(',', $sets) . ' WHERE request_id=?')->execute($params); }
            respond(row_by_id($pdo, 'service_requests', 'request_id', $id));

        case 'getComplaints':
            require_role($pdo, ['staff', 'admin']);
            respond($pdo->query('SELECT * FROM complaints ORDER BY created_at DESC')->fetchAll());

        case 'saveComplaint':
            require_role($pdo, ['staff', 'admin']);
            foreach (['guest_name', 'category', 'subject', 'description'] as $key) {
                if (str_field($data, $key) === '') fail('This field is required.', 400, ['field' => $key]);
            }
            $pdo->prepare('INSERT INTO complaints (booking_reference,guest_name,room_number,category,subject,description,priority,status,resolution_notes) VALUES (?,?,?,?,?,?,?,\'open\',\'\')')
                ->execute([str_field($data, 'booking_reference') ?: null, str_field($data, 'guest_name'), str_field($data, 'room_number') ?: null, str_field($data, 'category'), str_field($data, 'subject'), str_field($data, 'description'), $data['priority'] ?? 'medium']);
            respond(row_by_id($pdo, 'complaints', 'complaint_id', (int) $pdo->lastInsertId()));

        case 'updateComplaint':
            require_role($pdo, ['staff', 'admin']);
            $id = (int) ($data['id'] ?? 0);
            $complaint = row_by_id($pdo, 'complaints', 'complaint_id', $id);
            if (!$complaint) fail('Complaint not found.', 404);
            $changes = is_array($data['changes'] ?? null) ? $data['changes'] : [];
            // FR-5.4: a complaint can be resolved only with resolution notes.
            $nextStatus = (string) ($changes['status'] ?? $complaint['status']);
            $nextNotes = trim((string) ($changes['resolution_notes'] ?? $complaint['resolution_notes'] ?? ''));
            if ($nextStatus === 'resolved' && $nextNotes === '') fail('Add resolution notes before resolving.', 400, ['field' => 'resolution_notes']);
            $sets = []; $params = [];
            foreach (['status', 'resolution_notes', 'priority'] as $k) {
                if (array_key_exists($k, $changes)) { $sets[] = $k . '=?'; $params[] = $changes[$k]; }
            }
            if ($sets) { $params[] = $id; $pdo->prepare('UPDATE complaints SET ' . implode(',', $sets) . ' WHERE complaint_id=?')->execute($params); }
            respond(row_by_id($pdo, 'complaints', 'complaint_id', $id));

        default:
            fail('Unknown API action.', 404);
    }
} catch (Throwable $e) {
    // Details go to the Apache error log, not to the browser.
    error_log('api.php ' . $action . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if ($e instanceof PDOException && $e->getCode() === '23000') {
        fail('The data conflicts with an existing record or a database rule.', 400);
    }
    fail($e instanceof PDOException ? 'Database operation failed.' : 'Server error.', 500);
}
