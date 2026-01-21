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

// -------------------- Filters --------------------
$q    = trim($_GET['q'] ?? '');
$from = $_GET['from'] ?? date('Y-m-01');
$to   = $_GET['to'] ?? date('Y-m-d');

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
  r.created_at,
  u.full_name AS created_by_name
FROM receipts r
LEFT JOIN services s ON s.id = r.service_id
LEFT JOIN users u ON u.id = r.created_by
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
    <small class="text-muted">Search receipts and open details by barcode/receipt no.</small>
  </div>
</div>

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
      <div class="col-12 col-md-2 d-grid">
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
          <th>Created By</th>
          <th class="text-end">View</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="10" class="text-muted p-3">No receipts found.</td></tr>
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
            <td class="text-muted small"><?php echo h($r['created_by_name'] ?: '-'); ?></td>
            <td class="text-end">
              <a class="btn btn-sm btn-outline-secondary"
                 href="<?php echo $base; ?>/reception/receipt_view.php?id=<?php echo (int)$r['id']; ?>">
                 Open
              </a>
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
