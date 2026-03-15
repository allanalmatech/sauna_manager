<?php
// reception/view_declaration.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

require_login();
if (!in_array($_SESSION['role'] ?? '', ['receptionist', 'admin'], true)) {
    header("Location: " . rtrim($APP['base_url'] ?? '', '/') . "/index.php");
    exit;
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set($APP['timezone'] ?? 'Africa/Kampala');

$base     = rtrim($APP['base_url'] ?? '', '/');
$currency = $APP['currency'] ?? 'UGX';

function h($s): string { return htmlspecialchars((string)$s); }
function nf($n): string { return number_format((float)$n, 0); }

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id <= 0) {
    header("Location: {$base}/reception/banking_list.php");
    exit;
}

// ---------------- Fetch declaration ----------------
$st = $mysqli->prepare("
    SELECT
        b.*,
        u1.full_name AS declared_by_name,
        u2.full_name AS approved_by_name
    FROM banking_declarations b
    LEFT JOIN users u1 ON u1.id = b.declared_by
    LEFT JOIN users u2 ON u2.id = b.approved_by
    WHERE b.id = ?
    LIMIT 1
");
$st->bind_param('i', $id);
$st->execute();
$rs = $st->get_result();
$decl = $rs ? $rs->fetch_assoc() : null;
$st->close();

if (!$decl) {
    header("Location: {$base}/reception/banking_list.php");
    exit;
}

$decl_date = (string)$decl['declaration_date'];
$fromDT = $decl_date . " 00:00:00";
$toDT   = $decl_date . " 23:59:59";

// OPTIONAL: if you truly track shift times, you can narrow by shift here.
// For now, we show all of that date.

// ---------------- Fetch receipts for that date ----------------
$receipts = [];
$stR = $mysqli->prepare("
    SELECT
        id,
        receipt_no,
        created_at,
        amount_paid,
        barcode_value
    FROM receipts
    WHERE COALESCE(approval_status,'Approved')='Approved'
      AND created_at BETWEEN ? AND ?
    ORDER BY created_at DESC
");
$stR->bind_param('ss', $fromDT, $toDT);
$stR->execute();
$rsR = $stR->get_result();
if ($rsR) while ($r = $rsR->fetch_assoc()) $receipts[] = $r;
$stR->close();

$receipts_total = 0.0;
foreach ($receipts as $r) $receipts_total += (float)$r['amount_paid'];

// ---------------- Fetch sales for that date ----------------
$sales = [];
$stS = $mysqli->prepare("
    SELECT
        s.id,
        s.sale_no,
        s.total_amount,
        s.payment_method,
        s.created_at,
        u.full_name AS cashier
    FROM sales s
    LEFT JOIN users u ON u.id = s.created_by
    WHERE s.created_at BETWEEN ? AND ?
    ORDER BY s.created_at DESC
");
$stS->bind_param('ss', $fromDT, $toDT);
$stS->execute();
$rsS = $stS->get_result();
if ($rsS) while ($r = $rsS->fetch_assoc()) $sales[] = $r;
$stS->close();

$sales_total = 0.0;
foreach ($sales as $s) $sales_total += (float)$s['total_amount'];

$computed_expected = $receipts_total + $sales_total; // what system sees for that day
$declared_expected = (float)$decl['expected_cash'];

$page_title = "Declaration Details";
require_once __DIR__ . '/../includes/header.php';

if (($_SESSION['role'] ?? '') === 'admin') {
    require_once __DIR__ . '/../includes/sidebar_admin.php';
} else {
    require_once __DIR__ . '/../includes/sidebar_reception.php';
}
?>

<style>
@media print {
  .no-print { display:none !important; }
  body { background:#fff !important; }
  .app-content { padding:0 !important; background:#fff !important; }
}
.k { color:#6c757d; }
</style>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 no-print">
  <div>
    <h4 class="mb-0">Declaration: <?php echo h($decl['declaration_no']); ?></h4>
    <small class="text-muted">Receipts & sales that contribute to expected cash.</small>
  </div>
  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/reception/banking_list.php">Back</a>
    <button class="btn btn-primary" onclick="window.print()">Print</button>
  </div>
</div>

<div class="row g-3">
  <div class="col-12 col-lg-4">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Declaration Summary</div>
      <div class="card-body">
        <div class="d-flex justify-content-between mb-2">
          <div class="k">Date</div>
          <div class="fw-semibold"><?php echo h($decl_date); ?></div>
        </div>
        <div class="d-flex justify-content-between mb-2">
          <div class="k">Shift</div>
          <div><?php echo h($decl['shift'] ?? '—'); ?></div>
        </div>
        <hr>

        <div class="d-flex justify-content-between mb-2">
          <div class="k">Expected (saved)</div>
          <div class="fw-bold"><?php echo nf($declared_expected); ?> <?php echo h($currency); ?></div>
        </div>
        <div class="d-flex justify-content-between mb-2">
          <div class="k">Declared Cash</div>
          <div class="fw-bold"><?php echo nf($decl['declared_cash']); ?> <?php echo h($currency); ?></div>
        </div>
        <div class="d-flex justify-content-between mb-2">
          <div class="k">Amount Banked</div>
          <div class="fw-bold text-success"><?php echo nf($decl['amount_banked']); ?> <?php echo h($currency); ?></div>
        </div>
        <div class="d-flex justify-content-between mb-2">
          <div class="k">Cash After</div>
          <div class="fw-bold text-primary"><?php echo nf($decl['cash_at_hand_after']); ?> <?php echo h($currency); ?></div>
        </div>
        <div class="d-flex justify-content-between mb-2">
          <div class="k">Variance</div>
          <?php $v = (float)$decl['variance']; ?>
          <div class="fw-bold <?php echo ($v < 0) ? 'text-danger' : 'text-success'; ?>">
            <?php echo nf($v); ?> <?php echo h($currency); ?>
          </div>
        </div>

        <hr>

        <div class="d-flex justify-content-between mb-2">
          <div class="k">System Expected (computed)</div>
          <div class="fw-semibold"><?php echo nf($computed_expected); ?> <?php echo h($currency); ?></div>
        </div>
        <div class="small text-muted">
          This is calculated as: sauna receipts + POS sales for <?php echo h($decl_date); ?>.
        </div>
      </div>
    </div>
  </div>

  <div class="col-12 col-lg-8">
    <div class="card shadow-sm mb-3">
      <div class="card-header fw-semibold">
        Sauna Receipts (<?php echo h($decl_date); ?>)
        <span class="badge text-bg-light ms-2">Total: <?php echo nf($receipts_total); ?> <?php echo h($currency); ?></span>
      </div>
      <div class="table-responsive">
        <table class="table table-sm mb-0 align-middle">
          <thead class="table-light">
            <tr>
              <th>Time</th>
              <th>Receipt #</th>
              <th>Barcode</th>
              <th class="text-end">Amount</th>
            </tr>
          </thead>
          <tbody>
          <?php if (!$receipts): ?>
            <tr><td colspan="4" class="text-muted p-3">No receipts found for this date.</td></tr>
          <?php else: foreach ($receipts as $r): ?>
            <tr>
              <td><?php echo h(date('H:i', strtotime($r['created_at']))); ?></td>
              <td class="fw-semibold"><?php echo h($r['receipt_no'] ?? ('#'.$r['id'])); ?></td>
              <td class="mono"><?php echo h($r['barcode_value'] ?? '—'); ?></td>
              <td class="text-end fw-semibold"><?php echo nf($r['amount_paid']); ?> <?php echo h($currency); ?></td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="card shadow-sm">
      <div class="card-header fw-semibold">
        POS Sales (<?php echo h($decl_date); ?>)
        <span class="badge text-bg-light ms-2">Total: <?php echo nf($sales_total); ?> <?php echo h($currency); ?></span>
      </div>
      <div class="table-responsive">
        <table class="table table-sm mb-0 align-middle">
          <thead class="table-light">
            <tr>
              <th>Time</th>
              <th>Sale #</th>
              <th>Cashier</th>
              <th>Payment</th>
              <th class="text-end">Amount</th>
              <th class="text-end">Action</th>
            </tr>
          </thead>
          <tbody>
          <?php if (!$sales): ?>
            <tr><td colspan="6" class="text-muted p-3">No POS sales found for this date.</td></tr>
          <?php else: foreach ($sales as $s): ?>
            <tr>
              <td><?php echo h(date('H:i', strtotime($s['created_at']))); ?></td>
              <td class="fw-semibold"><?php echo h($s['sale_no']); ?></td>
              <td><?php echo h($s['cashier'] ?? '—'); ?></td>
              <td><span class="badge text-bg-light"><?php echo h(strtoupper($s['payment_method'])); ?></span></td>
              <td class="text-end fw-semibold"><?php echo nf($s['total_amount']); ?> <?php echo h($currency); ?></td>
              <td class="text-end">
                <a class="btn btn-sm btn-outline-primary"
                   href="<?php echo $base; ?>/reception/sale_view.php?id=<?php echo (int)$s['id']; ?>">
                  View
                </a>
              </td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>

  </div>
</div>

</main>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
