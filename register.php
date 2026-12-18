<?php
$registerError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once __DIR__ . '/config/database.php';
    session_start();
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');
    $confirm = (string) ($_POST['password_confirm'] ?? '');
    $fullName = trim((string) ($_POST['full_name'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));
    if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8 || $password !== $confirm) {
        $registerError = 'Check your account details and password.';
    } else {
        $stmt = $pdo->prepare('SELECT user_id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            $registerError = 'An account with this email already exists.';
        } else {
            $stmt = $pdo->prepare('INSERT INTO users (full_name,email,phone,password_hash,role) VALUES (?,?,?,?,\'guest\')');
            $stmt->execute([$fullName, $email, $phone, password_hash($password, PASSWORD_DEFAULT)]);
            $_SESSION['user_id'] = (int) $pdo->lastInsertId();
            header('Location: guest/my_bookings.php');
            exit;
        }
    }
}
$pageTitle   = 'Create account';
$pageId      = 'register';
$pageScripts = ['auth.js'];
require __DIR__ . '/includes/header.php';
?>
<main id="main" class="main-content">
    <div class="container">
        <div class="auth-layout">
            <div class="auth-aside">
                <img class="auth-logo" src="assets/images/brand/logo-light.svg" alt="The Developers Hotel" width="272" height="64">
                <span class="eyebrow">Join The Developers Hotel</span>
                <h2>Create your guest account</h2>
                <p>Keep every booking together, pay securely online and receive member-only offers.</p>
                <ul class="check-list">
                    <li>Booking history</li>
                    <li>Online payment</li>
                    <li>Share reviews</li>
                </ul>
            </div>

            <div class="auth-body">
                <h1 class="text-3xl">Create account</h1>
                <p class="text-muted">Already registered? <a href="login.php">Sign in</a></p>

<?php if ($registerError): ?>
                <div class="alert alert-error" role="alert"><?= htmlspecialchars($registerError) ?></div>
<?php endif; ?>

                <div class="alert alert-warning" role="note">
                    <span><strong>Database account.</strong> Your account is stored in XAMPP MySQL. Passwords are hashed by PHP.</span>
                </div>

                <!-- BACKEND INTEGRATION: POST to this page; validate again in PHP,
                     hash the password (password_hash) and insert into users. -->
                <form class="form" method="post" action="register.php" data-form="register">
                    <div class="form-group">
                        <label class="form-label required" for="reg-name">Full name</label>
                        <input class="form-control" type="text" id="reg-name" name="full_name" autocomplete="name" required minlength="3" maxlength="80">
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label required" for="reg-email">Email</label>
                            <input class="form-control" type="email" id="reg-email" name="email" autocomplete="email" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label required" for="reg-phone">Phone</label>
                            <input class="form-control" type="tel" id="reg-phone" name="phone" autocomplete="tel" required data-rule="phone" placeholder="+20 100 000 0000">
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label required" for="reg-password">Password</label>
                        <div class="password-field">
                            <input class="form-control" type="password" id="reg-password" name="password" autocomplete="new-password" required data-rule="password" aria-describedby="reg-password-help">
                            <button class="password-toggle" type="button" aria-label="Show password" aria-pressed="false" aria-controls="reg-password">
                                <svg class="password-toggle__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"></path>
                                    <circle cx="12" cy="12" r="3"></circle>
                                    <path class="password-toggle__slash" d="m3 3 18 18"></path>
                                </svg>
                            </button>
                        </div>
                        <div class="strength" id="reg-password-help">
                            <progress class="bar" max="4" value="0" data-region="strength-bar" aria-label="Password strength"></progress>
                            <span data-region="strength-label">8+ characters, letters and numbers</span>
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label required" for="reg-confirm">Confirm password</label>
                        <div class="password-field">
                            <input class="form-control" type="password" id="reg-confirm" name="password_confirm" autocomplete="new-password" required data-match="password" data-error-match="Passwords do not match.">
                            <button class="password-toggle" type="button" aria-label="Show password" aria-pressed="false" aria-controls="reg-confirm">
                                <svg class="password-toggle__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"></path>
                                    <circle cx="12" cy="12" r="3"></circle>
                                    <path class="password-toggle__slash" d="m3 3 18 18"></path>
                                </svg>
                            </button>
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-check" for="reg-terms">
                            <input type="checkbox" id="reg-terms" name="terms" value="1" required data-error-required="Please accept the terms to continue." aria-describedby="reg-privacy-help">
                            <span>I agree to the terms and the <a href="privacy.php" target="_blank" rel="noopener">privacy policy</a></span>
                        </label>
                        <p class="form-help" id="reg-privacy-help">Read the <a href="privacy.php" target="_blank" rel="noopener">Privacy Policy</a> (opens in a new tab) to see what this demo stores and where.</p>
                    </div>
                    <button class="btn btn-accent btn-block btn-lg" type="submit">Create account</button>
                </form>
            </div>
        </div>
    </div>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>
