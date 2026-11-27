<?php
// Database settings live in config.local.php (NOT in git).
// Create config.local.php next to this file on the server with:
//   <?php
//   define('DB_HOST', 'localhost');
//   define('DB_NAME', 'your_db_name');
//   define('DB_USER', 'your_db_user');
//   define('DB_PASS', 'your_db_password');
if (file_exists(__DIR__ . '/config.local.php')) {
    require __DIR__ . '/config.local.php';
}

function get_db() {
    if (!defined('DB_HOST') || !defined('DB_NAME') || !defined('DB_USER') || !defined('DB_PASS')) {
        throw new RuntimeException('config.local.php is missing or incomplete on the server - create it next to config.php with the database settings.');
    }
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
            DB_USER,
            DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }
    return $pdo;
}
