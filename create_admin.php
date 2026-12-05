<?php
// Run once after importing database.sql. Delete this file immediately afterwards.
require_once __DIR__ . '/config.php';
$email = 'admin@example.com';
$name = 'System Administrator';
$stmt = db()->prepare("SELECT id FROM users WHERE email=?");
$stmt->execute([$email]);
if ($stmt->fetch()) { exit('Admin account already exists. Delete create_admin.php now.'); }
$password = bin2hex(random_bytes(8));
$stmt = db()->prepare("INSERT INTO users (name,email,password_hash,role,is_active) VALUES (?,?,?,'admin',1)");
$stmt->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT)]);
echo "Admin created.<br>Email: " . e($email) . "<br>Temporary password: " . e($password) . "<br><strong>Copy this password, sign in, and delete create_admin.php immediately.</strong>";
