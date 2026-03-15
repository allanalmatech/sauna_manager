<?php
// admin/dashboard.php
declare(strict_types=1);



require_once __DIR__ . '/../config/db.php';       // expects $mysqli (mysqli)
require_once __DIR__ . '/../config/app.php';      // expects $APP array (optional)
require_once __DIR__ . '/../includes/auth.php';   // requires login + role checks
require_once __DIR__ . '/../includes/functions.php';


require_login();
require_role('admin');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function dash_flash_set(string $type, string $msg): void {
    $_SESSION['dash_flash'] = ['type' => $type, 'msg' => $msg];
}

function dash_flash_get(): ?array {
    if (empty($_SESSION['dash_flash'])) return null;
    $f = $_SESSION['dash_flash'];
    unset($_SESSION['dash_flash']);
    return $f;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        dash_flash_set('danger', 'Invalid session token. Refresh and try again.');
        header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'dashboard.php'));
        exit;
    }

    $action = (string)($_POST['action'] ?? '');
    if ($action === 'set_product_approval_pin') {
        $pin = trim((string)($_POST['product_approval_pin'] ?? ''));
        if (!preg_match('/^\d{4,8}$/', $pin)) {
            dash_flash_set('warning', 'PIN must be 4 to 8 digits.');
        } else {
            $hash = password_hash($pin, PASSWORD_DEFAULT);
            $uid = (int)($_SESSION['user_id'] ?? 0);
            $st = $mysqli->prepare("INSERT INTO app_settings (setting_key, setting_value, updated_by)
                VALUES ('product_approval_pin_hash', ?, ?)
                ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by=VALUES(updated_by), updated_at=CURRENT_TIMESTAMP");
            if ($st) {
                $st->bind_param('si', $hash, $uid);
                $st->execute();
                $st->close();
                dash_flash_set('success', 'Product approval PIN updated.');
            } else {
                dash_flash_set('danger', 'Failed to save PIN.');
            }
        }

        header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'dashboard.php'));
        exit;
    }
}

date_default_timezone_set($APP['timezone'] ?? 'Africa/Kampala');

$today = date('Y-m-d');
$start = $today . ' 00:00:00';
$end   = $today . ' 23:59:59';

// ---------- Helpers (safe totals) ----------
function get_sum(mysqli $mysqli, string $sql, string $types = '', array $params = []): float {
    $stmt = $mysqli->prepare($sql);
    if (!$stmt) return 0.0;

    if ($types !== '' && !empty($params)) {
        $stmt->bind_param($types, ...$params);
    }

    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    return isset($row['total']) ? (float)$row['total'] : 0.0;
}

function get_count(mysqli $mysqli, string $sql, string $types = '', array $params = []): int {
    $stmt = $mysqli->prepare($sql);
    if (!$stmt) return 0;

    if ($types !== '' && !empty($params)) {
        $stmt->bind_param($types, ...$params);
    }

    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    return isset($row['cnt']) ? (int)$row['cnt'] : 0;
}


function get_rows(mysqli $mysqli, string $sql, string $types, array $params): array {
    $stmt = $mysqli->prepare($sql);
    if (!$stmt) return [];
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) $rows[] = $r;
    }
    $stmt->close();
    return $rows;
}

// ---------- Dashboard KPIs (Today) ----------
// Sauna fees (receipts)
$today_sauna_total = get_sum(
    $mysqli,
    "SELECT COALESCE(SUM(amount_paid),0) AS total
     FROM receipts
     WHERE COALESCE(approval_status,'Approved') <> 'Rejected'
       AND created_at BETWEEN ? AND ?",
    "ss",
    [$start, $end]
);

$today_sauna_count = get_count(
    $mysqli,
    "SELECT COUNT(*) AS cnt
     FROM receipts
     WHERE COALESCE(approval_status,'Approved') <> 'Rejected'
       AND created_at BETWEEN ? AND ?",
    "ss",
    [$start, $end]
);

// POS sales (total_amount in sales)
$today_pos_total = get_sum(
    $mysqli,
    "SELECT COALESCE(SUM(total_amount),0) AS total
     FROM sales
     WHERE created_at BETWEEN ? AND ?",
    "ss",
    [$start, $end]
);

$today_pos_count = get_count(
    $mysqli,
    "SELECT COUNT(*) AS cnt
     FROM sales
     WHERE created_at BETWEEN ? AND ?",
    "ss",
    [$start, $end]
);

// Expenses (amount)
$today_expenses_total = get_sum(
    $mysqli,
    "SELECT COALESCE(SUM(amount),0) AS total
     FROM expenses
     WHERE expense_date BETWEEN ? AND ?",
    "ss",
    [$start, $end]
);

