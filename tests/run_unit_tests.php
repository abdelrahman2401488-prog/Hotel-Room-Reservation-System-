<?php
// Runs UT-01 .. UT-31 (design document, section 6.1) against the live api.php in XAMPP.
// WARNING: the tests change data. Back up first: mysqldump -uroot hotel_reservation > backup.sql
// Run: /opt/lampp/bin/php tests/run_unit_tests.php   then restore: mysql -uroot hotel_reservation < backup.sql
date_default_timezone_set('Africa/Cairo');
$BASE = 'http://localhost/Hotel-Room-Reservation-System-%20(2)/Hotel-Room-Reservation-System-/api.php?action=';
$JAR_DIR = sys_get_temp_dir() . '/hrs-test-cookies';
@mkdir($JAR_DIR);
array_map('unlink', glob($JAR_DIR . '/*'));
$pdo = new PDO('mysql:host=localhost;dbname=hotel_reservation;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

/** Opens a page in this session, as a browser would, and returns its CSRF token (NFR-5). */
function csrf_token(string $session): string {
    global $BASE, $JAR_DIR;
    static $tokens = [];
    if (!isset($tokens[$session])) {
        $jar = $JAR_DIR . '/' . $session . '.txt';
        $ch = curl_init(str_replace('api.php?action=', 'index.php', $BASE));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
        $html = (string) curl_exec($ch);
        curl_close($ch);
        preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $html, $m);
        $tokens[$session] = $m[1] ?? '';
    }
    return $tokens[$session];
}

function api(string $session, string $action, array $payload = [], bool $withToken = true): array {
    global $BASE, $JAR_DIR;
    $headers = ['Content-Type: application/json'];
    if ($withToken) $headers[] = 'X-CSRF-Token: ' . csrf_token($session);
    $ch = curl_init($BASE . $action);
    $jar = $JAR_DIR . '/' . $session . '.txt';
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload), CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $json = json_decode((string) $body, true);
    return ['code' => $code, 'ok' => $json['ok'] ?? false, 'data' => $json['data'] ?? null, 'error' => $json['error'] ?? null, 'raw' => $body];
}
function login(string $s, string $email, string $pw): array { return api($s, 'authenticate', ['email' => $email, 'password' => $pw]); }
function one($sql, $p = []) { global $pdo; $st = $pdo->prepare($sql); $st->execute($p); return $st->fetchColumn(); }
function d(int $offset): string { return date('Y-m-d', strtotime("$offset days")); }

$results = [];
function check(string $id, string $actual, bool $pass) {
    global $results;
    $results[] = [$id, $actual, $pass];
    printf("%-6s %-4s %s\n", $id, $pass ? 'PASS' : 'FAIL', $actual);
}
function bookingPayload(int $roomId, string $in, string $out, int $guests = 1): array {
    return ['room_id' => $roomId, 'check_in_date' => $in, 'check_out_date' => $out, 'num_guests' => $guests,
        'guest_name' => 'Sara Mahmoud', 'guest_email' => 'guest@example.com', 'guest_phone' => '+20 100 000 0003'];
}

login('admin', 'admin@example.com', 'Admin@2026');
login('staff', 'staff@example.com', 'Staff@2026');
login('guest', 'guest@example.com', 'Guest@2026');

// UT-22 first, while the sample payments are untouched (same sum as reports.js).
$pay = api('admin', 'getPayments');
$collected = 0.0; $allNumbers = true;
foreach ($pay['data'] as $p) {
    if (!is_int($p['amount']) && !is_float($p['amount'])) $allNumbers = false;
    if (in_array($p['status'], ['paid', 'partially_refunded', 'refunded'], true)) $collected += $p['amount'] - $p['refund_amount'];
}
check('UT-22', 'Collected: EGP ' . number_format($collected, 2) . ($allNumbers ? ' (amounts are numbers)' : ' (amounts are text)'), $allNumbers && round($collected, 2) == 18447.20);

