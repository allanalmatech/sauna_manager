<?php
// reception/banking_edit_request.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

// OPTIONAL notifications
$hasNotify = file_exists(__DIR__ . '/../includes/notifications.php');
if ($hasNotify) require_once __DIR__ . '/../includes/notifications.php';

require_login();
if (!in_array($_SESSION['role'] ?? '', ['receptionist', 'admin'], true)) {
    header("Location: " . rtrim($APP['base_url'] ?? '', '/') . "/index.php");
    exit;
}

if (session_status() === PHP_SESSION_NONE) session_start();

date_default_timezone_set($APP['timezone'] ?? 'Africa/Kampala');
$base = rtrim($APP['base_url'] ?? '', '/');

function h($s): string { return htmlspecialchars((string)$s); }
function norm_status(string $s): string { return strtolower(trim($s)); }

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

// -------------------- Inputs --------------------
$id = (int)($_GET['id'] ?? ($_POST['id'] ?? 0));
if ($id <= 0) {
    flash_set('danger', 'Invalid declaration ID.');
    header("Location: {$base}/reception/banking_list.php");
    exit;
}

// -------------------- Ensure table exists (safe auto-create) --------------------
// EDITED: Removed UNIQUE KEY so you can keep a history of requests.
// We enforce "only one pending" in code instead.
$mysqli->query("
CREATE TABLE IF NOT EXISTS banking_declaration_edit_requests (
  id INT AUTO_INCREMENT PRIMARY KEY,
  declaration_id INT NOT NULL,
  requested_by INT NOT NULL,
  request_note TEXT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'pending',  -- pending|approved|rejected
  requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reviewed_by INT NULL,
  reviewed_at DATETIME NULL,
  review_note TEXT NULL,
  INDEX (declaration_id),
  INDEX (requested_by),
  INDEX (status),
  CONSTRAINT fk_editreq_decl FOREIGN KEY (declaration_id) REFERENCES banking_declarations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

// -------------------- Load declaration --------------------
$st = $mysqli->prepare("
    SELECT id, declaration_no, declaration_date, status
    FROM banking_declarations
    WHERE id=? LIMIT 1
");
$st->bind_param("i", $id);
$st->execute();
$decl = $st->get_result()->fetch_assoc();
$st->close();

if (!$decl) {
    flash_set('danger', 'Declaration not found.');
    header("Location: {$base}/reception/banking_list.php");
    exit;
}

$declStatus = norm_status((string)$decl['status']);
$declNo     = (string)$decl['declaration_no'];

// -------------------- Workflow enforcement --------------------
// ✅ Only APPROVED requires edit request
// ✅ LOCKED cannot request edits
// ✅ PENDING should be edited directly (not here)
// ✅ REJECTED behavior: here we treat as "edit directly" (like pending). Change if you want.
if ($declStatus !== 'approved') {
    if ($declStatus === 'locked') {
        flash_set('warning', "Declaration {$declNo} is LOCKED. You cannot request edits.");
    } elseif ($declStatus === 'pending') {
        flash_set('info', "Declaration {$declNo} is PENDING. Edit it directly (no admin approval required).");
        header("Location: {$base}/reception/banking_edit.php?id={$id}");
        exit;
    } elseif ($declStatus === 'rejected') {
        // treat rejected as editable directly (your earlier note said “your choice”)
        flash_set('info', "Declaration {$declNo} is REJECTED. Edit it directly to correct it.");
        header("Location: {$base}/reception/banking_edit.php?id={$id}");
        exit;
    } else {
        flash_set('warning', "Edit requests are only for APPROVED declarations (current: {$declStatus}).");
    }
    header("Location: {$base}/reception/banking_list.php");
    exit;
}

// -------------------- Check if a pending request already exists --------------------
$pendingReq = null;
$chk = $mysqli->prepare("
    SELECT r.id, r.request_note, r.requested_at, u.full_name AS requested_by_name
    FROM banking_declaration_edit_requests r
    LEFT JOIN users u ON u.id = r.requested_by
    WHERE r.declaration_id=? AND LOWER(r.status)='pending'
    ORDER BY r.id DESC
    LIMIT 1
");
$chk->bind_param("i", $id);
$chk->execute();
$pendingReq = $chk->get_result()->fetch_assoc();
$chk->close();

// -------------------- Handle POST (submit request) --------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        flash_set('danger', 'Invalid session (CSRF). Refresh and try again.');
        header("Location: {$base}/reception/banking_edit_request.php?id={$id}");
        exit;
    }

    // only receptionist should submit requests (admin can view page but shouldn’t create requests)
    if (($_SESSION['role'] ?? '') !== 'receptionist') {
        flash_set('danger', 'Only receptionists can submit edit requests.');
        header("Location: {$base}/reception/banking_edit_request.php?id={$id}");
        exit;
    }

    // if already pending, do not create another
    if ($pendingReq) {
        flash_set('warning', "A pending edit request already exists for {$declNo}. Wait for admin approval.");
        header("Location: {$base}/reception/banking_list.php");
        exit;
    }

    $requested_by = (int)($_SESSION['user_id'] ?? 0);
    $note = trim((string)($_POST['request_note'] ?? ''));

    // keep note if empty? allow, but require at least 5 chars is nicer — your choice
    // We'll allow empty, but if you want enforce:
    // if (mb_strlen($note) < 5) { ... }

    $ins = $mysqli->prepare("
        INSERT INTO banking_declaration_edit_requests (declaration_id, requested_by, request_note, status)
        VALUES (?, ?, ?, 'pending')
    ");
    $ins->bind_param("iis", $id, $requested_by, $note);
    $ok = $ins->execute();
    $ins->close();

    if ($ok) {
        // notify admin(s)
        if (function_exists('notify_role')) {
            notify_role(
                $mysqli,
                'admin',
                'Banking edit request',
                "Edit requested for declaration {$declNo}." . ($note ? " Note: {$note}" : ""),
                "{$base}/admin/banking_requests.php?status=pending"
            );
        }

        flash_set('success', "Edit request submitted for {$declNo}. Admin will review it.");
        header("Location: {$base}/reception/banking_list.php");
        exit;
    }

    flash_set('danger', 'Failed to submit edit request. Try again.');
    header("Location: {$base}/reception/banking_edit_request.php?id={$id}");
    exit;
}

// -------------------- Page --------------------
$page_title = "Request Edit";
require_once __DIR__ . '/../includes/header.php';

if (($_SESSION['role'] ?? '') === 'admin') {
    require_once __DIR__ . '/../includes/sidebar_admin.php';
} else {
    require_once __DIR__ . '/../includes/sidebar_reception.php';
}

$flash = flash_get();
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Request Edit</h4>
    <small class="text-muted">
      Declaration <span class="fw-semibold"><?php echo h($declNo); ?></span>
      — Date <?php echo h(date('Y-m-d', strtotime((string)$decl['declaration_date']))); ?>
      — Status <span class="badge text-bg-success">APPROVED</span>
    </small>
  </div>
  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/reception/banking_list.php">Back</a>
    <a class="btn btn-outline-primary" href="<?php echo $base; ?>/reception/banking_view.php?id=<?php echo (int)$id; ?>">View</a>
  </div>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo h($flash['type']); ?>">
    <?php echo h($flash['msg']); ?>
  </div>
<?php endif; ?>

<div class="card shadow-sm">
  <div class="card-body">

    <div class="alert alert-warning mb-3">
      This declaration is <b>APPROVED</b>. You cannot edit it directly.
      Submit an edit request so an admin can approve changes before they apply.
    </div>

    <?php if ($pendingReq): ?>
      <div class="alert alert-info">
        <div class="fw-semibold">A pending edit request already exists.</div>
        <div class="small text-muted">
          Requested by: <?php echo h($pendingReq['requested_by_name'] ?? '—'); ?> |
          On: <?php echo h($pendingReq['requested_at'] ?? '—'); ?>
        </div>
        <?php if (!empty($pendingReq['request_note'])): ?>
          <hr class="my-2">
          <div><b>Note:</b> <?php echo h($pendingReq['request_note']); ?></div>
        <?php endif; ?>
        <div class="mt-2">
          <a class="btn btn-sm btn-outline-secondary" href="<?php echo $base; ?>/reception/banking_list.php">OK</a>
        </div>
      </div>
    <?php else: ?>

      <?php if (($_SESSION['role'] ?? '') !== 'receptionist'): ?>
        <div class="alert alert-secondary">
          You are logged in as <b>admin</b>. This page is for receptionist edit requests.
        </div>
      <?php endif; ?>

      <form method="post" action="">
        <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
        <input type="hidden" name="id" value="<?php echo (int)$id; ?>">

        <div class="mb-3">
          <label class="form-label">Reason / Note (optional)</label>
          <textarea name="request_note" class="form-control" rows="4"
                    placeholder="Explain what you want to change and why..."></textarea>
          <div class="form-text">
            Example: “Bank slip amount corrected from 200,000 to 250,000” or “Wrong shift selected”.
          </div>
        </div>

        <div class="d-flex gap-2">
          <button class="btn btn-primary"
                  <?php echo (($_SESSION['role'] ?? '') !== 'receptionist') ? 'disabled' : ''; ?>
                  onclick="return confirm('Submit edit request to admin?')">
            Submit Request
          </button>
          <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/reception/banking_list.php">Cancel</a>
        </div>
      </form>

    <?php endif; ?>

  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
