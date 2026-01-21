<?php
// reception/banking_update_from_request.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

require_login();
if (!in_array($_SESSION['role'] ?? '', ['receptionist', 'admin'], true)) {
    header("Location: " . rtrim($APP['base_url'] ?? '', '/') . "/index.php");
    exit;
}

if (session_status() === PHP_SESSION_NONE) session_start();
date_default_timezone_set($APP['timezone'] ?? 'Africa/Kampala');

$base = rtrim($APP['base_url'] ?? '', '/');

function h($s): string { return htmlspecialchars((string)$s); }

// -------------------- Flash helpers --------------------
function flash_set(string $type, string $msg): void {
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}
function flash_get(): ?array {
    if (empty($_SESSION['flash'])) return null;
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

// -------------------- CSRF --------------------
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
function csrf_ok(): bool {
    $csrf = $_POST['csrf_token'] ?? '';
    return !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $csrf);
}

function norm_status(string $s): string {
    return strtolower(trim($s));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: {$base}/reception/banking_list.php");
    exit;
}

if (!csrf_ok()) {
    flash_set('danger', 'Invalid session (CSRF). Refresh and try again.');
    header("Location: {$base}/reception/banking_list.php");
    exit;
}

$decl_id = (int)($_POST['id'] ?? 0);
$req_id  = (int)($_POST['req_id'] ?? 0);

if ($decl_id <= 0 || $req_id <= 0) {
    flash_set('danger', 'Invalid request.');
    header("Location: {$base}/reception/banking_list.php");
    exit;
}

// Inputs (sanitize)
$expected_cash      = (float)($_POST['expected_cash'] ?? 0);
$declared_cash      = (float)($_POST['declared_cash'] ?? 0);
$amount_banked      = (float)($_POST['amount_banked'] ?? 0);
$cash_at_hand_after = $declared_cash - $amount_banked;
$variance = $declared_cash - $expected_cash;


$bank_name         = trim((string)($_POST['bank_name'] ?? ''));
$bank_account      = trim((string)($_POST['bank_account'] ?? ''));
$deposit_reference = trim((string)($_POST['deposit_reference'] ?? ''));
$notes             = trim((string)($_POST['notes'] ?? ''));

// Basic validation (adjust as you want)
if ($expected_cash < 0 || $declared_cash < 0 || $amount_banked < 0 || $cash_at_hand_after < 0) {
    flash_set('danger', 'Amounts cannot be negative.');
    header("Location: {$base}/reception/banking_list.php");
    exit;
}

// -------------------- Verify declaration status --------------------
$stD = $mysqli->prepare("SELECT id, declaration_no, status FROM banking_declarations WHERE id=? LIMIT 1");
$stD->bind_param("i", $decl_id);
$stD->execute();
$decl = $stD->get_result()->fetch_assoc();
$stD->close();

if (!$decl) {
    flash_set('danger', 'Declaration not found.');
    header("Location: {$base}/reception/banking_list.php");
    exit;
}

$declNo = (string)$decl['declaration_no'];
$declStatus = norm_status((string)$decl['status']);

if ($declStatus === 'locked') {
    flash_set('warning', "Declaration {$declNo} is LOCKED. You cannot edit it.");
    header("Location: {$base}/reception/banking_list.php");
    exit;
}

// We only allow this path for APPROVED declarations (since it's "update_from_request")
if ($declStatus !== 'approved') {
    flash_set('warning', "This update flow is only for APPROVED declarations (current: {$declStatus}).");
    header("Location: {$base}/reception/banking_list.php");
    exit;
}

// -------------------- Verify edit request is APPROVED and belongs to declaration --------------------
$stR = $mysqli->prepare("
    SELECT id, declaration_id, status
    FROM banking_declaration_edit_requests
    WHERE id=? AND declaration_id=? LIMIT 1
");
$stR->bind_param("ii", $req_id, $decl_id);
$stR->execute();
$req = $stR->get_result()->fetch_assoc();
$stR->close();

if (!$req) {
    flash_set('danger', 'Edit request not found for this declaration.');
    header("Location: {$base}/reception/banking_list.php");
    exit;
}

$reqStatus = norm_status((string)$req['status']);
if ($reqStatus !== 'approved') {
    flash_set('warning', "Edit request is not approved (current: {$reqStatus}).");
    header("Location: {$base}/reception/banking_list.php");
    exit;
}

// ✅ OPTIONAL: enforce "ONE-TIME" use by marking request as "used" after applying
// If you want multi-use, set this false.
$ONE_TIME_REQUEST = true;

// -------------------- Apply update (transaction) --------------------
$mysqli->begin_transaction();

try {
    // Recalculate variance (you can change formula if you use a different logic)
    // Common: variance = declared_cash - expected_cash
    $variance = $declared_cash - $expected_cash;

    $up = $mysqli->prepare("
        UPDATE banking_declarations
        SET expected_cash=?,
            declared_cash=?,
            amount_banked=?,
            cash_at_hand_after=?,
            variance=?,
            bank_name=?,
            bank_account=?,
            deposit_reference=?,
            notes=?
        WHERE id=? AND LOWER(status)='approved'
        LIMIT 1
    ");
    $up->bind_param(
        "ddddsssssi",
        $expected_cash,
        $declared_cash,
        $amount_banked,
        $cash_at_hand_after,
        $variance,
        $bank_name,
        $bank_account,
        $deposit_reference,
        $notes,
        $decl_id
    );
    $up->execute();

    if ($up->affected_rows < 0) {
        $up->close();
        throw new Exception('Failed to update declaration.');
    }
    $up->close();

    if ($ONE_TIME_REQUEST) {
        // Mark request as "completed" by turning it into rejected/closed state.
        // Since your schema currently only has pending/approved/rejected,
        // we set it to rejected with a review_note indicating it was used.
        $by = (int)($_SESSION['user_id'] ?? 0);
        $note = "Applied changes by receptionist (request used).";

        $upR = $mysqli->prepare("
            UPDATE banking_declaration_edit_requests
            SET status='rejected',
                reviewed_by=COALESCE(reviewed_by, ?),
                reviewed_at=COALESCE(reviewed_at, NOW()),
                review_note=CONCAT(COALESCE(review_note,''), IF(COALESCE(review_note,'')='', '', ' | '), ?)
            WHERE id=? AND declaration_id=? AND LOWER(status)='approved'
            LIMIT 1
        ");
        $upR->bind_param("isii", $by, $note, $req_id, $decl_id);
        $upR->execute();
        $upR->close();
    }

    $mysqli->commit();

    flash_set('success', "Declaration {$declNo} updated successfully.");
    header("Location: {$base}/reception/banking_view.php?id={$decl_id}");
    exit;

} catch (Throwable $e) {
    $mysqli->rollback();
    flash_set('danger', "Update failed: " . $e->getMessage());
    header("Location: {$base}/reception/banking_list.php");
    exit;
}
