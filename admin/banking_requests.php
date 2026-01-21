<?php
// admin/banking_requests.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

// OPTIONAL notifications
$hasNotify = file_exists(__DIR__ . '/../includes/notifications.php');
if ($hasNotify) require_once __DIR__ . '/../includes/notifications.php';

require_login();
require_role('admin');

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

// -------------------- Ensure table exists (safe) --------------------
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
  INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

// -------------------- Handle Approve / Reject --------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrf)) {
        flash_set('danger', 'Invalid session (CSRF). Refresh and try again.');
        header("Location: {$base}/admin/banking_requests.php");
        exit;
    }

    $action = $_POST['action'] ?? '';
    $req_id = (int)($_POST['request_id'] ?? 0);
    $admin_id = (int)($_SESSION['user_id'] ?? 0);
    $review_note = trim((string)($_POST['review_note'] ?? ''));

    if ($req_id <= 0 || !in_array($action, ['approve','reject'], true)) {
        flash_set('danger', 'Invalid request.');
        header("Location: {$base}/admin/banking_requests.php");
        exit;
    }

    // Load request + declaration status
    $st = $mysqli->prepare("
        SELECT
          r.id,
          r.declaration_id,
          r.status AS req_status,
          r.request_note,
          r.requested_by,
          d.declaration_no,
          d.status AS decl_status
        FROM banking_declaration_edit_requests r
        JOIN banking_declarations d ON d.id = r.declaration_id
        WHERE r.id = ?
        LIMIT 1
    ");
    $st->bind_param("i", $req_id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();

    if (!$row) {
        flash_set('danger', 'Edit request not found.');
        header("Location: {$base}/admin/banking_requests.php");
        exit;
    }

    $reqStatus = norm_status((string)$row['req_status']);
    $declStatus = norm_status((string)$row['decl_status']);
    $declNo = (string)$row['declaration_no'];
    $declId = (int)$row['declaration_id'];

    // only pending requests can be processed
    if ($reqStatus !== 'pending') {
        flash_set('warning', "Nothing changed. Request is already {$reqStatus}.");
        header("Location: {$base}/admin/banking_requests.php");
        exit;
    }

    // Workflow rules
    if ($action === 'approve') {
        // ✅ only approve if declaration is APPROVED (not locked, not pending)
        if ($declStatus === 'locked') {
            flash_set('warning', "Cannot approve: Declaration {$declNo} is LOCKED.");
            header("Location: {$base}/admin/banking_requests.php");
            exit;
        }
        if ($declStatus !== 'approved') {
            flash_set('warning', "Cannot approve: Declaration {$declNo} is not APPROVED (current: {$declStatus}).");
            header("Location: {$base}/admin/banking_requests.php");
            exit;
        }

        $up = $mysqli->prepare("
            UPDATE banking_declaration_edit_requests
            SET status='approved', reviewed_by=?, reviewed_at=NOW(), review_note=?
            WHERE id=? AND LOWER(status)='pending'
        ");
        $up->bind_param("isi", $admin_id, $review_note, $req_id);
        $up->execute();
        $affected = $up->affected_rows;
        $up->close();

        if ($affected > 0) {
            // notify receptionist(s)
            if (function_exists('notify_role')) {
                notify_role(
                    $mysqli,
                    'receptionist',
                    'Edit request approved',
                    "Edit request for declaration {$declNo} was approved. You may now edit.",
                    "{$base}/reception/banking_edit.php?id={$declId}&req={$req_id}"
                );
            }
            flash_set('success', "Approved edit request #{$req_id} for {$declNo}.");
        } else {
            flash_set('warning', "Nothing changed (maybe already processed).");
        }

        header("Location: {$base}/admin/banking_requests.php");
        exit;
    }

    if ($action === 'reject') {
        $up = $mysqli->prepare("
            UPDATE banking_declaration_edit_requests
            SET status='rejected', reviewed_by=?, reviewed_at=NOW(), review_note=?
            WHERE id=? AND LOWER(status)='pending'
        ");
        $up->bind_param("isi", $admin_id, $review_note, $req_id);
        $up->execute();
        $affected = $up->affected_rows;
        $up->close();

        if ($affected > 0) {
            // notify receptionist(s)
            if (function_exists('notify_role')) {
                notify_role(
                    $mysqli,
                    'receptionist',
                    'Edit request rejected',
                    "Edit request for declaration {$declNo} was rejected." . ($review_note ? " Note: {$review_note}" : ""),
                    "{$base}/reception/banking_view.php?id={$declId}"
                );
            }
            flash_set('success', "Rejected edit request #{$req_id} for {$declNo}.");
        } else {
            flash_set('warning', "Nothing changed (maybe already processed).");
        }

        header("Location: {$base}/admin/banking_requests.php");
        exit;
    }
}

// -------------------- Filters --------------------
$status = norm_status((string)($_GET['status'] ?? 'pending'));
$from   = (string)($_GET['from'] ?? date('Y-m-01'));
$to     = (string)($_GET['to'] ?? date('Y-m-d'));

$allowed_status = ['all','pending','approved','rejected'];
if (!in_array($status, $allowed_status, true)) $status = 'pending';

$where = "WHERE DATE(r.requested_at) BETWEEN ? AND ?";
$params = [$from, $to];
$types = "ss";

if ($status !== 'all') {
    $where .= " AND LOWER(r.status) = ?";
    $params[] = $status;
    $types .= "s";
}

// -------------------- Fetch requests --------------------
$sql = "
SELECT
  r.id,
  r.declaration_id,
  r.status AS req_status,
  r.request_note,
  r.requested_at,
  r.review_note,
  r.reviewed_at,
  d.declaration_no,
  d.status AS decl_status,
  u1.full_name AS requested_by_name,
  u2.full_name AS reviewed_by_name
FROM banking_declaration_edit_requests r
JOIN banking_declarations d ON d.id = r.declaration_id
LEFT JOIN users u1 ON u1.id = r.requested_by
LEFT JOIN users u2 ON u2.id = r.reviewed_by
{$where}
ORDER BY
  CASE WHEN LOWER(r.status)='pending' THEN 0 ELSE 1 END,
  r.requested_at DESC,
  r.id DESC
";

$st = $mysqli->prepare($sql);
$st->bind_param($types, ...$params);
$st->execute();
$rs = $st->get_result();

$rows = [];
if ($rs) while ($r = $rs->fetch_assoc()) $rows[] = $r;
$st->close();

// -------------------- Page --------------------
$page_title = "Banking Edit Requests";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_admin.php';
$flash = flash_get();

function badge(string $s): string {
    $x = norm_status($s);
    $map = [
        'pending'  => 'text-bg-warning',
        'approved' => 'text-bg-success',
        'rejected' => 'text-bg-danger',
        'locked'   => 'text-bg-dark',
    ];
    $cls = $map[$x] ?? 'text-bg-secondary';
    return '<span class="badge ' . $cls . '">' . h(strtoupper($x ?: 'unknown')) . '</span>';
}
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Banking Edit Requests</h4>
    <small class="text-muted">Approve or reject receptionist edit requests for approved declarations.</small>
  </div>

  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/admin/banking.php">Back to Declarations</a>
  </div>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo h($flash['type']); ?>">
    <?php echo h($flash['msg']); ?>
  </div>
<?php endif; ?>

<div class="card shadow-sm mb-3">
  <div class="card-body">
    <form class="row g-2 align-items-end" method="get" action="">
      <div class="col-12 col-md-3">
        <label class="form-label">From</label>
        <input type="date" name="from" class="form-control" value="<?php echo h($from); ?>">
      </div>
      <div class="col-12 col-md-3">
        <label class="form-label">To</label>
        <input type="date" name="to" class="form-control" value="<?php echo h($to); ?>">
      </div>
      <div class="col-12 col-md-3">
        <label class="form-label">Status</label>
        <select name="status" class="form-select">
          <?php foreach ($allowed_status as $stt): ?>
            <option value="<?php echo h($stt); ?>" <?php echo ($status === $stt ? 'selected' : ''); ?>>
              <?php echo h(ucfirst($stt)); ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-12 col-md-3 d-grid">
        <button class="btn btn-primary">Filter</button>
      </div>
    </form>
  </div>
</div>

<div class="card shadow-sm">
  <div class="table-responsive">
    <table class="table table-sm mb-0 align-middle">
      <thead class="table-light">
        <tr>
          <th>Req #</th>
          <th>Decl #</th>
          <th>Req Status</th>
          <th>Decl Status</th>
          <th>Requested By</th>
          <th>Requested At</th>
          <th>Note</th>
          <th>Reviewed By</th>
          <th>Reviewed At</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="10" class="text-muted p-3">No edit requests found.</td></tr>
        <?php else: foreach ($rows as $r): ?>
          <?php
            $reqStatus = norm_status((string)$r['req_status']);
            $declStatus = norm_status((string)$r['decl_status']);
            $declId = (int)$r['declaration_id'];
            $reqId  = (int)$r['id'];
          ?>
          <tr>
            <td class="fw-semibold"><?php echo h($reqId); ?></td>

            <td>
              <a href="<?php echo $base; ?>/reception/banking_view.php?id=<?php echo $declId; ?>" class="text-decoration-none">
                <?php echo h((string)$r['declaration_no']); ?>
              </a>
            </td>

            <td><?php echo badge($reqStatus); ?></td>
            <td><?php echo badge($declStatus); ?></td>

            <td><?php echo h($r['requested_by_name'] ?? '—'); ?></td>
            <td class="text-muted"><?php echo h($r['requested_at'] ?? '—'); ?></td>

            <td class="text-muted" style="max-width: 360px;">
              <?php echo h($r['request_note'] ?? ''); ?>
              <?php if (!empty($r['review_note'])): ?>
                <div class="small mt-1"><b>Admin note:</b> <?php echo h($r['review_note']); ?></div>
              <?php endif; ?>
            </td>

            <td><?php echo h($r['reviewed_by_name'] ?? '—'); ?></td>
            <td class="text-muted"><?php echo h($r['reviewed_at'] ?? '—'); ?></td>

            <td class="text-end">
              <?php if ($reqStatus === 'pending'): ?>
                <form method="post" class="d-inline">
                  <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                  <input type="hidden" name="request_id" value="<?php echo $reqId; ?>">
                  <input type="hidden" name="action" value="approve">
                  <input type="hidden" name="review_note" value="">
                  <button class="btn btn-sm btn-success"
                          onclick="return confirm('Approve this edit request?');">
                    Approve
                  </button>
                </form>

                <form method="post" class="d-inline">
                  <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                  <input type="hidden" name="request_id" value="<?php echo $reqId; ?>">
                  <input type="hidden" name="action" value="reject">
                  <input type="hidden" name="review_note" value="">
                  <button class="btn btn-sm btn-danger"
                          onclick="return confirm('Reject this edit request?');">
                    Reject
                  </button>
                </form>
              <?php else: ?>
                <a class="btn btn-sm btn-outline-secondary"
                   href="<?php echo $base; ?>/reception/banking_view.php?id=<?php echo $declId; ?>">
                  View
                </a>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
