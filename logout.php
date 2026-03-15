<?php
// logout.php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/audit.php';

// Start session safely
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Unset all session variables
if (isset($_SESSION['user_id']) && (int)$_SESSION['user_id'] > 0) {
    audit_log($mysqli, (int)$_SESSION['user_id'], 'auth:logout', ['username' => (string)($_SESSION['username'] ?? '')]);
}

$_SESSION = [];

// Destroy the session
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

session_destroy();

// Redirect to login page
header('Location: login.php?logged_out=1');
exit;
