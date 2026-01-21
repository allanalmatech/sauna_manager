<?php
// pos/open_drawer_secure.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

require_login();

header('Content-Type: application/json; charset=UTF-8');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* Roles allowed */
if (!in_array($_SESSION['role'] ?? '', ['admin', 'receptionist'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

/* POST only */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

/* Password from modal */
$password = trim((string)($_POST['password'] ?? ''));
if ($password === '') {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Password is required']);
    exit;
}

/* Logged-in user */
$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId <= 0) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Session expired']);
    exit;
}

/* Fetch user password */
$stmt = $mysqli->prepare(
    "SELECT password_hash, status FROM users WHERE id = ? LIMIT 1"
);
$stmt->bind_param('i', $userId);
$stmt->execute();
$res = $stmt->get_result();
$user = $res ? $res->fetch_assoc() : null;
$stmt->close();

if (!$user || $user['status'] !== 'active') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Account disabled']);
    exit;
}

/* Verify password */
if (!password_verify($password, $user['password_hash'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Wrong password']);
    exit;
}

/* -------- OPEN DRAWER -------- */
$printer = $APP['cash_drawer_printer_name'] ?? 'XP-80C';
$pin     = (int)($APP['cash_drawer_pin'] ?? 0);

/* Resolve EXE path */
$root = realpath(__DIR__ . '/..'); // sauna_manager
$exe  = $root . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'open_drawer.exe';

if (!$root || !file_exists($exe)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Drawer executable not found']);
    exit;
}

/* Execute */
$cmd = '"' . $exe . '" "' . $printer . '" ' . $pin;
@exec($cmd, $out, $code);

if ((int)$code !== 0) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Drawer failed to open']);
    exit;
}

echo json_encode(['success' => true, 'message' => 'Drawer opened']);
exit;
