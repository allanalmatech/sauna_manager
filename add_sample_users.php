<?php
// add_sample_users.php
// Run ONCE after database import, then DELETE this file for security.

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// SAFETY CHECK: prevent re-run
$check = $mysqli->query("SELECT COUNT(*) AS cnt FROM users");
$row = $check ? $check->fetch_assoc() : null;
if ($row && (int)$row['cnt'] > 1) {
    die('Sample users already exist. Delete this file.');
}

// Helper to hash passwords
function make_hash(string $password): string {
    return password_hash($password, PASSWORD_DEFAULT);
}

// Sample users
$users = [
    [
        'full_name' => 'Admin User',
        'username'  => 'admin',
        'password'  => 'admin123',
        'role'      => 'admin'
    ],
    [
        'full_name' => 'Reception One',
        'username'  => 'reception1',
        'password'  => 'reception123',
        'role'      => 'receptionist'
    ],
    [
        'full_name' => 'Reception Two',
        'username'  => 'reception2',
        'password'  => 'reception123',
        'role'      => 'receptionist'
    ]
];

// Insert users
$stmt = $mysqli->prepare(
    "INSERT INTO users (full_name, username, password_hash, role, status)
     VALUES (?, ?, ?, ?, 'active')"
);

if (!$stmt) {
    die('Prepare failed: ' . $mysqli->error);
}

foreach ($users as $u) {
    $hash = make_hash($u['password']);
    $stmt->bind_param(
        'ssss',
        $u['full_name'],
        $u['username'],
        $hash,
        $u['role']
    );
    $stmt->execute();
}

$stmt->close();

echo "<h3>Sample users created successfully</h3>";
echo "<ul>";
echo "<li>Admin → username: <b>admin</b> | password: <b>admin123</b></li>";
echo "<li>Receptionist → username: <b>reception1</b> | password: <b>reception123</b></li>";
echo "<li>Receptionist → username: <b>reception2</b> | password: <b>reception123</b></li>";
echo "</ul>";
echo "<p style='color:red'><b>IMPORTANT:</b> Delete <code>add_sample_users.php</code> after running.</p>";