// UT-01..04: validate_stay() through createReservation with a room that does not exist:
// a valid stay passes validation and stops at "Room not found." (nothing saved).
$noRoom = 999999;
$r = api('guest', 'createReservation', bookingPayload($noRoom, d(5), d(8)));
check('UT-01', $r['code'] === 404 ? 'No error (validation passed)' : $r['code'] . ' ' . $r['error'], $r['code'] === 404);
$r = api('guest', 'createReservation', bookingPayload($noRoom, d(-1), d(2)));
check('UT-02', $r['code'] . ' "' . $r['error'] . '"', $r['error'] === 'Check-in cannot be in the past.');
$a = api('guest', 'createReservation', bookingPayload($noRoom, d(5), d(35)));
$b = api('guest', 'createReservation', bookingPayload($noRoom, d(5), d(36)));
check('UT-03', '30 nights: ' . ($a['code'] === 404 ? 'accepted' : $a['error']) . '; 31 nights: ' . $b['error'], $a['code'] === 404 && $b['error'] === 'Stays are limited to 30 nights.');
$a = api('guest', 'createReservation', bookingPayload($noRoom, d(365), d(366)));
$b = api('guest', 'createReservation', bookingPayload($noRoom, d(366), d(367)));
check('UT-04', '365 days: ' . ($a['code'] === 404 ? 'accepted' : $a['error']) . '; 366 days: ' . $b['error'], $a['code'] === 404 && str_starts_with((string) $b['error'], 'Bookings can be made up to 365'));

// UT-05/06: room 301 (room_id 6) is booked 21-25 Dec (HRS-10251).
$r = api('guest', 'isAvailable', ['roomId' => 6, 'checkIn' => '2026-12-24', 'checkOut' => '2026-12-27']);
check('UT-05', var_export($r['data'], true), $r['data'] === false);
$r = api('guest', 'isAvailable', ['roomId' => 6, 'checkIn' => '2026-12-25', 'checkOut' => '2026-12-27']);
check('UT-06', var_export($r['data'], true), $r['data'] === true);

// UT-07
$r = api('guest', 'quote', ['roomId' => 6, 'checkIn' => '2027-01-10', 'checkOut' => '2027-01-13']);
$q = $r['data'];
check('UT-07', sprintf('%.2f + %.2f + %.2f service + %.2f VAT = EGP %.2f', $q['subtotal'], $q['adjustments'], $q['service_fee'], $q['tax'], $q['total']), $q['total'] == 965.26);

// UT-08
$before = one('SELECT COUNT(*) FROM reservations');
$r = api('guest', 'createReservation', bookingPayload(6, '2026-12-24', '2026-12-27', 2));
check('UT-08', $r['code'] . ' "' . $r['error'] . '", rows ' . $before . ' -> ' . one('SELECT COUNT(*) FROM reservations'), $r['error'] === 'Room is no longer available.' && $before == one('SELECT COUNT(*) FROM reservations'));

// UT-09: 9 guests in room 401 (room_id 8, sleeps 4)
$r = api('guest', 'createReservation', bookingPayload(8, '2027-02-01', '2027-02-03', 9));
check('UT-09', $r['code'] . ' "' . $r['error'] . '"', $r['error'] === 'This room sleeps up to 4 guests.');

// UT-14: register, then same email again
$email = 'ut14.' . time() . '@example.com';
$r = api('ut14', 'createUser', ['full_name' => 'Test Guest', 'email' => $email, 'phone' => '+20 100 000 0099', 'password' => 'Test1234']);
$hash = (string) one('SELECT password_hash FROM users WHERE email=?', [$email]);
$dup = api('ut14b', 'createUser', ['full_name' => 'Test Guest', 'email' => $email, 'phone' => '', 'password' => 'Test1234']);
check('UT-14', strlen($hash) . '-character hash stored; duplicate: ' . $dup['code'] . ' "' . $dup['error'] . '"', $r['ok'] && strlen($hash) === 60 && password_verify('Test1234', $hash) && !$dup['ok']);

