<?php
// admin/receipts.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

require_login();
require_role('admin');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set($APP['timezone'] ?? 'Africa/Kampala');

$base     = rtrim($APP['base_url'] ?? '', '/');
$currency = $APP['currency'] ?? 'UGX';

// -------------------- Helpers --------------------
function h($s): string { return htmlspecialchars((string)$s); }
function nf($n): string { return number_format((float)$n, 0); }
function badge_class(string $status): string {
    return match (strtolower($status)) {
        'approved' => 'success',
        'pending'  => 'warning text-dark',
        'rejected' => 'danger',
        default    => 'secondary',
    };
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function flash_set(string $type, string $msg): void {
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}

function flash_get(): ?array {
    if (empty($_SESSION['flash'])) return null;
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session token. Refresh and try again.');
        header('Location: ' . $_SERVER['REQUEST_URI']);
        exit;
    }

    $receipt_id = (int)($_POST['receipt_id'] ?? 0);
    $action = strtolower(trim((string)($_POST['action'] ?? '')));
    $admin_id = (int)($_SESSION['user_id'] ?? 0);

    if ($receipt_id <= 0 || !in_array($action, ['approve', 'reject'], true)) {
        flash_set('warning', 'Invalid approval request.');
        header('Location: ' . $_SERVER['REQUEST_URI']);
        exit;
    }

    if ($action === 'approve') {
        $actStmt = $mysqli->prepare(
            "UPDATE receipts
             SET approval_status='Approved', approved_by=?, approved_at=NOW()
             WHERE id=? AND COALESCE(approval_status,'Approved')='Pending'"
        );
        $actStmt->bind_param('ii', $admin_id, $receipt_id);
        $actStmt->execute();
        $affected = $actStmt->affected_rows;
        $actStmt->close();

        flash_set($affected > 0 ? 'success' : 'warning', $affected > 0 ? 'Receipt approved and now live.' : 'Receipt was not pending.');
    } else {
        $actStmt = $mysqli->prepare(
            "UPDATE receipts
             SET approval_status='Rejected', approved_by=?, approved_at=NOW()
             WHERE id=? AND COALESCE(approval_status,'Approved')='Pending'"
        );
        $actStmt->bind_param('ii', $admin_id, $receipt_id);
        $actStmt->execute();
        $affected = $actStmt->affected_rows;
        $actStmt->close();

        flash_set($affected > 0 ? 'success' : 'warning', $affected > 0 ? 'Receipt rejected.' : 'Receipt was not pending.');
    }

    header('Location: ' . $_SERVER['REQUEST_URI']);
    exit;
}

$flash = flash_get();

// -------------------- Filters --------------------
$q    = trim($_GET['q'] ?? '');
$from = $_GET['from'] ?? date('Y-m-01');
$to   = $_GET['to'] ?? date('Y-m-d');
$status = strtolower(trim((string)($_GET['status'] ?? 'all')));
$allowed_status = ['all', 'pending', 'approved', 'rejected'];
if (!in_array($status, $allowed_status, true)) $status = 'all';

$fromDT = $from . ' 00:00:00';
$toDT   = $to . ' 23:59:59';

// -------------------- Build query --------------------
$where  = "WHERE r.created_at BETWEEN ? AND ?";
$types  = "ss";
$params = [$fromDT, $toDT];

if ($q !== '') {
    $where .= " AND (
        r.receipt_no LIKE ?
        OR r.customer_name LIKE ?
        OR r.customer_phone LIKE ?
        OR r.barcode_value LIKE ?
        OR r.valuables_note LIKE ?
    )";
    $types .= "sssss";
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like, $like);
}

if ($status !== 'all') {
    $where .= " AND COALESCE(r.approval_status,'Approved') = ?";
    $types .= 's';
    $params[] = ucfirst($status);
}

// -------------------- Pagination --------------------
$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 15;
$offset = ($page - 1) * $per_page;

// Count total
$countStmt = $mysqli->prepare("SELECT COUNT(*) AS cnt FROM receipts r {$where}");
$countStmt->bind_param($types, ...$params);
$countStmt->execute();
$countRes = $countStmt->get_result();
$total_rows = (int)(($countRes ? $countRes->fetch_assoc()['cnt'] : 0));
$countStmt->close();

$total_pages = (int)ceil($total_rows / $per_page);

// Fetch rows
$sql = "
SELECT
  r.id,
  r.receipt_no,
  r.customer_name,
  r.customer_phone,
  s.name AS service_name,
  r.amount_paid,
  r.payment_method,
  r.valuables_note,
  r.barcode_value,
  COALESCE(r.approval_status,'Approved') AS approval_status,
  r.approved_at,
  r.created_at,
  u.full_name AS created_by_name,
  ua.full_name AS approved_by_name
FROM receipts r
LEFT JOIN services s ON s.id = r.service_id
LEFT JOIN users u ON u.id = r.created_by
LEFT JOIN users ua ON ua.id = r.approved_by
{$where}
ORDER BY r.created_at DESC, r.id DESC
LIMIT {$per_page} OFFSET {$offset}
";


$stmt = $mysqli->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$res = $stmt->get_result();

$rows = [];
if ($res) while ($r = $res->fetch_assoc()) $rows[] = $r;
$stmt->close();