// Cash banked today (sum amount_banked)
$today_banked_total = get_sum(
    $mysqli,
    "SELECT COALESCE(SUM(amount_banked),0) AS total
     FROM banking_declarations
     WHERE declaration_date = ? AND status IN ('Approved','Locked')",
    "s",
    [$today]
);

$pending_declarations = get_count(
    $mysqli,
    "SELECT COUNT(*) AS cnt
     FROM banking_declarations
     WHERE status = 'Pending'",
    "",
    []
);
// ---------------- Edit Requests (Pending) ----------------
// table name: banking_declaration_edit_requests
$pending_edit_requests = get_count(
    $mysqli,
    "SELECT COUNT(*) AS cnt
     FROM banking_declaration_edit_requests
     WHERE LOWER(status) = 'pending'",
    "",
    []
);


// Cash methods breakdown (today)
$today_sauna_cash = get_sum(
    $mysqli,
    "SELECT COALESCE(SUM(amount_paid),0) AS total
     FROM receipts
     WHERE COALESCE(approval_status,'Approved') <> 'Rejected'
       AND LOWER(TRIM(payment_method)) = 'cash' AND created_at BETWEEN ? AND ?",
    "ss",
    [$start, $end]
);

$today_pos_cash = get_sum(
    $mysqli,
    "SELECT COALESCE(SUM(total_amount),0) AS total
     FROM sales
     WHERE LOWER(TRIM(payment_method)) = 'cash' AND created_at BETWEEN ? AND ?",
    "ss",
    [$start, $end]
);

$today_exp_cash = get_sum(
    $mysqli,
    "SELECT COALESCE(SUM(amount),0) AS total
     FROM expenses
     WHERE LOWER(TRIM(payment_method)) = 'cash' AND expense_date BETWEEN ? AND ?",
    "ss",
    [$start, $end]
);

$expected_cash_today = (($today_sauna_cash + $today_pos_cash) - $today_exp_cash) - $today_banked_total;

// Latest cash-at-hand snapshot (latest approved/locked declaration)
$latest_declaration = get_rows(
    $mysqli,
    "SELECT declaration_no, declaration_date, cash_at_hand_after, amount_banked, variance, status
     FROM banking_declarations
     WHERE status IN ('Approved','Locked')
     ORDER BY declaration_date DESC, id DESC
     LIMIT 1",
    "",
    []
);
$latest_declaration = $latest_declaration[0] ?? null;

// Profit-ish today (gross - expenses) (simple)
$today_gross = $today_sauna_total + $today_pos_total;
$today_net   = $today_gross - $today_expenses_total;

$latest_variance = (float)($latest_declaration['variance'] ?? 0);
$computed_cash_at_hand = ($today_gross - $today_expenses_total - $today_banked_total) + $latest_variance;

// Revenue vs Expense Trend (weekly/monthly/yearly)
$trend = strtolower(trim((string)($_GET['trend'] ?? 'weekly')));
$allowed_trend = ['weekly', 'monthly', 'yearly'];
if (!in_array($trend, $allowed_trend, true)) $trend = 'weekly';

$trend_labels = [];
$sauna_series = [];
$sales_series = [];
$expense_series = [];

$line_a = strtolower(trim((string)($_GET['line_a'] ?? 'sauna')));
$line_b = strtolower(trim((string)($_GET['line_b'] ?? 'expenses')));
$allowed_lines = ['sauna', 'sales', 'expenses'];
if (!in_array($line_a, $allowed_lines, true)) $line_a = 'sauna';
if (!in_array($line_b, $allowed_lines, true)) $line_b = 'expenses';
if ($line_a === $line_b) $line_b = ($line_a === 'expenses') ? 'sales' : 'expenses';