// UT-24: the new guest (signed in by createUser) opens Sara Mahmoud's booking
$r = api('ut14', 'getReservation', ['refOrId' => 'HRS-10241']);
check('UT-24', $r['code'] . ' "' . $r['error'] . '"', $r['code'] === 403 && $r['error'] === 'You do not have permission to access this booking.');

// UT-10: 5 wrong passwords, then the correct one (same session)
$email10 = 'ut10.' . time() . '@example.com';
api('setup10', 'createUser', ['full_name' => 'Lock Test', 'email' => $email10, 'phone' => '', 'password' => 'Right1234']);
for ($i = 0; $i < 5; $i++) $w = login('ut10', $email10, 'Wrong0000');
$r = login('ut10', $email10, 'Right1234');
$lockMinutes = round((strtotime((string) one('SELECT locked_until FROM users WHERE email=?', [$email10])) - time()) / 60);
check('UT-10', 'after 5 wrong: "' . $w['error'] . '"; correct password: ' . $r['code'] . ' "' . $r['error'] . '"; account locked for ' . $lockMinutes . ' min',
    !$r['ok'] && str_starts_with((string) $r['error'], 'Too many failed') && $lockMinutes == 15);

// UT-25: 5 wrong passwords, then the correct one in a NEW session (cookies cleared)
$email25 = 'ut25.' . time() . '@example.com';
api('setup25', 'createUser', ['full_name' => 'Lock Test 2', 'email' => $email25, 'phone' => '', 'password' => 'Right1234']);
for ($i = 0; $i < 5; $i++) login('ut25', $email25, 'Wrong0000');
$r = login('ut25-new', $email25, 'Right1234');
check('UT-25', 'new session, correct password: ' . $r['code'] . ' "' . $r['error'] . '"', !$r['ok'] && str_starts_with((string) $r['error'], 'Too many failed'));

// UT-11: pay HRS-10243 (Sara, unpaid) by card twice
$card = ['payment_method' => 'card', 'card_last4' => '4242'];
$a = api('guest', 'recordPayment', ['refOrId' => 'HRS-10243', 'details' => $card]);
$b = api('guest', 'recordPayment', ['refOrId' => 'HRS-10243', 'details' => $card]);
check('UT-11', 'first: ' . ($a['ok'] ? $a['data']['reservation']['payment_status'] . '/' . $a['data']['reservation']['status'] : $a['error']) . '; second: ' . $b['code'] . ' "' . $b['error'] . '"',
    $a['ok'] && $a['data']['reservation']['payment_status'] === 'paid' && $a['data']['reservation']['status'] === 'confirmed' && $b['error'] === 'This booking is already paid.');

// UT-26: review an upcoming stay (HRS-10243, check-in in January)
$rid = (int) one('SELECT reservation_id FROM reservations WHERE booking_reference="HRS-10243"');
$r = api('guest', 'addReview', ['reservation_id' => $rid, 'rating' => 5, 'title' => 'Great', 'comment' => 'Nice']);
check('UT-26', $r['code'] . ' "' . $r['error'] . '"', $r['error'] === 'You can review a stay after check-out.');

// UT-20: HRS-10254 is in room 102 (sleeps 1); change to 9 guests
$r = api('staff', 'updateReservation', ['refOrId' => 'HRS-10254', 'changes' => ['num_guests' => 9]]);
check('UT-20', $r['code'] . ' "' . $r['error'] . '"', $r['error'] === 'This room sleeps up to 1 guest.');

// UT-12: check-in HRS-10246 as guest, then as staff
$g = api('guest', 'setReservationStatus', ['refOrId' => 'HRS-10246', 'status' => 'checked-in']);
$s = api('staff', 'setReservationStatus', ['refOrId' => 'HRS-10246', 'status' => 'checked-in']);
$roomStatus = one('SELECT r.status FROM rooms r JOIN reservations b ON b.room_id=r.room_id WHERE b.booking_reference="HRS-10246"');
check('UT-12', 'guest: ' . $g['code'] . '; staff: ' . ($s['ok'] ? 'accepted' : $s['error']) . ', room ' . $roomStatus, $g['code'] === 403 && $s['ok'] && $roomStatus === 'occupied');

