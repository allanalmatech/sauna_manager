<?php
// admin/dashboard.php
declare(strict_types=1);



require_once __DIR__ . '/../config/db.php';       // expects $mysqli (mysqli)
require_once __DIR__ . '/../config/app.php';      // expects $APP array (optional)
require_once __DIR__ . '/../includes/auth.php';   // requires login + role checks
require_once __DIR__ . '/../includes/functions.php';


require_login();
require_role('admin');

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
     WHERE created_at BETWEEN ? AND ?",
    "ss",
    [$start, $end]
);

$today_sauna_count = get_count(
    $mysqli,
    "SELECT COUNT(*) AS cnt
     FROM receipts
     WHERE created_at BETWEEN ? AND ?",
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
     WHERE payment_method = 'Cash' AND created_at BETWEEN ? AND ?",
    "ss",
    [$start, $end]
);

$today_pos_cash = get_sum(
    $mysqli,
    "SELECT COALESCE(SUM(total_amount),0) AS total
     FROM sales
     WHERE payment_method = 'Cash' AND created_at BETWEEN ? AND ?",
    "ss",
    [$start, $end]
);

$today_exp_cash = get_sum(
    $mysqli,
    "SELECT COALESCE(SUM(amount),0) AS total
     FROM expenses
     WHERE payment_method = 'Cash' AND expense_date BETWEEN ? AND ?",
    "ss",
    [$start, $end]
);

$expected_cash_today = ($today_sauna_cash + $today_pos_cash) - $today_exp_cash;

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

// Recent receipts and sales
$recent_receipts = get_rows(
    $mysqli,
    "SELECT r.id, r.receipt_no, r.customer_name, r.customer_phone, r.amount_paid, r.payment_method, r.created_at,
            u.full_name AS receptionist_name
     FROM receipts r
     LEFT JOIN users u ON u.id = r.receptionist_id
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

// ---------- Page ----------
$page_title = "Admin Dashboard";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_admin.php';
?>

<main class="container-fluid py-3">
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

  <?php if ($pending_declarations > 0): ?>
    <div class="alert alert-warning">
      <strong>Pending Banking Declarations:</strong> <?php echo (int)$pending_declarations; ?> awaiting approval.
      <a class="alert-link" href="banking.php">Review now</a>.
    </div>
  <?php endif; ?>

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
                <div class="text-muted small">Cash In (Fees + POS)</div>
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
                <div class="text-muted small">Expected Cash (Today)</div>
                <div class="fw-bold"><?php echo number_format($expected_cash_today, 0); ?> <?php echo htmlspecialchars($currency); ?></div>
                <div class="text-muted small">(cash in − cash out)</div>
              </div>
            </div>
          </div>

          <hr>

          <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
            <div>
              <div class="text-muted small">Banked Today (Approved/Locked)</div>
              <div class="fs-5 fw-bold"><?php echo number_format($today_banked_total, 0); ?> <?php echo htmlspecialchars($currency); ?></div>
            </div>

            <div class="text-end">
              <div class="text-muted small">Latest Cash-at-hand Snapshot</div>
              <?php if ($latest_declaration): ?>
                <div class="fw-bold">
                  <?php echo number_format((float)$latest_declaration['cash_at_hand_after'], 0); ?> <?php echo htmlspecialchars($currency); ?>
                </div>
                <div class="text-muted small">
                  Decl#: <?php echo htmlspecialchars($latest_declaration['declaration_no']); ?> •
                  Date: <?php echo htmlspecialchars($latest_declaration['declaration_date']); ?> •
                  Var: <?php echo number_format((float)$latest_declaration['variance'], 0); ?>
                </div>
              <?php else: ?>
                <div class="text-muted">No approved banking declaration yet.</div>
              <?php endif; ?>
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

</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