if ($trend === 'weekly') {
    $startDate = date('Y-m-d', strtotime('-6 days'));
    for ($i = 0; $i < 7; $i++) {
        $d = date('Y-m-d', strtotime($startDate . " +{$i} days"));
        $trend_labels[] = date('d M', strtotime($d));
        $sauna_series[$d] = 0.0;
        $sales_series[$d] = 0.0;
        $expense_series[$d] = 0.0;
    }

    $saunaRows = get_rows(
        $mysqli,
        "SELECT DATE(created_at) AS d, COALESCE(SUM(amount_paid),0) AS total
         FROM receipts
         WHERE COALESCE(approval_status,'Approved') <> 'Rejected'
           AND DATE(created_at) BETWEEN ? AND ?
         GROUP BY DATE(created_at)",
        "ss",
        [$startDate, date('Y-m-d')]
    );

    $expRows = get_rows(
        $mysqli,
        "SELECT DATE(expense_date) AS d, COALESCE(SUM(amount),0) AS total
         FROM expenses
         WHERE DATE(expense_date) BETWEEN ? AND ?
         GROUP BY DATE(expense_date)",
        "ss",
        [$startDate, date('Y-m-d')]
    );

    $salesRows = get_rows(
        $mysqli,
        "SELECT DATE(created_at) AS d, COALESCE(SUM(total_amount),0) AS total
         FROM sales
         WHERE DATE(created_at) BETWEEN ? AND ?
         GROUP BY DATE(created_at)",
        "ss",
        [$startDate, date('Y-m-d')]
    );

    foreach ($saunaRows as $r) {
        $k = (string)($r['d'] ?? '');
        if (isset($sauna_series[$k])) $sauna_series[$k] = (float)$r['total'];
    }
    foreach ($expRows as $r) {
        $k = (string)($r['d'] ?? '');
        if (isset($expense_series[$k])) $expense_series[$k] = (float)$r['total'];
    }
    foreach ($salesRows as $r) {
        $k = (string)($r['d'] ?? '');
        if (isset($sales_series[$k])) $sales_series[$k] = (float)$r['total'];
    }
} elseif ($trend === 'monthly') {
    $monthStart = date('Y-m-01');
    $daysInMonth = (int)date('t');
    for ($i = 1; $i <= $daysInMonth; $i++) {
        $d = date('Y-m-', strtotime($monthStart)) . str_pad((string)$i, 2, '0', STR_PAD_LEFT);
        $trend_labels[] = (string)$i;
        $sauna_series[$d] = 0.0;
        $sales_series[$d] = 0.0;
        $expense_series[$d] = 0.0;
    }

    $saunaRows = get_rows(
        $mysqli,
        "SELECT DATE(created_at) AS d, COALESCE(SUM(amount_paid),0) AS total
         FROM receipts
         WHERE COALESCE(approval_status,'Approved') <> 'Rejected'
           AND DATE(created_at) BETWEEN ? AND ?
         GROUP BY DATE(created_at)",
        "ss",
        [$monthStart, date('Y-m-d')]
    );

    $expRows = get_rows(
        $mysqli,
        "SELECT DATE(expense_date) AS d, COALESCE(SUM(amount),0) AS total
         FROM expenses
         WHERE DATE(expense_date) BETWEEN ? AND ?
         GROUP BY DATE(expense_date)",
        "ss",
        [$monthStart, date('Y-m-d')]
    );

    $salesRows = get_rows(
        $mysqli,
        "SELECT DATE(created_at) AS d, COALESCE(SUM(total_amount),0) AS total
         FROM sales
         WHERE DATE(created_at) BETWEEN ? AND ?
         GROUP BY DATE(created_at)",
        "ss",
        [$monthStart, date('Y-m-d')]
    );

    foreach ($saunaRows as $r) {
        $k = (string)($r['d'] ?? '');
        if (isset($sauna_series[$k])) $sauna_series[$k] = (float)$r['total'];
    }
    foreach ($expRows as $r) {
        $k = (string)($r['d'] ?? '');
        if (isset($expense_series[$k])) $expense_series[$k] = (float)$r['total'];
    }
    foreach ($salesRows as $r) {
        $k = (string)($r['d'] ?? '');
        if (isset($sales_series[$k])) $sales_series[$k] = (float)$r['total'];
    }
} else { // yearly
    $year = date('Y');
    for ($m = 1; $m <= 12; $m++) {
        $k = $year . '-' . str_pad((string)$m, 2, '0', STR_PAD_LEFT);
        $trend_labels[] = date('M', strtotime($k . '-01'));
        $sauna_series[$k] = 0.0;
        $sales_series[$k] = 0.0;
        $expense_series[$k] = 0.0;
    }

    $saunaRows = get_rows(
        $mysqli,
        "SELECT DATE_FORMAT(created_at, '%Y-%m') AS d, COALESCE(SUM(amount_paid),0) AS total
         FROM receipts
         WHERE COALESCE(approval_status,'Approved') <> 'Rejected'
           AND YEAR(created_at)=?
         GROUP BY DATE_FORMAT(created_at, '%Y-%m')",
        "s",
        [$year]
    );

    $expRows = get_rows(
        $mysqli,
        "SELECT DATE_FORMAT(expense_date, '%Y-%m') AS d, COALESCE(SUM(amount),0) AS total
         FROM expenses
         WHERE YEAR(expense_date)=?
         GROUP BY DATE_FORMAT(expense_date, '%Y-%m')",
        "s",
        [$year]
    );

    $salesRows = get_rows(
        $mysqli,
        "SELECT DATE_FORMAT(created_at, '%Y-%m') AS d, COALESCE(SUM(total_amount),0) AS total
         FROM sales
         WHERE YEAR(created_at)=?
         GROUP BY DATE_FORMAT(created_at, '%Y-%m')",
        "s",
        [$year]
    );

    foreach ($saunaRows as $r) {
        $k = (string)($r['d'] ?? '');
        if (isset($sauna_series[$k])) $sauna_series[$k] = (float)$r['total'];
    }
    foreach ($expRows as $r) {
        $k = (string)($r['d'] ?? '');
        if (isset($expense_series[$k])) $expense_series[$k] = (float)$r['total'];
    }
    foreach ($salesRows as $r) {
        $k = (string)($r['d'] ?? '');
        if (isset($sales_series[$k])) $sales_series[$k] = (float)$r['total'];
    }
}