// Totals (filtered)
$totStmt = $mysqli->prepare("
  SELECT
    COALESCE(SUM(r.amount_paid),0) AS total_amount
  FROM receipts r
  {$where}
");
$totStmt->bind_param($types, ...$params);
$totStmt->execute();
$totRes = $totStmt->get_result();
$tot = $totRes ? $totRes->fetch_assoc() : ['total_amount' => 0];
$totStmt->close();

$page_title = "Receipts";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_admin.php';

// Build pagination links preserving filters
function build_url(array $extra): string {
    $params = $_GET;
    foreach ($extra as $k => $v) $params[$k] = $v;
    return '?' . http_build_query($params);
}
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Receipts</h4>
    <small class="text-muted">Reception captures entries; approve to make receipt live.</small>
  </div>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo h($flash['type']); ?> mb-3"><?php echo h($flash['msg']); ?></div>
<?php endif; ?>

<div class="card shadow-sm mb-3">
  <div class="card-body">
    <form class="row g-2 align-items-end" method="get">
      <div class="col-12 col-md-4">
        <label class="form-label">Search</label>
        <input type="text" name="q" class="form-control" placeholder="Receipt no, barcode, name, phone..."
               value="<?php echo h($q); ?>">
      </div>
      <div class="col-12 col-md-3">
        <label class="form-label">From</label>
        <input type="date" name="from" class="form-control" value="<?php echo h($from); ?>">
      </div>
      <div class="col-12 col-md-3">
        <label class="form-label">To</label>
        <input type="date" name="to" class="form-control" value="<?php echo h($to); ?>">
      </div>
      <div class="col-12 col-md-2">
        <label class="form-label">Status</label>
        <select name="status" class="form-select">
          <?php foreach ($allowed_status as $st): ?>
            <option value="<?php echo h($st); ?>" <?php echo $status === $st ? 'selected' : ''; ?>><?php echo h(ucfirst($st)); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-12 d-grid">
        <button class="btn btn-primary">Filter</button>
      </div>
    </form>

    <hr>

    <div class="d-flex flex-wrap justify-content-between gap-2">
      <div class="text-muted">
        Showing <b><?php echo (int)$total_rows; ?></b> receipt(s)
      </div>
      <div>
        Total Amount (filtered): <b><?php echo nf($tot['total_amount']); ?> <?php echo h($currency); ?></b>
      </div>
    </div>
  </div>
</div>

<div class="card shadow-sm">
  <div class="card-header fw-semibold">Receipt List</div>

  <div class="table-responsive">
    <table class="table table-sm mb-0">
      <thead>
        <tr>
          <th>Date</th>
          <th>Receipt #</th>
          <th>Customer</th>
          <th>Service</th>
          <th>Payment</th>
          <th class="text-end">Amount</th>
          <th>Valuables</th>
          <th>Barcode</th>
          <th>Status</th>
          <th>Created By</th>
          <th>Approved By</th>
          <th class="text-end">View</th>
          <th class="text-end">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="13" class="text-muted p-3">No receipts found.</td></tr>
        <?php else: foreach ($rows as $r): ?>
          <tr>
            <td class="text-muted small"><?php echo h($r['created_at']); ?></td>
            <td><?php echo h($r['receipt_no']); ?></td>
            <td>
              <div class="fw-semibold"><?php echo h($r['customer_name'] ?: '-'); ?></div>
              <div class="text-muted small"><?php echo h($r['customer_phone'] ?: ''); ?></div>
            </td>
            <td><?php echo h($r['service_name'] ?: '-'); ?></td>
            <td><?php echo h($r['payment_method'] ?: '-'); ?></td>
            <td class="text-end"><?php echo nf($r['amount_paid']); ?></td>
            <td class="text-muted small"><?php echo h($r['valuables_note'] ?: '-'); ?></td>
            <td class="text-muted small"><?php echo h($r['barcode_value'] ?: '-'); ?></td>
            <td>
              <?php $st = (string)$r['approval_status']; ?>
              <span class="badge bg-<?php echo h(badge_class($st)); ?>"><?php echo h($st); ?></span>
            </td>
            <td class="text-muted small"><?php echo h($r['created_by_name'] ?: '-'); ?></td>
            <td class="text-muted small"><?php echo h($r['approved_by_name'] ?: '-'); ?></td>
            <td class="text-end">
              <a class="btn btn-sm btn-outline-secondary"
                 href="<?php echo $base; ?>/reception/receipt_view.php?id=<?php echo (int)$r['id']; ?>">
                 Open
              </a>
            </td>
            <td class="text-end">
              <?php if (strtolower((string)$r['approval_status']) === 'pending'): ?>
                <div class="d-flex justify-content-end gap-1">
                  <form method="post" class="m-0">
                    <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="receipt_id" value="<?php echo (int)$r['id']; ?>">
                    <input type="hidden" name="action" value="approve">
                    <button class="btn btn-sm btn-success">Approve</button>
                  </form>
                  <form method="post" class="m-0">
                    <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="receipt_id" value="<?php echo (int)$r['id']; ?>">
                    <input type="hidden" name="action" value="reject">
                    <button class="btn btn-sm btn-outline-danger">Reject</button>
                  </form>
                </div>
              <?php else: ?>
                <span class="text-muted small">-</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>

  <?php if ($total_pages > 1): ?>
    <div class="card-body">
      <nav>
        <ul class="pagination mb-0">
          <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
            <a class="page-link" href="<?php echo build_url(['page' => max(1, $page - 1)]); ?>">Prev</a>
          </li>

          <?php
            $start = max(1, $page - 2);
            $end   = min($total_pages, $page + 2);
            for ($p = $start; $p <= $end; $p++):
          ?>
            <li class="page-item <?php echo $p === $page ? 'active' : ''; ?>">
              <a class="page-link" href="<?php echo build_url(['page' => $p]); ?>"><?php echo $p; ?></a>
            </li>
          <?php endfor; ?>

          <li class="page-item <?php echo $page >= $total_pages ? 'disabled' : ''; ?>">
            <a class="page-link" href="<?php echo build_url(['page' => min($total_pages, $page + 1)]); ?>">Next</a>
          </li>
        </ul>
      </nav>
    </div>
  <?php endif; ?>

</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