// UT-19: HRS-10254 (unpaid), staff check in with payment collected
$r = api('staff', 'setReservationStatus', ['refOrId' => 'HRS-10254', 'status' => 'checked-in', 'extra' => ['payment_status' => 'paid']]);
$rows = one('SELECT COUNT(*) FROM payments p JOIN reservations b ON b.reservation_id=p.reservation_id WHERE b.booking_reference="HRS-10254" AND p.status="paid"');
check('UT-19', 'payment status: ' . ($r['data']['payment_status'] ?? $r['error']) . ', paid payment rows: ' . $rows, ($r['data']['payment_status'] ?? '') === 'paid' && $rows == 1);

// UT-13: delete room 301 (active bookings)
$r = api('admin', 'deleteRoom', ['id' => 6]);
check('UT-13', $r['code'] . ' "' . $r['error'] . '"', $r['error'] === 'This room has active reservations.');

// UT-15: activity log as guest, then as admin
$g = api('guest', 'getActivityLog');
$a = api('admin', 'getActivityLog');
$actions = array_unique(array_map(fn($e) => explode('.', $e['action'])[0], $a['data'] ?? []));
check('UT-15', 'guest: ' . $g['code'] . '; admin: ' . count($a['data'] ?? []) . ' entries (' . implode(', ', $actions) . ')', $g['code'] === 403 && in_array('booking', $actions) && in_array('payment', $actions));

// UT-16: cancel HRS-10242 (paid EGP 2,298.24, check-in 30 Dec)
$r = api('guest', 'cancelReservation', ['refOrId' => 'HRS-10242', 'reason' => 'UT-16']);
$ref = $r['data']['refund'] ?? [];
check('UT-16', ($r['ok'] ? $r['data']['status'] : $r['error']) . ', ' . ($ref['hours_until_check_in'] ?? '?') . ' h before check-in, refund EGP ' . number_format($ref['refund_amount'] ?? 0, 2), $r['ok'] && $r['data']['status'] === 'cancelled' && ($ref['refund_amount'] ?? 0) == 2298.24);

// UT-18: late cancellation. Book room 301 from today (4 nights, EGP 1,072.51), pay, cancel the same day.
$c = api('guest', 'createReservation', bookingPayload(6, d(0), d(4), 2));
$refNo = $c['data']['booking_reference'] ?? '';
api('guest', 'recordPayment', ['refOrId' => $refNo, 'details' => $card]);
$r = api('guest', 'cancelReservation', ['refOrId' => $refNo, 'reason' => 'UT-18']);
$ref = $r['data']['refund'] ?? [];
check('UT-18', 'booking ' . $refNo . ' EGP ' . number_format($c['data']['total_price'] ?? 0, 2) . ' (' . ($c['data']['nights'] ?? '?') . ' nights); fee EGP ' . number_format($ref['cancellation_fee'] ?? 0, 2) . ', refund EGP ' . number_format($ref['refund_amount'] ?? 0, 2),
    $r['ok'] && ($ref['free_cancellation'] ?? true) === false && ($ref['cancellation_fee'] ?? 0) == 268.13 && ($ref['refund_amount'] ?? 0) == 804.38);

// UT-21: cancel HRS-10251 with no session
$r = api('nobody', 'cancelReservation', ['refOrId' => 'HRS-10251']);
check('UT-21', $r['code'] . ' "' . $r['error'] . '"', $r['code'] === 401 && $r['error'] === 'Please sign in to continue.');

// UT-23: reset with no session
$rooms = one('SELECT COUNT(*) FROM rooms');
$r = api('nobody', 'resetDemoData', ['mock' => []]);
check('UT-23', $r['code'] . ' "' . $r['error'] . '", rooms ' . $rooms . ' -> ' . one('SELECT COUNT(*) FROM rooms'), $r['code'] === 401 && $rooms == one('SELECT COUNT(*) FROM rooms'));