$line_map = [
    'sauna' => ['label' => 'Sauna Revenue', 'color' => '#1565c0', 'values' => array_values($sauna_series)],
    'sales' => ['label' => 'Product Sales', 'color' => '#2e7d32', 'values' => array_values($sales_series)],
    'expenses' => ['label' => 'Expenses', 'color' => '#d32f2f', 'values' => array_values($expense_series)],
];

$line_a_cfg = $line_map[$line_a];
$line_b_cfg = $line_map[$line_b];
$x_axis_label = ($trend === 'yearly') ? 'Months' : 'Days';

// Recent receipts and sales
$recent_receipts = get_rows(
    $mysqli,
    "SELECT r.id, r.receipt_no, r.customer_name, r.customer_phone, r.amount_paid, r.payment_method, r.created_at,
            u.full_name AS receptionist_name
     FROM receipts r
     LEFT JOIN users u ON u.id = r.created_by
     ORDER BY r.id DESC
     LIMIT 8",
    "",
    []
);

$recent_sales = get_rows(
    $mysqli,
    "SELECT s.id, s.sale_no, s.total_amount, s.payment_method, s.created_at,
            u.full_name AS cashier_name
     FROM sales s
     LEFT JOIN users u ON u.id = s.created_by
     ORDER BY s.id DESC
     LIMIT 8",
    "",
    []
);

// System settings
$currency = $APP['currency'] ?? 'UGX';
$sauna_name = $APP['sauna_name'] ?? 'Sauna System';
$pinSet = false;
$stPin = $mysqli->prepare("SELECT setting_value FROM app_settings WHERE setting_key='product_approval_pin_hash' LIMIT 1");
if ($stPin) {
    $stPin->execute();
    $rsPin = $stPin->get_result();
    $rowPin = $rsPin ? $rsPin->fetch_assoc() : null;
    $pinSet = !empty($rowPin['setting_value']);
    $stPin->close();
}
$dashFlash = dash_flash_get();

// ---------- Page ----------
$page_title = "Admin Dashboard";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_admin.php';
?>

<style>
  .adm-shell {
    background:
      radial-gradient(950px 420px at -6% -12%, rgba(13, 71, 161, .12), transparent 58%),
      radial-gradient(900px 380px at 108% 112%, rgba(46, 125, 50, .11), transparent 58%);
    padding: 10px;
    border-radius: 18px;
  }
  .adm-shell .card {
    border: 1px solid rgba(18, 46, 73, .09);
    border-radius: 14px;
    overflow: hidden;
  }
  .adm-shell .card-header {
    background: linear-gradient(180deg, #fbfdff 0%, #f3f8ff 100%);
    border-bottom: 1px solid rgba(18, 46, 73, .08);
  }
  .adm-shell h4 {
    font-family: "Palatino Linotype", "Book Antiqua", serif;
    letter-spacing: .01em;
  }
  #trendChart {
    display: block;
    width: 100%;
  }
</style>

<main class="container-fluid py-3">
  <div class="adm-shell">
  <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
      <h4 class="mb-0"><?php echo htmlspecialchars($sauna_name); ?> — Admin Dashboard</h4>
      <small class="text-muted">Today: <?php echo htmlspecialchars($today); ?> (Timezone: <?php echo htmlspecialchars(date_default_timezone_get()); ?>)</small>
    </div>
    <div class="d-flex gap-2">
      <?php
    // Customize button text/style if you want
    $drawer_btn_text  = '💵 Open Cash Drawer';
    $drawer_btn_class = 'btn btn-warning';
    require __DIR__ . '/../includes/cash_drawer_widget.php';
  ?>
      <a class="btn btn-primary" href="reports.php">Reports</a>
      <a class="btn btn-outline-primary" href="banking.php">
  Banking
  <?php if ($pending_declarations > 0): ?>
    <span class="badge bg-danger"><?php echo (int)$pending_declarations; ?></span>
  <?php endif; ?>

  <?php if ($pending_edit_requests > 0): ?>
    <span class="badge bg-info text-dark"><?php echo (int)$pending_edit_requests; ?></span>
  <?php endif; ?>
