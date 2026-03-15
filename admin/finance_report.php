<?php
// admin/finance_report.php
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
function qrow(mysqli $mysqli, string $sql, string $types = '', array $params = []): array {
    $stmt = $mysqli->prepare($sql);
    if (!$stmt) return [];
    if ($types !== '' && !empty($params)) $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : [];
    $stmt->close();
    return $row ?: [];
}

function qrows(mysqli $mysqli, string $sql, string $types = '', array $params = []): array {
    $stmt = $mysqli->prepare($sql);
    if (!$stmt) return [];
    if ($types !== '' && !empty($params)) $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];
    if ($res) while ($r = $res->fetch_assoc()) $rows[] = $r;
    $stmt->close();
    return $rows;
}

function nf($n): string { return number_format((float)$n, 0); }
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// -------------------- Filters --------------------
$from = $_GET['from'] ?? date('Y-m-01');
$to   = $_GET['to'] ?? date('Y-m-d');

$fromDT = $from . ' 00:00:00';
$toDT   = $to   . ' 23:59:59';

// -------------------- Summary Totals (range) --------------------
// Sauna receipts income
$receiptsTotals = qrow($mysqli, "
    SELECT
      COALESCE(SUM(amount_paid),0) AS total,
      COALESCE(SUM(CASE WHEN payment_method='Cash' THEN amount_paid ELSE 0 END),0) AS cash,
      COALESCE(SUM(CASE WHEN payment_method='Mobile Money' THEN amount_paid ELSE 0 END),0) AS momo,
      COALESCE(SUM(CASE WHEN payment_method='Card' THEN amount_paid ELSE 0 END),0) AS card,
      COALESCE(SUM(CASE WHEN payment_method='Bank' THEN amount_paid ELSE 0 END),0) AS bank
    FROM receipts
    WHERE COALESCE(approval_status,'Approved')='Approved'
      AND created_at BETWEEN ? AND ?
", "ss", [$fromDT, $toDT]);

// POS sales income
$salesTotals = qrow($mysqli, "
    SELECT
      COALESCE(SUM(total_amount),0) AS total,
      COALESCE(SUM(CASE WHEN payment_method='Cash' THEN total_amount ELSE 0 END),0) AS cash,
      COALESCE(SUM(CASE WHEN payment_method='Mobile Money' THEN total_amount ELSE 0 END),0) AS momo,
      COALESCE(SUM(CASE WHEN payment_method='Card' THEN total_amount ELSE 0 END),0) AS card,
      COALESCE(SUM(CASE WHEN payment_method='Bank' THEN total_amount ELSE 0 END),0) AS bank
    FROM sales
    WHERE created_at BETWEEN ? AND ?
", "ss", [$fromDT, $toDT]);

// Expenses outflow
$expenseTotals = qrow($mysqli, "
    SELECT
      COALESCE(SUM(amount),0) AS total,
      COALESCE(SUM(CASE WHEN payment_method='Cash' THEN amount ELSE 0 END),0) AS cash,
      COALESCE(SUM(CASE WHEN payment_method='Mobile Money' THEN amount ELSE 0 END),0) AS momo,
      COALESCE(SUM(CASE WHEN payment_method='Card' THEN amount ELSE 0 END),0) AS card,
      COALESCE(SUM(CASE WHEN payment_method='Bank' THEN amount ELSE 0 END),0) AS bank
    FROM expenses
    WHERE expense_date BETWEEN ? AND ?
", "ss", [$fromDT, $toDT]);

// Banking declarations (approved/locked only)
$bankingTotals = qrow($mysqli, "
    SELECT
      COALESCE(SUM(amount_banked),0) AS banked_total,
      COALESCE(SUM(declared_cash),0) AS declared_total,
      COALESCE(SUM(expected_cash),0) AS expected_total,
      COALESCE(SUM(variance),0) AS variance_total
    FROM banking_declarations
    WHERE declaration_date BETWEEN ? AND ?
      AND status IN ('Approved','Locked')
", "ss", [$from, $to]);

// Latest cash-at-hand snapshot (overall)
$latestDecl = qrow($mysqli, "
    SELECT declaration_no, declaration_date, cash_at_hand_after, amount_banked, variance, status
    FROM banking_declarations
    WHERE status IN ('Approved','Locked')
    ORDER BY declaration_date DESC, id DESC
    LIMIT 1
");

// -------------------- Cash Reconciliation (range) --------------------
$cash_in  = (float)$receiptsTotals['cash'] + (float)$salesTotals['cash'];
$cash_out = (float)$expenseTotals['cash'];
$expected_cash_range = $cash_in - $cash_out;
$banked_range = (float)$bankingTotals['banked_total'];
$net_income_range = ((float)$receiptsTotals['total'] + (float)$salesTotals['total']) - (float)$expenseTotals['total'];

// -------------------- Daily Breakdown (range) --------------------
$daily = qrows($mysqli, "
    SELECT d, type, cash, momo, card, bank, total FROM (
      SELECT DATE(created_at) AS d,
             'receipts' AS type,
             COALESCE(SUM(CASE WHEN payment_method='Cash' THEN amount_paid ELSE 0 END),0) AS cash,
             COALESCE(SUM(CASE WHEN payment_method='Mobile Money' THEN amount_paid ELSE 0 END),0) AS momo,
             COALESCE(SUM(CASE WHEN payment_method='Card' THEN amount_paid ELSE 0 END),0) AS card,
             COALESCE(SUM(CASE WHEN payment_method='Bank' THEN amount_paid ELSE 0 END),0) AS bank,
             COALESCE(SUM(amount_paid),0) AS total
      FROM receipts
      WHERE COALESCE(approval_status,'Approved')='Approved'
        AND created_at BETWEEN ? AND ?
      GROUP BY DATE(created_at)

      UNION ALL

      SELECT DATE(created_at) AS d,
             'sales' AS type,
             COALESCE(SUM(CASE WHEN payment_method='Cash' THEN total_amount ELSE 0 END),0) AS cash,
             COALESCE(SUM(CASE WHEN payment_method='Mobile Money' THEN total_amount ELSE 0 END),0) AS momo,
             COALESCE(SUM(CASE WHEN payment_method='Card' THEN total_amount ELSE 0 END),0) AS card,
             COALESCE(SUM(CASE WHEN payment_method='Bank' THEN total_amount ELSE 0 END),0) AS bank,
             COALESCE(SUM(total_amount),0) AS total
      FROM sales
      WHERE created_at BETWEEN ? AND ?
      GROUP BY DATE(created_at)

      UNION ALL

      SELECT DATE(expense_date) AS d,
             'expenses' AS type,
             COALESCE(SUM(CASE WHEN payment_method='Cash' THEN amount ELSE 0 END),0) AS cash,
             COALESCE(SUM(CASE WHEN payment_method='Mobile Money' THEN amount ELSE 0 END),0) AS momo,
             COALESCE(SUM(CASE WHEN payment_method='Card' THEN amount ELSE 0 END),0) AS card,
             COALESCE(SUM(CASE WHEN payment_method='Bank' THEN amount ELSE 0 END),0) AS bank,
             COALESCE(SUM(amount),0) AS total
      FROM expenses
      WHERE expense_date BETWEEN ? AND ?
      GROUP BY DATE(expense_date)
    ) x
    ORDER BY d DESC
", "ssssss", [$fromDT, $toDT, $fromDT, $toDT, $fromDT, $toDT]);

$dailyAgg = [];
foreach ($daily as $r) {
    $d = $r['d'];
    if (!isset($dailyAgg[$d])) {
        $dailyAgg[$d] = [
            'income_total' => 0.0,
            'expense_total' => 0.0,
            'cash_in' => 0.0,
            'cash_out' => 0.0,
            'momo_in' => 0.0,
            'card_in' => 0.0,
            'bank_in' => 0.0,
        ];
    }

    $type = $r['type'];
    $total = (float)$r['total'];
    $cash  = (float)$r['cash'];
    $momo  = (float)$r['momo'];
    $card  = (float)$r['card'];
    $bank  = (float)$r['bank'];

    if ($type === 'expenses') {
        $dailyAgg[$d]['expense_total'] += $total;
        $dailyAgg[$d]['cash_out'] += $cash;
    } else {
        $dailyAgg[$d]['income_total'] += $total;
        $dailyAgg[$d]['cash_in'] += $cash;
        $dailyAgg[$d]['momo_in'] += $momo;
        $dailyAgg[$d]['card_in'] += $card;
        $dailyAgg[$d]['bank_in'] += $bank;
    }
}
krsort($dailyAgg);

// -------------------- Page --------------------
$page_title = "Finance Report";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_admin.php';
?>

<style>
@media print {
  /* hide everything */
  body * { visibility: hidden !important; }

  /* show only print area */
  #printArea, #printArea * { visibility: visible !important; }

  /* hide sidebar/top stuff */
  .sidebar, nav, header, footer, .no-print { display: none !important; }

  @page { size: A4; margin: 12mm; }

  #printArea{
    position: absolute !important;
    left: 0 !important;
    top: 0 !important;
    width: 100% !important;
  }

  .print-header{ display:block !important; }

  table { page-break-inside: auto; }
  tr { page-break-inside: avoid; page-break-after: auto; }
  thead { display: table-header-group; }
}
.print-header{ display:none; }
</style>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3 no-print">
  <div>
    <h4 class="mb-0">Finance Report</h4>
    <small class="text-muted">Transparent income, expenses, and cash reconciliation.</small>
  </div>
  <div class="d-flex gap-2">
    <button class="btn btn-primary" onclick="window.print()">Print / Save PDF</button>
  </div>
</div>

<div class="card shadow-sm mb-3 no-print">
  <div class="card-body">
    <form class="row g-2 align-items-end" method="get">
      <div class="col-12 col-md-4">
        <label class="form-label">From</label>
        <input type="date" name="from" class="form-control" value="<?php echo h($from); ?>">
      </div>
      <div class="col-12 col-md-4">
        <label class="form-label">To</label>
        <input type="date" name="to" class="form-control" value="<?php echo h($to); ?>">
      </div>
      <div class="col-12 col-md-4 d-grid">
        <button class="btn btn-outline-primary">Generate</button>
      </div>
    </form>
  </div>
</div>

<div id="printArea">
  <div class="print-header">
    <h3 class="mb-0">Finance Report</h3>
    <div class="text-muted">Range: <?php echo h($from); ?> → <?php echo h($to); ?></div>
    <div class="text-muted">Generated: <?php echo h(date('Y-m-d H:i')); ?></div>
    <hr>
  </div>

  <div class="row g-3">
    <div class="col-12 col-xl-4">
      <div class="card shadow-sm">
        <div class="card-header fw-semibold">Income (<?php echo h($from); ?> → <?php echo h($to); ?>)</div>
        <div class="card-body">
          <div class="d-flex justify-content-between">
            <span class="text-muted">Sauna Fees</span>
            <b><?php echo nf($receiptsTotals['total']); ?> <?php echo h($currency); ?></b>
          </div>
          <div class="d-flex justify-content-between">
            <span class="text-muted">POS Sales</span>
            <b><?php echo nf($salesTotals['total']); ?> <?php echo h($currency); ?></b>
          </div>
          <hr>
          <div class="d-flex justify-content-between">
            <span class="text-muted">Total Income</span>
            <b><?php echo nf((float)$receiptsTotals['total'] + (float)$salesTotals['total']); ?> <?php echo h($currency); ?></b>
          </div>

          <div class="mt-3 small text-muted">Income by method</div>
          <div class="small">
            Cash: <b><?php echo nf((float)$receiptsTotals['cash'] + (float)$salesTotals['cash']); ?></b> |
            MoMo: <b><?php echo nf((float)$receiptsTotals['momo'] + (float)$salesTotals['momo']); ?></b> |
            Card: <b><?php echo nf((float)$receiptsTotals['card'] + (float)$salesTotals['card']); ?></b> |
            Bank: <b><?php echo nf((float)$receiptsTotals['bank'] + (float)$salesTotals['bank']); ?></b>
          </div>
        </div>
      </div>
    </div>

    <div class="col-12 col-xl-4">
      <div class="card shadow-sm">
        <div class="card-header fw-semibold">Expenses (<?php echo h($from); ?> → <?php echo h($to); ?>)</div>
        <div class="card-body">
          <div class="d-flex justify-content-between">
            <span class="text-muted">Total Expenses</span>
            <b><?php echo nf($expenseTotals['total']); ?> <?php echo h($currency); ?></b>
          </div>
          <div class="mt-2 small text-muted">Expenses by method</div>
          <div class="small">
            Cash: <b><?php echo nf($expenseTotals['cash']); ?></b> |
            MoMo: <b><?php echo nf($expenseTotals['momo']); ?></b> |
            Card: <b><?php echo nf($expenseTotals['card']); ?></b> |
            Bank: <b><?php echo nf($expenseTotals['bank']); ?></b>
          </div>
          <hr>
          <div class="d-flex justify-content-between">
            <span class="text-muted">Net (Income − Expenses)</span>
            <b><?php echo nf($net_income_range); ?> <?php echo h($currency); ?></b>
          </div>
        </div>
      </div>
    </div>

    <div class="col-12 col-xl-4">
      <div class="card shadow-sm">
        <div class="card-header fw-semibold">Cash Reconciliation (Range)</div>
        <div class="card-body">
          <div class="d-flex justify-content-between">
            <span class="text-muted">Cash In (Fees+POS)</span>
            <b><?php echo nf($cash_in); ?> <?php echo h($currency); ?></b>
          </div>
          <div class="d-flex justify-content-between">
            <span class="text-muted">Cash Out (Expenses)</span>
            <b><?php echo nf($cash_out); ?> <?php echo h($currency); ?></b>
          </div>
          <hr>
          <div class="d-flex justify-content-between">
            <span class="text-muted">Expected Cash (Transactions)</span>
            <b><?php echo nf($expected_cash_range); ?> <?php echo h($currency); ?></b>
          </div>
          <div class="d-flex justify-content-between">
            <span class="text-muted">Total Banked (Approved/Locked)</span>
            <b><?php echo nf($banked_range); ?> <?php echo h($currency); ?></b>
          </div>
          <div class="mt-2 small text-muted">
            Banking declarations variance (sum): <b><?php echo nf($bankingTotals['variance_total'] ?? 0); ?></b>
          </div>

          <hr>
          <div class="small text-muted">Latest cash-at-hand snapshot</div>
          <?php if (!empty($latestDecl)): ?>
            <div class="d-flex justify-content-between">
              <span class="text-muted">Cash at hand after</span>
              <b><?php echo nf($latestDecl['cash_at_hand_after'] ?? 0); ?> <?php echo h($currency); ?></b>
            </div>
            <div class="small text-muted">
              Decl#: <?php echo h($latestDecl['declaration_no'] ?? '-'); ?> •
              Date: <?php echo h($latestDecl['declaration_date'] ?? '-'); ?> •
              Status: <?php echo h($latestDecl['status'] ?? '-'); ?>
            </div>
          <?php else: ?>
            <div class="text-muted">No approved/locked banking declaration yet.</div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <div class="card shadow-sm mt-3">
    <div class="card-header fw-semibold">Daily Summary</div>
    <div class="table-responsive">
      <table class="table table-sm mb-0">
        <thead>
          <tr>
            <th>Date</th>
            <th class="text-end">Income</th>
            <th class="text-end">Expenses</th>
            <th class="text-end">Net</th>
            <th class="text-end">Cash In</th>
            <th class="text-end">Cash Out</th>
            <th class="text-end">Expected Cash</th>
            <th class="text-end">MoMo In</th>
            <th class="text-end">Card In</th>
            <th class="text-end">Bank In</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$dailyAgg): ?>
            <tr><td colspan="10" class="text-muted p-3">No records found in this date range.</td></tr>
          <?php else: foreach ($dailyAgg as $d => $x): ?>
            <?php
              $income = (float)$x['income_total'];
              $exp    = (float)$x['expense_total'];
              $net    = $income - $exp;
              $cashIn = (float)$x['cash_in'];
              $cashOut= (float)$x['cash_out'];
              $expected = $cashIn - $cashOut;
            ?>
            <tr>
              <td><?php echo h($d); ?></td>
              <td class="text-end"><?php echo nf($income); ?></td>
              <td class="text-end"><?php echo nf($exp); ?></td>
              <td class="text-end"><b><?php echo nf($net); ?></b></td>
              <td class="text-end"><?php echo nf($cashIn); ?></td>
              <td class="text-end"><?php echo nf($cashOut); ?></td>
              <td class="text-end"><b><?php echo nf($expected); ?></b></td>
              <td class="text-end"><?php echo nf($x['momo_in']); ?></td>
              <td class="text-end"><?php echo nf($x['card_in']); ?></td>
              <td class="text-end"><?php echo nf($x['bank_in']); ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div><!-- /printArea -->

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
