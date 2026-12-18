<?php
$pageTitle   = 'Privacy Policy';
$pageId      = 'privacy';
require __DIR__ . '/includes/header.php';
?>
<main id="main" class="main-content">
    <div class="container container-md">
        <div class="page-header">
            <div>
                <h1 class="page-title">Privacy Policy</h1>
                <p class="text-muted mb-0">The Developers Hotel reservation website — MySQL database integration. Last updated 15 December 2026.</p>
            </div>
        </div>

        <div class="alert alert-warning" role="note">
            <span><strong>Local database notice.</strong> This project runs against a local XAMPP MySQL database. It is a development system, not a production hotel service.</span>
        </div>

        <div class="card">
            <div class="card-body stack">
                <section aria-labelledby="pp-summary">
                    <h2 class="text-xl" id="pp-summary">Summary</h2>
                    <p>Accounts, rooms, reservations, payments, reviews, staff requests, complaints and settings are sent to the PHP API and stored in the local <code>hotel_reservation</code> MySQL database.</p>
                </section>

                <section aria-labelledby="pp-collected">
                    <h2 class="text-xl" id="pp-collected">What is stored in the database</h2>
                    <p>The PHP API stores the following records in MySQL:</p>
                    <ul class="stack">
                        <li><strong>Accounts you register:</strong> full name, email address, phone number and a PHP password hash.</li>
                        <li><strong>Your sign-in:</strong> a server session identifies the signed-in user and role.</li>
                        <li><strong>Bookings and reviews:</strong> the guest name, email, phone number, dates, special requests and reviews you enter.</li>
                        <li><strong>Payments:</strong> the payment method, amount, status and the last four digits of a card, shown on the receipt. The full card number and security code (CVC) are never stored or sent anywhere; they are cleared from the form when you submit it. No real payment is processed.</li>
                        <li><strong>Staff and admin records:</strong> room-service requests, complaints, room details and photos uploaded by an admin (resized), hotel settings, and an activity log of price, booking and payment actions that includes the email address of the signed-in user who made each change.</li>
                        <li><strong>Preferences:</strong> language and currency choices may remain in browser storage.</li>
                    </ul>
                </section>

                <section aria-labelledby="pp-not">
                    <h2 class="text-xl" id="pp-not">What this website does not do</h2>
                    <ul class="stack">
                        <li>It does not send records to an external company.</li>
                        <li>It uses a PHP session cookie for sign-in and does not use analytics or advertising scripts.</li>
                        <li>It does not load scripts, fonts or images from third-party servers; room photos are stored with the website (sources are listed in <code>assets/images/rooms/CREDITS.md</code>).</li>
                    </ul>
                    <p>The web server that delivers these pages may keep standard request logs (such as IP address, time and the page requested), depending on how and where the website is run.</p>
                </section>

                <section aria-labelledby="pp-use">
                    <h2 class="text-xl" id="pp-use">How the information is used</h2>
                    <p>The database records are used to show bookings, calculate prices, display receipts, separate guest, staff and admin screens, and show the activity log.</p>
                </section>

                <section aria-labelledby="pp-choices">
                    <h2 class="text-xl" id="pp-choices">Your choices and deleting your data</h2>
                    <ul class="stack">
                        <li>Use <strong>Reset database sample data</strong> in the banner to restore the original sample records and sign out.</li>
                        <li>Database records remain in XAMPP MySQL until they are changed or reset.</li>
                    </ul>
                </section>

                <section aria-labelledby="pp-contact">
                    <h2 class="text-xl" id="pp-contact">Contact</h2>
                    <p>Questions about this local project can be sent to the project team. Sample hotel address: 12 Corniche Road, Alexandria.</p>
                </section>
            </div>
        </div>

        <p class="mt-4"><a href="register.php">Back to registration</a></p>
    </div>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>