</a>

      <a class="btn btn-outline-secondary" href="expenses.php">Expenses</a>
      <a class="btn btn-outline-secondary" href="products.php">Products</a>
    </div>
  </div>

  <?php if ($dashFlash): ?>
    <div class="alert alert-<?php echo htmlspecialchars((string)$dashFlash['type']); ?>">
      <?php echo htmlspecialchars((string)$dashFlash['msg']); ?>
    </div>
  <?php endif; ?>

  <?php if ($pending_declarations > 0): ?>
    <div class="alert alert-warning">
      <strong>Pending Banking Declarations:</strong> <?php echo (int)$pending_declarations; ?> awaiting approval.
      <a class="alert-link" href="banking.php">Review now</a>.
    </div>
  <?php endif; ?>

  <div class="card shadow-sm mb-3">
    <div class="card-body">
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
        <div>
          <div class="fw-semibold">Reception Approval PIN</div>
          <small class="text-muted">Receptionists must enter this PIN when submitting product entries/stock changes.</small>
        </div>
        <span class="badge bg-<?php echo $pinSet ? 'success' : 'secondary'; ?>"><?php echo $pinSet ? 'PIN Set' : 'Not Set'; ?></span>
      </div>
      <form method="post" class="row g-2 align-items-end">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
        <input type="hidden" name="action" value="set_product_approval_pin">
        <div class="col-12 col-md-4">
          <label class="form-label">Set / Change PIN (4-8 digits)</label>
          <input type="password" name="product_approval_pin" class="form-control" inputmode="numeric" pattern="\d{4,8}" required>
        </div>
        <div class="col-12 col-md-2 d-grid">
          <button class="btn btn-primary">Save PIN</button>
        </div>
      </form>
    </div>
  </div>

  <div class="row g-3">
    <div class="col-12 col-md-6 col-xl-3">
      <div class="card shadow-sm">
        <div class="card-body">
          <div class="text-muted small">Sauna Fees (Today)</div>
          <div class="fs-4 fw-bold"><?php echo number_format($today_sauna_total, 0); ?> <?php echo htmlspecialchars($currency); ?></div>
          <div class="text-muted small"><?php echo (int)$today_sauna_count; ?> receipts</div>
        </div>
      </div>
    </div>

    <div class="col-12 col-md-6 col-xl-3">
      <div class="card shadow-sm">
        <div class="card-body">
          <div class="text-muted small">POS Sales (Today)</div>
          <div class="fs-4 fw-bold"><?php echo number_format($today_pos_total, 0); ?> <?php echo htmlspecialchars($currency); ?></div>
          <div class="text-muted small"><?php echo (int)$today_pos_count; ?> sales</div>
        </div>
      </div>
    </div>

    <div class="col-12 col-md-6 col-xl-3">
      <div class="card shadow-sm">
        <div class="card-body">
          <div class="text-muted small">Expenses (Today)</div>
          <div class="fs-4 fw-bold"><?php echo number_format($today_expenses_total, 0); ?> <?php echo htmlspecialchars($currency); ?></div>
          <div class="text-muted small">Cash exp: <?php echo number_format($today_exp_cash, 0); ?> <?php echo htmlspecialchars($currency); ?></div>
        </div>
      </div>
    </div>

    <div class="col-12 col-md-6 col-xl-3">
      <div class="card shadow-sm">
        <div class="card-body">
          <div class="text-muted small">Net (Today)</div>
          <div class="fs-4 fw-bold"><?php echo number_format($today_net, 0); ?> <?php echo htmlspecialchars($currency); ?></div>
          <div class="text-muted small">Gross: <?php echo number_format($today_gross, 0); ?> <?php echo htmlspecialchars($currency); ?></div>
        </div>
      </div>
    </div>
  </div>

  <div class="row g-3 mt-1">
    <div class="col-12">
      <div class="card shadow-sm">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
          <span class="fw-semibold">Trend Comparison</span>
          <form method="get" class="d-flex align-items-center gap-2">
            <label class="small text-muted">Range</label>
            <select name="trend" class="form-select form-select-sm" onchange="this.form.submit()">
              <option value="weekly" <?php echo $trend === 'weekly' ? 'selected' : ''; ?>>Weekly</option>
              <option value="monthly" <?php echo $trend === 'monthly' ? 'selected' : ''; ?>>Monthly</option>
              <option value="yearly" <?php echo $trend === 'yearly' ? 'selected' : ''; ?>>Yearly</option>
            </select>

            <label class="small text-muted">Line A</label>
            <select name="line_a" class="form-select form-select-sm" onchange="this.form.submit()">
              <option value="sauna" <?php echo $line_a === 'sauna' ? 'selected' : ''; ?>>Sauna Revenue</option>
              <option value="sales" <?php echo $line_a === 'sales' ? 'selected' : ''; ?>>Product Sales</option>
              <option value="expenses" <?php echo $line_a === 'expenses' ? 'selected' : ''; ?>>Expenses</option>
            </select>

            <label class="small text-muted">Line B</label>
            <select name="line_b" class="form-select form-select-sm" onchange="this.form.submit()">
              <option value="sauna" <?php echo $line_b === 'sauna' ? 'selected' : ''; ?>>Sauna Revenue</option>
              <option value="sales" <?php echo $line_b === 'sales' ? 'selected' : ''; ?>>Product Sales</option>
              <option value="expenses" <?php echo $line_b === 'expenses' ? 'selected' : ''; ?>>Expenses</option>
            </select>
          </form>
        </div>
        <div class="card-body p-0">
          <canvas id="trendChart" height="220"></canvas>
          <div class="small text-muted px-3 pb-3 pt-2">X-axis: <?php echo htmlspecialchars($x_axis_label); ?>, Y-axis: Money (Shs). Compare any two lines dynamically.</div>
        </div>
      </div>
    </div>

    <div class="col-12 col-xl-6">
      <div class="card shadow-sm">
        <div class="card-header d-flex align-items-center justify-content-between">
          <span class="fw-semibold">Cash Transparency (Today)</span>
          <a class="btn btn-sm btn-outline-primary" href="finance_report.php">Finance Report</a>
        </div>
        <div class="card-body">
          <div class="row g-2">
            <div class="col-12 col-md-4">
              <div class="border rounded p-2">
                <div class="text-muted small">Cash In (Today)</div>
                <div class="fw-bold">
                  <?php echo number_format($today_sauna_cash + $today_pos_cash, 0); ?> <?php echo htmlspecialchars($currency); ?>
                </div>
                <div class="text-muted small">Fees cash: <?php echo number_format($today_sauna_cash, 0); ?> • POS cash: <?php echo number_format($today_pos_cash, 0); ?></div>
              </div>
            </div>
            <div class="col-12 col-md-4">
              <div class="border rounded p-2">
                <div class="text-muted small">Cash Out (Expenses)</div>
                <div class="fw-bold"><?php echo number_format($today_exp_cash, 0); ?> <?php echo htmlspecialchars($currency); ?></div>
                <div class="text-muted small">Cash-paid expenses today</div>
              </div>
            </div>
            <div class="col-12 col-md-4">
              <div class="border rounded p-2">
                <div class="text-muted small">Expected Cash At Counter (Today)</div>
                <div class="fw-bold"><?php echo number_format($expected_cash_today, 0); ?> <?php echo htmlspecialchars($currency); ?></div>
                <div class="text-muted small">(cash in − cash out − banked)</div>
              </div>
            </div>
          </div>

          <hr>

          <div class="row g-2 align-items-stretch">
            <div class="col-12 col-md-6">
              <div class="border rounded p-2 h-100">
                <div class="text-muted small">Banked Today (Approved/Locked)</div>
                <div class="fs-5 fw-bold"><?php echo number_format($today_banked_total, 0); ?> <?php echo htmlspecialchars($currency); ?></div>
                <div class="text-muted small">Included in expected cash formula.</div>
              </div>
            </div>
            <div class="col-12 col-md-6">
              <div class="border rounded p-2 h-100">
                <div class="text-muted small">Cash At Hand (Latest Declaration)</div>
                <div class="fs-5 fw-bold">
                  <?php echo number_format($computed_cash_at_hand, 0); ?> <?php echo htmlspecialchars($currency); ?>
                </div>
                <div class="text-muted small">
                  As at <?php echo htmlspecialchars((string)($latest_declaration['declaration_date'] ?? date('Y-m-d'))); ?>
                </div>
                <div class="text-muted small">
                  Variance applied: <?php echo number_format($latest_variance, 0); ?> <?php echo htmlspecialchars($currency); ?>
                </div>
              </div>
            </div>
            <div class="col-12">
              <div class="small text-muted">
                Formula: Gross (fees + POS) - expenses - banked + variance.
              </div>
            </div>
          </div>

        </div>
      </div>
    </div>

    <div class="col-12 col-xl-6">
      <div class="card shadow-sm">
        <div class="card-header d-flex align-items-center justify-content-between">
          <span class="fw-semibold">Quick Actions</span>
        </div>
        <div class="card-body d-flex flex-wrap gap-2">
          <a class="btn btn-outline-primary" href="users.php">Manage Users</a>
          <a class="btn btn-outline-primary" href="services.php">Services / Pricing</a>
          <a class="btn btn-outline-primary" href="products.php">Products (Drinks/Items)</a>
          <a class="btn btn-outline-primary" href="receipts.php">All Receipts</a>
          <a class="btn btn-outline-primary" href="reports.php">Reports</a>
          <a class="btn btn-outline-primary" href="banking.php">Banking Declarations</a>
          <a class="btn btn-outline-info" href="banking_requests.php?status=pending">
    Edit Requests
    <?php if (($pending_edit_requests ?? 0) > 0): ?>
      <span class="badge bg-danger"><?php echo (int)$pending_edit_requests; ?></span>
    <?php endif; ?>
  </a>
          <a class="btn btn-outline-primary" href="expenses.php">Expenses</a>
        </div>
      </div>
    </div>
  </div>

  <div class="row g-3 mt-1">
    <div class="col-12 col-xl-6">
      <div class="card shadow-sm">
        <div class="card-header d-flex align-items-center justify-content-between">
          <span class="fw-semibold">Recent Sauna Receipts</span>
          <a class="btn btn-sm btn-outline-secondary" href="receipts.php">View all</a>
        </div>
        <div class="table-responsive">
          <table class="table table-sm mb-0">
            <thead>
              <tr>
                <th>Receipt #</th>
                <th>Customer</th>
                <th class="text-end">Amount</th>
                <th>Method</th>
                <th>Receptionist</th>
                <th>Date</th>
              </tr>
            </thead>
            <tbody>
              <?php if (!$recent_receipts): ?>
                <tr><td colspan="6" class="text-muted p-3">No receipts yet.</td></tr>
              <?php else: foreach ($recent_receipts as $r): ?>
                <tr>
                  <td>
                    <a href="receipt_view.php?id=<?php echo (int)$r['id']; ?>">
                      <?php echo htmlspecialchars($r['receipt_no']); ?>
                    </a>
                  </td>
                  <td>
                    <?php
                      $cname = trim((string)$r['customer_name']);
                      $cphone = trim((string)$r['customer_phone']);
                      echo htmlspecialchars($cname !== '' ? $cname : 'Walk-in');
                      if ($cphone !== '') echo '<div class="text-muted small">'.htmlspecialchars($cphone).'</div>';
                    ?>
                  </td>
                  <td class="text-end"><?php echo number_format((float)$r['amount_paid'], 0); ?></td>
                  <td><?php echo htmlspecialchars($r['payment_method']); ?></td>
                  <td><?php echo htmlspecialchars($r['receptionist_name'] ?? '-'); ?></td>
                  <td class="text-muted small"><?php echo htmlspecialchars($r['created_at']); ?></td>
                </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <div class="col-12 col-xl-6">
      <div class="card shadow-sm">
        <div class="card-header d-flex align-items-center justify-content-between">
          <span class="fw-semibold">Recent POS Sales</span>
          <a class="btn btn-sm btn-outline-secondary" href="../reception/pos_sales.php">View all</a>
        </div>
        <div class="table-responsive">
          <table class="table table-sm mb-0">
            <thead>
              <tr>
                <th>Sale #</th>
                <th class="text-end">Total</th>
                <th>Method</th>
                <th>Cashier</th>
                <th>Date</th>
              </tr>
            </thead>
            <tbody>
              <?php if (!$recent_sales): ?>
                <tr><td colspan="5" class="text-muted p-3">No sales yet.</td></tr>
              <?php else: foreach ($recent_sales as $s): ?>
                <tr>
                  <td>
                    <a href="../reception/pos_view_sale.php?id=<?php echo (int)$s['id']; ?>">
                      <?php echo htmlspecialchars($s['sale_no']); ?>
                    </a>
                  </td>
                  <td class="text-end"><?php echo number_format((float)$s['total_amount'], 0); ?></td>
                  <td><?php echo htmlspecialchars($s['payment_method']); ?></td>
                  <td><?php echo htmlspecialchars($s['cashier_name'] ?? '-'); ?></td>
                  <td class="text-muted small"><?php echo htmlspecialchars($s['created_at']); ?></td>
                </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>

  </div>
