<?php
/* ==========================================================================
   1. DATABASE CONFIGURATION
   ========================================================================== */
$host    = '127.0.0.1';
$db      = 'attendance_db';
$user    = 'root';
$pass    = ''; // Default XAMPP MySQL root password is blank
$charset = 'utf8mb4';

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";

/* ==========================================================================
   2. PDO OPTIONS
   ========================================================================== */
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

/* ==========================================================================
   3. DATABASE CONNECTION
   ========================================================================== */
try {
    $pdo = new PDO($dsn, $user, $pass, $options);
} catch (PDOException $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    exit('Database connection failed. Please check your database service and configuration.');
}