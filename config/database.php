
<?php

// The hotel is in Alexandria: "today", check-in times and the 48-hour
// cancellation rule are calculated in Egypt time.
date_default_timezone_set('Africa/Cairo');

$host = 'localhost';
$dbname = 'hotel_reservation';
$username = 'root';
$password = '';

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password
    );

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    // Same clock for MySQL timestamps (created_at, NOW()) and PHP.
    $pdo->exec("SET time_zone = '" . date('P') . "'");

} catch (PDOException $e) {
    error_log("Database connection failed: " . $e->getMessage());
    http_response_code(500);
    die("Database connection failed. Check that MySQL is running in XAMPP and that the hotel_reservation database is imported.");
}