</main>

<script>
(function () {
  var canvas = document.getElementById('trendChart');
  if (!canvas) return;

  var labels = <?php echo json_encode($trend_labels, JSON_UNESCAPED_SLASHES); ?>;
  var lineA = <?php echo json_encode($line_a_cfg['values'], JSON_UNESCAPED_SLASHES); ?>;
  var lineB = <?php echo json_encode($line_b_cfg['values'], JSON_UNESCAPED_SLASHES); ?>;
  var lineALabel = <?php echo json_encode($line_a_cfg['label'], JSON_UNESCAPED_SLASHES); ?>;
  var lineBLabel = <?php echo json_encode($line_b_cfg['label'], JSON_UNESCAPED_SLASHES); ?>;
  var lineAColor = <?php echo json_encode($line_a_cfg['color'], JSON_UNESCAPED_SLASHES); ?>;
  var lineBColor = <?php echo json_encode($line_b_cfg['color'], JSON_UNESCAPED_SLASHES); ?>;
  var xAxisLabel = <?php echo json_encode($x_axis_label, JSON_UNESCAPED_SLASHES); ?>;

  var ctx = canvas.getContext('2d');
  var w = (canvas.parentElement ? canvas.parentElement.clientWidth : canvas.clientWidth) || 900;
  var h = canvas.height || 220;
  canvas.width = w;

  var pad = { l: 42, r: 16, t: 12, b: 30 };
  var plotW = w - pad.l - pad.r;
  var plotH = h - pad.t - pad.b;
  var allValues = lineA.concat(lineB);
  var maxY = 1;
  allValues.forEach(function (v) {
    var num = Number(v) || 0;
    if (num > maxY) maxY = num;
  });

  var tip = document.createElement('div');
  tip.style.position = 'fixed';
  tip.style.pointerEvents = 'none';
  tip.style.background = 'rgba(15, 23, 42, 0.94)';
  tip.style.color = '#fff';
  tip.style.padding = '8px 10px';
  tip.style.borderRadius = '8px';
  tip.style.fontSize = '12px';
  tip.style.lineHeight = '1.35';
  tip.style.boxShadow = '0 10px 24px rgba(0,0,0,.25)';
  tip.style.zIndex = '2000';
  tip.style.display = 'none';
  document.body.appendChild(tip);

  function x(i) {
    if (labels.length <= 1) return pad.l;
    return pad.l + (i * plotW / (labels.length - 1));
  }
  function y(v) {
    return pad.t + (plotH - (v / maxY) * plotH);
  }

  function drawLine(values, color) {
    ctx.strokeStyle = color;
    ctx.lineWidth = 2;
    ctx.beginPath();
    values.forEach(function (v, i) {
      var px = x(i), py = y(v);
      if (i === 0) ctx.moveTo(px, py); else ctx.lineTo(px, py);
    });
    ctx.stroke();

    ctx.fillStyle = color;
    values.forEach(function (v, i) {
      var px = x(i), py = y(v);
      ctx.beginPath();
      ctx.arc(px, py, 2.6, 0, Math.PI * 2);
      ctx.fill();
    });
  }

  function render(activeIndex) {
    ctx.clearRect(0, 0, w, h);
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, w, h);

    ctx.strokeStyle = '#e5e9f2';
    ctx.lineWidth = 1;
    for (var g = 0; g <= 4; g++) {
      var gy = pad.t + (g * plotH / 4);
      ctx.beginPath();
      ctx.moveTo(pad.l, gy);
      ctx.lineTo(w - pad.r, gy);
      ctx.stroke();

      var val = Math.round(maxY - (g * maxY / 4));
      ctx.fillStyle = '#6b7280';
      ctx.font = '11px sans-serif';
      ctx.fillText('Shs ' + val.toLocaleString(), 4, gy + 4);
    }

    drawLine(lineA, lineAColor);
    drawLine(lineB, lineBColor);

    if (typeof activeIndex === 'number' && activeIndex >= 0 && activeIndex < labels.length) {
      var vx = x(activeIndex);
      ctx.strokeStyle = 'rgba(30,41,59,.35)';
      ctx.lineWidth = 1;
      ctx.beginPath();
      ctx.moveTo(vx, pad.t);
      ctx.lineTo(vx, pad.t + plotH);
      ctx.stroke();
    }

    ctx.fillStyle = '#6b7280';
    ctx.font = '11px sans-serif';
    labels.forEach(function (lbl, i) {
      var px = x(i);
      ctx.fillText(String(lbl), px - 10, h - 10);
    });

    ctx.fillStyle = '#475569';
    ctx.font = '12px sans-serif';
    ctx.fillText(String(xAxisLabel), Math.max((w / 2) - 20, 4), h - 2);
  }

  render();

  canvas.addEventListener('mousemove', function (e) {
    var rect = canvas.getBoundingClientRect();
    var mx = e.clientX - rect.left;
    var my = e.clientY - rect.top;

    if (mx < pad.l || mx > (w - pad.r) || my < pad.t || my > (pad.t + plotH)) {
      tip.style.display = 'none';
      render();
      return;
    }

    var idx = 0;
    if (labels.length > 1) {
      idx = Math.round(((mx - pad.l) / plotW) * (labels.length - 1));
      if (idx < 0) idx = 0;
      if (idx >= labels.length) idx = labels.length - 1;
    }

    render(idx);

    tip.innerHTML =
      '<div style="font-weight:700;margin-bottom:2px;">' + labels[idx] + '</div>' +
      '<div style="color:' + lineAColor + ';">' + lineALabel + ': Shs ' + Math.round(lineA[idx] || 0).toLocaleString() + '</div>' +
      '<div style="color:' + lineBColor + ';">' + lineBLabel + ': Shs ' + Math.round(lineB[idx] || 0).toLocaleString() + '</div>';
    tip.style.left = (e.clientX + 14) + 'px';
    tip.style.top = (e.clientY + 14) + 'px';
    tip.style.display = 'block';
  });

  canvas.addEventListener('mouseleave', function () {
    tip.style.display = 'none';
    render();
  });

  window.addEventListener('resize', function () {
    w = (canvas.parentElement ? canvas.parentElement.clientWidth : canvas.clientWidth) || 900;
    canvas.width = w;
    plotW = w - pad.l - pad.r;
    render();
  });
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
