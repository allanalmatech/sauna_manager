<?php
// index.php
declare(strict_types=1);

require_once __DIR__ . '/config/app.php';      // expects optional $APP
require_once __DIR__ . '/includes/auth.php';   // session + helpers

// If auth.php doesn't start session, do it here safely
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// If not logged in -> go to login
if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// Redirect based on role
$role = $_SESSION['role'] ?? '';

if ($role === 'admin') {
    header('Location: admin/dashboard.php');
    exit;
}

if ($role === 'receptionist') {
    header('Location: reception/dashboard.php');
    exit;
}

// Unknown role (safety)
session_destroy();
header('Location: login.php?err=role');
exit;