// UT-27: new unpaid booking: pay at the hotel, then by card
$c = api('guest', 'createReservation', bookingPayload(3, '2027-02-10', '2027-02-12', 2));
$refNo = $c['data']['booking_reference'] ?? '';
api('guest', 'recordPayment', ['refOrId' => $refNo, 'details' => ['payment_method' => 'pay_at_hotel']]);
api('guest', 'recordPayment', ['refOrId' => $refNo, 'details' => $card]);
$rows = one('SELECT COUNT(*) FROM payments p JOIN reservations b ON b.reservation_id=p.reservation_id WHERE b.booking_reference=?', [$refNo]);
$st = one('SELECT p.status FROM payments p JOIN reservations b ON b.reservation_id=p.reservation_id WHERE b.booking_reference=?', [$refNo]);
check('UT-27', $rows . ' payment row(s), ' . $st, $rows == 1 && $st === 'paid');

// UT-17 / UT-28: base rate of single rooms to EGP 100, then read the log filtered by Prices
$r = api('admin', 'saveRoomTypeRate', ['roomType' => 'single', 'basePrice' => 100]);
check('UT-17', $r['ok'] ? 'Rate saved: EGP ' . number_format($r['data']['room_type']['base_price'], 2) : $r['code'] . ' ' . $r['error'], $r['ok'] && $r['data']['room_type']['base_price'] == 100);
$log = api('admin', 'getActivityLog', ['category' => 'price']);
$found = array_filter($log['data'] ?? [], fn($e) => $e['action'] === 'price.base_rate');
$other = array_filter($log['data'] ?? [], fn($e) => !str_starts_with($e['action'], 'price.'));
check('UT-28', count($found) . ' price.base_rate entry listed, ' . count($other) . ' non-price entries', count($found) >= 1 && count($other) === 0);

// UT-29: a request without the CSRF token (as a forged form from another site would send it)
$before = one('SELECT status FROM reservations WHERE booking_reference="HRS-10253"');
$r = api('guest', 'cancelReservation', ['refOrId' => 'HRS-10253'], false);
$after = one('SELECT status FROM reservations WHERE booking_reference="HRS-10253"');
check('UT-29', $r['code'] . ' "' . $r['error'] . '", booking ' . $before . ' -> ' . $after, $r['code'] === 403 && $before === $after);

// UT-30: resolve an open complaint without resolution notes, then with notes
$cid = (int) one('SELECT complaint_id FROM complaints WHERE status<>"resolved" ORDER BY complaint_id LIMIT 1');
$a = api('staff', 'updateComplaint', ['id' => $cid, 'changes' => ['status' => 'resolved', 'resolution_notes' => '']]);
$b = api('staff', 'updateComplaint', ['id' => $cid, 'changes' => ['status' => 'resolved', 'resolution_notes' => 'Room moved and minibar refunded.']]);
check('UT-30', 'without notes: ' . $a['code'] . ' "' . $a['error'] . '"; with notes: ' . ($b['data']['status'] ?? $b['error']), $a['error'] === 'Add resolution notes before resolving.' && ($b['data']['status'] ?? '') === 'resolved');

// UT-31: room service for an empty room (601, available, nobody checked in), then for an occupied room (501)
$a = api('staff', 'saveServiceRequest', ['room_number' => '601', 'request_type' => 'housekeeping', 'details' => 'Extra towels']);
$b = api('staff', 'saveServiceRequest', ['room_number' => '501', 'request_type' => 'housekeeping', 'details' => 'Extra towels']);
check('UT-31', 'room 601: ' . $a['code'] . ' "' . $a['error'] . '"; room 501: ' . ($b['ok'] ? 'request ' . $b['data']['status'] : $b['error']), $a['error'] === 'Room service can be requested only for occupied rooms.' && $b['ok']);

usort($results, fn($x, $y) => strcmp($x[0], $y[0]));
$passed = count(array_filter($results, fn($x) => $x[2]));
echo "\n$passed of " . count($results) . " passed\n";
