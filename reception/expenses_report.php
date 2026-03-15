<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

require_login();
if (!in_array($_SESSION['role'] ?? '', ['receptionist', 'admin'], true)) {
    header('Location: ' . rtrim($APP['base_url'] ?? '', '/') . '/index.php');
    exit;
}

date_default_timezone_set($APP['timezone'] ?? 'Africa/Kampala');

$base = rtrim($APP['base_url'] ?? '', '/');
$currency = $APP['currency'] ?? 'UGX';
$uid = (int)($_SESSION['user_id'] ?? 0);
$isAdmin = (($_SESSION['role'] ?? '') === 'admin');

function h($s): string { return htmlspecialchars((string)$s); }
function nf($n): string { return number_format((float)$n, 0); }

$from = $_GET['from'] ?? date('Y-m-01');
$to = $_GET['to'] ?? date('Y-m-d');
$fromDT = $from . ' 00:00:00';
$toDT = $to . ' 23:59:59';

$where = "WHERE e.expense_date BETWEEN ? AND ?";
$types = 'ss';
$params = [$fromDT, $toDT];
if (!$isAdmin) {
    $where .= " AND e.recorded_by=?";
    $types .= 'i';
    $params[] = $uid;
}

$totals = ['total' => 0, 'cash' => 0, 'momo' => 0, 'bank' => 0, 'card' => 0];
$st = $mysqli->prepare("SELECT
    COALESCE(SUM(e.amount),0) AS total,
    COALESCE(SUM(CASE WHEN e.payment_method='Cash' THEN e.amount ELSE 0 END),0) AS cash,
    COALESCE(SUM(CASE WHEN e.payment_method='Mobile Money' THEN e.amount ELSE 0 END),0) AS momo,
    COALESCE(SUM(CASE WHEN e.payment_method='Bank' THEN e.amount ELSE 0 END),0) AS bank,
    COALESCE(SUM(CASE WHEN e.payment_method='Card' THEN e.amount ELSE 0 END),0) AS card
  FROM expenses e {$where}");
if ($st) {
    $st->bind_param($types, ...$params);
    $st->execute();
    $rs = $st->get_result();
    $totals = $rs ? ($rs->fetch_assoc() ?: $totals) : $totals;
    $st->close();
}

$daily = [];
$st2 = $mysqli->prepare("SELECT DATE(e.expense_date) AS d,
    COALESCE(SUM(e.amount),0) AS total
  FROM expenses e
  {$where}
  GROUP BY DATE(e.expense_date)
  ORDER BY d DESC");
if ($st2) {
    $st2->bind_param($types, ...$params);
    $st2->execute();
    $rs2 = $st2->get_result();
    if ($rs2) while ($r = $rs2->fetch_assoc()) $daily[] = $r;
    $st2->close();
}

$recent = [];
$st3 = $mysqli->prepare("SELECT e.expense_date, c.name AS category_name, e.description, e.payment_method, e.amount
  FROM expenses e
  JOIN expense_categories c ON c.id = e.category_id
  {$where}
  ORDER BY e.expense_date DESC
  LIMIT 200");
if ($st3) {
    $st3->bind_param($types, ...$params);
    $st3->execute();
    $rs3 = $st3->get_result();
    if ($rs3) while ($r = $rs3->fetch_assoc()) $recent[] = $r;
    $st3->close();
}

$page_title = 'Expense Report';
require_once __DIR__ . '/../includes/header.php';
if ($isAdmin) require_once __DIR__ . '/../includes/sidebar_admin.php'; else require_once __DIR__ . '/../includes/sidebar_reception.php';
?>

<div class="d-flex align-items-center justify-content-between mb-3">
  <div>
    <h4 class="mb-0">Expense Report</h4>
    <small class="text-muted">Track your expense outflow by date range.</small>
  </div>
</div>

<div class="card shadow-sm mb-3">
  <div class="card-body">
    <form method="get" class="row g-2 align-items-end">
      <div class="col-12 col-md-5">
        <label class="form-label">From</label>
        <input type="date" name="from" value="<?php echo h($from); ?>" class="form-control">
      </div>
      <div class="col-12 col-md-5">
        <label class="form-label">To</label>
        <input type="date" name="to" value="<?php echo h($to); ?>" class="form-control">
      </div>
      <div class="col-12 col-md-2 d-grid">
        <button class="btn btn-primary">Generate</button>
      </div>
    </form>
  </div>
</div>

<div class="row g-3">
  <div class="col-12 col-md-4"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Total Expenses</div><div class="fs-5 fw-bold"><?php echo nf($totals['total']); ?> <?php echo h($currency); ?></div></div></div></div>
  <div class="col-12 col-md-4"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Cash</div><div class="fs-5 fw-bold"><?php echo nf($totals['cash']); ?> <?php echo h($currency); ?></div></div></div></div>
  <div class="col-12 col-md-4"><div class="card shadow-sm"><div class="card-body"><div class="text-muted small">Mobile Money</div><div class="fs-5 fw-bold"><?php echo nf($totals['momo']); ?> <?php echo h($currency); ?></div></div></div></div>
</div>

<div class="row g-3 mt-1">
  <div class="col-12 col-lg-4">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Daily Totals</div>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <thead><tr><th>Date</th><th class="text-end">Total</th></tr></thead>
          <tbody>
            <?php if (!$daily): ?>
              <tr><td colspan="2" class="text-muted p-3">No data in selected range.</td></tr>
            <?php else: foreach ($daily as $d): ?>
              <tr><td><?php echo h($d['d']); ?></td><td class="text-end"><?php echo nf($d['total']); ?></td></tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
  <div class="col-12 col-lg-8">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Expense Entries</div>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <thead>
            <tr>
              <th>Date</th><th>Category</th><th>Description</th><th>Method</th><th class="text-end">Amount</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$recent): ?>
              <tr><td colspan="5" class="text-muted p-3">No expenses in range.</td></tr>
            <?php else: foreach ($recent as $e): ?>
              <tr>
                <td class="text-muted small"><?php echo h($e['expense_date']); ?></td>
                <td><?php echo h($e['category_name']); ?></td>
                <td><?php echo h($e['description'] ?: '-'); ?></td>
                <td><?php echo h($e['payment_method']); ?></td>
                <td class="text-end"><?php echo nf($e['amount']); ?></td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
