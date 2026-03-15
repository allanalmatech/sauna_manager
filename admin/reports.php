<?php
// admin/reports.php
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

// -------------------- Filters --------------------
$from = $_GET['from'] ?? date('Y-m-01');
$to   = $_GET['to'] ?? date('Y-m-d');

$fromDT = $from . ' 00:00:00';
$toDT   = $to   . ' 23:59:59';

// -------------------- Helpers --------------------
function row(mysqli $db, string $sql, string $types = '', array $params = []): array {
    $st = $db->prepare($sql);
    if ($types !== '') $st->bind_param($types, ...$params);
    $st->execute();
    $r = $st->get_result();
    $d = $r ? $r->fetch_assoc() : [];
    $st->close();
    return $d ?: [];
}

function nf($n): string {
    return number_format((float)$n, 0);
}

// -------------------- Data --------------------

// Sauna receipts
$receipts = row($mysqli, "
    SELECT
      COUNT(*) AS cnt,
      COALESCE(SUM(amount_paid),0) AS total
    FROM receipts
    WHERE COALESCE(approval_status,'Approved')='Approved'
      AND created_at BETWEEN ? AND ?
", "ss", [$fromDT, $toDT]);

// POS sales
$sales = row($mysqli, "
    SELECT
      COUNT(*) AS cnt,
      COALESCE(SUM(total_amount),0) AS total
    FROM sales
    WHERE created_at BETWEEN ? AND ?
", "ss", [$fromDT, $toDT]);

// Expenses
$expenses = row($mysqli, "
    SELECT
      COUNT(*) AS cnt,
      COALESCE(SUM(amount),0) AS total
    FROM expenses
    WHERE expense_date BETWEEN ? AND ?
", "ss", [$fromDT, $toDT]);

$gross_income = (float)$receipts['total'] + (float)$sales['total'];
$net_income   = $gross_income - (float)$expenses['total'];

// -------------------- Page --------------------
$page_title = 'Reports';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_admin.php';
?>

<div class="d-flex align-items-center justify-content-between mb-3">
  <div>
    <h4 class="mb-0">Reports</h4>
    <small class="text-muted">High-level financial overview</small>
  </div>
</div>

<div class="card shadow-sm mb-3">
  <div class="card-body">
    <form class="row g-2 align-items-end" method="get">
      <div class="col-12 col-md-4">
        <label class="form-label">From</label>
        <input type="date" name="from" value="<?php echo htmlspecialchars($from); ?>" class="form-control">
      </div>
      <div class="col-12 col-md-4">
        <label class="form-label">To</label>
        <input type="date" name="to" value="<?php echo htmlspecialchars($to); ?>" class="form-control">
      </div>
      <div class="col-12 col-md-4 d-grid">
        <button class="btn btn-primary">Generate</button>
      </div>
    </form>
  </div>
</div>

<div class="row g-3">

  <div class="col-12 col-md-3">
    <div class="card shadow-sm">
      <div class="card-body">
        <div class="text-muted small">Sauna Receipts</div>
        <div class="fs-5 fw-bold"><?php echo nf($receipts['total']); ?> <?php echo $currency; ?></div>
        <div class="small text-muted"><?php echo (int)$receipts['cnt']; ?> receipts</div>
      </div>
    </div>
  </div>

  <div class="col-12 col-md-3">
    <div class="card shadow-sm">
      <div class="card-body">
        <div class="text-muted small">POS Sales</div>
        <div class="fs-5 fw-bold"><?php echo nf($sales['total']); ?> <?php echo $currency; ?></div>
        <div class="small text-muted"><?php echo (int)$sales['cnt']; ?> sales</div>
      </div>
    </div>
  </div>

  <div class="col-12 col-md-3">
    <div class="card shadow-sm">
      <div class="card-body">
        <div class="text-muted small">Expenses</div>
        <div class="fs-5 fw-bold text-danger">-<?php echo nf($expenses['total']); ?> <?php echo $currency; ?></div>
        <div class="small text-muted"><?php echo (int)$expenses['cnt']; ?> entries</div>
      </div>
    </div>
  </div>

  <div class="col-12 col-md-3">
    <div class="card shadow-sm">
      <div class="card-body">
        <div class="text-muted small">Net Income</div>
        <div class="fs-4 fw-bold <?php echo $net_income >= 0 ? 'text-success' : 'text-danger'; ?>">
          <?php echo nf($net_income); ?> <?php echo $currency; ?>
        </div>
      </div>
    </div>
  </div>

</div>

<div class="card shadow-sm mt-4">
  <div class="card-header fw-semibold">Quick Navigation</div>
  <div class="card-body d-flex flex-wrap gap-2">
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/admin/finance_report.php">Finance Report</a>
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/admin/expenses.php">Expenses</a>
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/admin/banking.php">Banking</a>
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/admin/receipts.php">Receipts</a>
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
