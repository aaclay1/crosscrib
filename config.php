<?php
// Fill these in with your Hostinger MySQL database credentials.
// hPanel -> Databases -> MySQL Databases will show you the database name,
// username, and host (usually 'localhost'). You set the password when
// you created the database user.

define('DB_HOST', 'localhost');
define('DB_NAME', 'u288510777_crosscrib');
define('DB_USER', 'u288510777_crosscrib');
define('DB_PASS', 'dewer2Q1');

function get_db() {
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
