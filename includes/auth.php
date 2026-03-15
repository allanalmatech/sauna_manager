<?php
// includes/auth.php
declare(strict_types=1);

// Start session safely
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/audit.php';

/**
 * Require user to be logged in
 */
function require_login(): void
{
    if (empty($_SESSION['user_id']) || empty($_SESSION['logged_in'])) {
        header('Location: /login.php');
        exit;
    }

    if (isset($GLOBALS['mysqli']) && $GLOBALS['mysqli'] instanceof mysqli) {
        audit_capture_request($GLOBALS['mysqli']);
    }
}

/**
 * Require specific role (admin or receptionist)
 */
function require_role(string $role): void
{
    if (empty($_SESSION['role']) || $_SESSION['role'] !== $role) {
        http_response_code(403);
        echo "<h3>Access Denied</h3>";
        echo "<p>You do not have permission to access this page.</p>";
        exit;
    }
}

/**
 * Check if logged in (boolean helper)
 */
function is_logged_in(): bool
{
    return !empty($_SESSION['logged_in']);
}

/**
 * Check role (boolean helper)
 */
function has_role(string $role): bool
{
    return isset($_SESSION['role']) && $_SESSION['role'] === $role;
}
