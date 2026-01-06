<?php
// includes/db.php
// PDO connection for project "automated_lecture" (XAMPP defaults).
// Adjust $dbUser/$dbPass if you use different credentials.

$host   = '127.0.0.1';
$dbName = 'automated_lecture';
$dbUser = 'root';
$dbPass = '';
$charset = 'utf8mb4';

$options = [
  PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
  PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
  // connect to MySQL server first (no database) so we can create DB if missing
  $pdo = new PDO("mysql:host={$host};charset={$charset}", $dbUser, $dbPass, $options);

  // create database if it doesn't exist
  $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET {$charset} COLLATE {$charset}_general_ci");

  // reconnect using the database
  $pdo = new PDO("mysql:host={$host};dbname={$dbName};charset={$charset}", $dbUser, $dbPass, $options);
} catch (PDOException $e) {
  // In development show message. In production log and show friendly message.
  die("Database connection failed: " . $e->getMessage());
}
