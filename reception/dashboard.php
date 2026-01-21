<?php
// reception/dashboard.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

require_login();
require_role('receptionist'); // only receptionist

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set($APP['timezone'] ?? 'Africa/Kampala');

$base     = rtrim($APP['base_url'] ?? '', '/');
$currency = $APP['currency'] ?? 'UGX';

// ---------- helpers ----------
function h($s): string { return htmlspecialchars((string)$s); }
function nf($n): string { return number_format((float)$n, 0); }

/**
 * Safe query helpers: if a table/column doesn't exist yet, return defaults instead of crashing the dashboard.
 * (You are still building schema, so this prevents the receptionist UI from breaking.)
 */
function safe_row(mysqli $db, string $sql, string $types = '', array $params = [], array $fallback = []): array {
    try {
        $st = $db->prepare($sql);
        if ($st === false) return $fallback;
        if ($types !== '') $st->bind_param($types, ...$params);
        $st->execute();
        $rs = $st->get_result();
        $row = $rs ? $rs->fetch_assoc() : null;
        $st->close();
        return $row ?: $fallback;
    } catch (Throwable $e) {
        return $fallback;
    }
}

function safe_rows(mysqli $db, string $sql, string $types = '', array $params = []): array {
    try {
        $st = $db->prepare($sql);
        if ($st === false) return [];
        if ($types !== '') $st->bind_param($types, ...$params);
        $st->execute();
        $rs = $st->get_result();
        $out = [];
        if ($rs) while ($r = $rs->fetch_assoc()) $out[] = $r;
        $st->close();
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

$today = date('Y-m-d');
$fromDT = $today . ' 00:00:00';
$toDT   = $today . ' 23:59:59';

$my_id = (int)($_SESSION['user_id'] ?? 0);

// ---------- Stats (today) ----------
$sauna_today = safe_row(
    $mysqli,
    "SELECT COUNT(*) AS cnt, COALESCE(SUM(amount_paid),0) AS total
     FROM receipts
     WHERE created_at BETWEEN ? AND ?",
    "ss",
    [$fromDT, $toDT],
    ['cnt' => 0, 'total' => 0]
);

$pos_today = safe_row(
    $mysqli,
    "SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amount),0) AS total
     FROM sales
     WHERE created_at BETWEEN ? AND ?",
    "ss",
    [$fromDT, $toDT],
    ['cnt' => 0, 'total' => 0]
);

$gross_today = (float)$sauna_today['total'] + (float)$pos_today['total'];

// Banking totals (today) - table name used in our banking flow: banking_declarations
$banked_today = safe_row(
    $mysqli,
    "SELECT COUNT(*) AS cnt, COALESCE(SUM(banked_amount),0) AS total
     FROM banking_declarations
     WHERE declared_at BETWEEN ? AND ?",
    "ss",
    [$fromDT, $toDT],
    ['cnt' => 0, 'total' => 0]
);

// Cash at hand (latest declaration today)
$cash_latest = safe_row(
    $mysqli,
    "SELECT cash_at_hand, declared_at
     FROM banking_declarations
     WHERE DATE(declared_at)=?
     ORDER BY declared_at DESC
     LIMIT 1",
    "s",
    [$today],
    ['cash_at_hand' => 0, 'declared_at' => null]
);

// My receipts today (optional)
$my_receipts_today = safe_row(
    $mysqli,
    "SELECT COUNT(*) AS cnt, COALESCE(SUM(amount_paid),0) AS total
     FROM receipts
     WHERE created_by=? AND created_at BETWEEN ? AND ?",
    "iss",
    [$my_id, $fromDT, $toDT],
    ['cnt' => 0, 'total' => 0]
);

// ---------- Recent activity ----------
$recent_receipts = safe_rows(
    $mysqli,
    "SELECT id, receipt_no, customer_name, amount_paid, barcode_value, created_at
     FROM receipts
     ORDER BY created_at DESC, id DESC
     LIMIT 10"
);

$recent_sales = safe_rows(
    $mysqli,
    "SELECT id, sale_no, total_amount, created_at
     FROM sales
     ORDER BY created_at DESC, id DESC
     LIMIT 10"
);

$page_title = "Reception Dashboard";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_reception.php';
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Reception Dashboard</h4>
    <small class="text-muted"><?php echo h($today); ?> • Quick actions + today totals</small>
  </div>

  <div class="d-flex flex-wrap gap-2">
     
    <?php
    // Customize button text/style if you want
    $drawer_btn_text  = '💵 Open Cash Drawer';
    $drawer_btn_class = 'btn btn-warning';
    require __DIR__ . '/../includes/cash_drawer_widget.php';
  ?>
    <a class="btn btn-primary" href="<?php echo $base; ?>/reception/new_receipt.php">+ New Sauna Receipt</a>
    <a class="btn btn-outline-primary" href="<?php echo $base; ?>/reception/new_sale.php">+ New Product Sale</a>
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/reception/banking_view.php">Banking / Declarations</a>
  </div>
</div>

<div class="row g-3">
  <div class="col-12 col-md-3">
    <div class="card shadow-sm">
      <div class="card-body">
        <div class="text-muted small">Sauna Receipts (Today)</div>
        <div class="fs-5 fw-bold"><?php echo nf($sauna_today['total']); ?> <?php echo h($currency); ?></div>
        <div class="text-muted small"><?php echo (int)$sauna_today['cnt']; ?> receipt(s)</div>
      </div>
    </div>
  </div>

  <div class="col-12 col-md-3">
    <div class="card shadow-sm">
      <div class="card-body">
        <div class="text-muted small">Product Sales (Today)</div>
        <div class="fs-5 fw-bold"><?php echo nf($pos_today['total']); ?> <?php echo h($currency); ?></div>
        <div class="text-muted small"><?php echo (int)$pos_today['cnt']; ?> sale(s)</div>
      </div>
    </div>
  </div>

  <div class="col-12 col-md-3">
    <div class="card shadow-sm">
      <div class="card-body">
        <div class="text-muted small">Gross Collected (Today)</div>
        <div class="fs-5 fw-bold"><?php echo nf($gross_today); ?> <?php echo h($currency); ?></div>
        <div class="text-muted small">Sauna + Sales</div>
      </div>
    </div>
  </div>

  <div class="col-12 col-md-3">
    <div class="card shadow-sm">
      <div class="card-body">
        <div class="text-muted small">Banked (Today)</div>
        <div class="fs-5 fw-bold"><?php echo nf($banked_today['total']); ?> <?php echo h($currency); ?></div>
        <div class="text-muted small"><?php echo (int)$banked_today['cnt']; ?> declaration(s)</div>
      </div>
    </div>
  </div>

  <div class="col-12 col-md-6">
    <div class="card shadow-sm">
      <div class="card-body">
        <div class="d-flex justify-content-between">
          <div>
            <div class="text-muted small">Cash At Hand (Latest Today)</div>
            <div class="fs-5 fw-bold"><?php echo nf($cash_latest['cash_at_hand']); ?> <?php echo h($currency); ?></div>
          </div>
          <div class="text-end">
            <div class="text-muted small">Declared At</div>
            <div><?php echo h($cash_latest['declared_at'] ?? '-'); ?></div>
          </div>
        </div>
        <div class="mt-2 text-muted small">
          If cash was banked, declare banking so admin sees transparent finance.
        </div>
      </div>
    </div>
  </div>

  <div class="col-12 col-md-6">
    <div class="card shadow-sm">
      <div class="card-body">
        <div class="text-muted small">My Receipts (Today)</div>
        <div class="fs-5 fw-bold"><?php echo nf($my_receipts_today['total']); ?> <?php echo h($currency); ?></div>
        <div class="text-muted small"><?php echo (int)$my_receipts_today['cnt']; ?> receipt(s) created by you</div>
      </div>
    </div>
  </div>
</div>

<div class="row g-3 mt-1">

  <div class="col-12 col-lg-7">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
        <span>Recent Sauna Receipts</span>
        <a class="btn btn-sm btn-outline-secondary" href="<?php echo $base; ?>/admin/receipts.php">Open all</a>
      </div>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <thead>
            <tr>
              <th>Date/Time</th>
              <th>Receipt #</th>
              <th>Customer</th>
              <th class="text-end">Amount</th>
              <th class="text-end">Open</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$recent_receipts): ?>
              <tr><td colspan="5" class="text-muted p-3">No receipts yet.</td></tr>
            <?php else: foreach ($recent_receipts as $r): ?>
              <tr>
                <td class="text-muted small"><?php echo h($r['created_at'] ?? ''); ?></td>
                <td><?php echo h($r['receipt_no'] ?? '-'); ?></td>
                <td><?php echo h($r['customer_name'] ?: 'Walk-in'); ?></td>
                <td class="text-end"><?php echo nf($r['amount_paid'] ?? 0); ?></td>
                <td class="text-end">
                  <a class="btn btn-sm btn-outline-primary"
                     href="<?php echo $base; ?>/reception/receipt_view.php?id=<?php echo (int)$r['id']; ?>">
                    View
                  </a>
                </td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
      <div class="card-body border-top">
        <form class="row g-2" method="get" action="<?php echo $base; ?>/reception/receipt_view.php">
          <div class="col-12 col-md-8">
            <input name="barcode" class="form-control" placeholder="Scan / type barcode value then Enter">
          </div>
          <div class="col-12 col-md-4 d-grid">
            <button class="btn btn-outline-primary">Find by Barcode</button>
          </div>
          <div class="col-12">
            <div class="text-muted small">Tip: click inside the field, scan barcode, press Enter.</div>
          </div>
        </form>
      </div>
    </div>
  </div>

  <div class="col-12 col-lg-5">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
        <span>Recent Product Sales</span>
        <a class="btn btn-sm btn-outline-secondary" href="<?php echo $base; ?>/reception/sales_list.php">Open all</a>
      </div>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <thead>
            <tr>
              <th>Date/Time</th>
              <th>Sale #</th>
              <th class="text-end">Total</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$recent_sales): ?>
              <tr><td colspan="3" class="text-muted p-3">No sales yet.</td></tr>
            <?php else: foreach ($recent_sales as $s): ?>
              <tr>
                <td class="text-muted small"><?php echo h($s['created_at'] ?? ''); ?></td>
                <td><?php echo h($s['sale_no'] ?? ('SALE-' . (int)$s['id'])); ?></td>
                <td class="text-end"><?php echo nf($s['total_amount'] ?? 0); ?></td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
      <div class="card-body border-top">
        <div class="d-grid gap-2">
          <a class="btn btn-outline-primary" href="<?php echo $base; ?>/reception/new_sale.php">Make a Sale</a>
          <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/reception/banking_view.php">Declare Banking</a>
        </div>
      </div>
    </div>
  </div>

</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
