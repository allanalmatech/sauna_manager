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
     WHERE COALESCE(approval_status,'Approved') <> 'Rejected'
       AND created_at BETWEEN ? AND ?",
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

$sauna_cash_today = safe_row(
    $mysqli,
    "SELECT COALESCE(SUM(amount_paid),0) AS total
     FROM receipts
     WHERE COALESCE(approval_status,'Approved') <> 'Rejected'
       AND LOWER(TRIM(payment_method))='cash'
       AND created_at BETWEEN ? AND ?",
    "ss",
    [$fromDT, $toDT],
    ['total' => 0]
);

$sales_cash_today = safe_row(
    $mysqli,
    "SELECT COALESCE(SUM(total_amount),0) AS total
     FROM sales
     WHERE LOWER(TRIM(payment_method))='cash'
       AND created_at BETWEEN ? AND ?",
    "ss",
    [$fromDT, $toDT],
    ['total' => 0]
);

$expenses_total_today = safe_row(
    $mysqli,
    "SELECT COALESCE(SUM(amount),0) AS total
     FROM expenses
     WHERE expense_date BETWEEN ? AND ?",
    "ss",
    [$fromDT, $toDT],
    ['total' => 0]
);

$expenses_cash_today = safe_row(
    $mysqli,
    "SELECT COALESCE(SUM(amount),0) AS total
     FROM expenses
     WHERE LOWER(TRIM(payment_method))='cash'
       AND expense_date BETWEEN ? AND ?",
    "ss",
    [$fromDT, $toDT],
    ['total' => 0]
);

// Banking totals (today) - table name used in our banking flow: banking_declarations
$bankedField = has_col($mysqli, 'banking_declarations', 'amount_banked')
    ? 'amount_banked'
    : (has_col($mysqli, 'banking_declarations', 'banked_amount') ? 'banked_amount' : '0');

$banked_today = safe_row(
    $mysqli,
    "SELECT COUNT(*) AS cnt,
            COALESCE(SUM(COALESCE({$bankedField},0)),0) AS total
     FROM banking_declarations
     WHERE (declaration_date = ? OR DATE(created_at) = ?)
       AND LOWER(TRIM(COALESCE(status,''))) IN ('approved','locked')",
    "ss",
    [$today, $today],
    ['cnt' => 0, 'total' => 0]
);

// Cash at hand (latest declaration today) across schema variants
$cashCol = has_col($mysqli, 'banking_declarations', 'cash_at_hand') ? 'cash_at_hand' : 'cash_at_hand_after';
$timeCol = has_col($mysqli, 'banking_declarations', 'declared_at') ? 'declared_at' : 'created_at';

$cash_latest = safe_row(
    $mysqli,
    "SELECT {$cashCol} AS cash_at_hand, {$timeCol} AS declared_at
     FROM banking_declarations
     WHERE declaration_date=?
       AND LOWER(TRIM(COALESCE(status,''))) IN ('approved','locked')
     ORDER BY {$timeCol} DESC, id DESC
     LIMIT 1",
    "s",
    [$today],
    ['cash_at_hand' => 0, 'declared_at' => null]
);

$provisional_cash_at_hand =
    (float)$gross_today -
    (float)($expenses_total_today['total'] ?? 0) -
    (float)($banked_today['total'] ?? 0);

$cash_latest['cash_at_hand'] = $provisional_cash_at_hand;
$cash_latest['declared_at'] = date('Y-m-d H:i:s');

function has_col(mysqli $db, string $table, string $column): bool {
    try {
        $tbl = $db->real_escape_string($table);
        $col = $db->real_escape_string($column);
        $rs = $db->query("SHOW COLUMNS FROM `{$tbl}` LIKE '{$col}'");
        return $rs ? ($rs->num_rows > 0) : false;
    } catch (Throwable $e) {
        return false;
    }
}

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

$my_sales_today = safe_row(
    $mysqli,
    "SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amount),0) AS total
     FROM sales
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

$barcode_recent = safe_rows(
    $mysqli,
    "SELECT DISTINCT barcode_value
     FROM receipts
     WHERE barcode_value IS NOT NULL
       AND barcode_value <> ''
     ORDER BY id DESC
     LIMIT 300"
);

$page_title = "Reception Dashboard";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_reception.php';
?>

<style>
  .rx-shell {
    background:
      radial-gradient(900px 380px at 8% -8%, rgba(21, 101, 192, .12), transparent 55%),
      radial-gradient(900px 360px at 102% 110%, rgba(46, 125, 50, .11), transparent 55%);
    padding: 8px;
    border-radius: 16px;
  }
  .rx-shell .card {
    border: 1px solid rgba(16, 42, 67, .08);
    border-radius: 14px;
    overflow: hidden;
  }
  .rx-shell .card-header {
    background: linear-gradient(180deg, #f9fcff 0%, #f2f8ff 100%);
    border-bottom: 1px solid rgba(16, 42, 67, .08);
  }
  .rx-shell h4 {
    font-family: "Palatino Linotype", "Book Antiqua", serif;
    letter-spacing: .01em;
  }
</style>

<div class="rx-shell">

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
            <div class="text-muted small">As at</div>
            <div><?php echo h($cash_latest['declared_at'] ?? '-'); ?></div>
          </div>
        </div>
        <div class="mt-2 text-muted small">
          Formula: Gross collected − Expenses − Banked.
        </div>
        <div class="small mt-1">
          Gross: <b><?php echo nf($gross_today); ?></b>
          • Expenses: <b><?php echo nf($expenses_total_today['total']); ?></b>
          • Banked: <b><?php echo nf($banked_today['total']); ?></b>
        </div>
      </div>
    </div>
  </div>

  <div class="col-12 col-md-6">
    <div class="card shadow-sm">
      <div class="card-body">
        <div class="text-muted small">My Receipts + Sales (Today)</div>
        <div class="fs-5 fw-bold"><?php echo nf((float)$my_receipts_today['total'] + (float)$my_sales_today['total']); ?> <?php echo h($currency); ?></div>
        <div class="text-muted small">
          <?php echo (int)$my_receipts_today['cnt']; ?> sauna receipt(s) +
          <?php echo (int)$my_sales_today['cnt']; ?> drink/item sale receipt(s)
        </div>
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
              <th>#</th>
              <th>Receipt #</th>
              <th>Customer</th>
              <th class="text-end">Amount</th>
              <th class="text-end">Open</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$recent_receipts): ?>
              <tr><td colspan="5" class="text-muted p-3">No receipts yet.</td></tr>
            <?php else: $i=1; foreach ($recent_receipts as $r): ?>
              <tr>
                <td class="text-muted small"><?php echo $i++; ?></td>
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
            <div class="position-relative">
              <input id="barcodeSearchInput" name="barcode" class="form-control" autocomplete="off" placeholder="Scan / type barcode value then Enter">
              <div id="barcodeHints" class="list-group position-absolute w-100 shadow-sm" style="z-index:1050; display:none; max-height:200px; overflow:auto;"></div>
            </div>
          </div>
          <div class="col-12 col-md-4 d-grid">
            <button class="btn btn-outline-primary">Find by Barcode</button>
          </div>
          <div class="col-12">
            <div class="text-muted small">Tip: type the last 4 barcode characters to see suggestions.</div>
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
              <th>Sale #</th>
              <th class="text-end">Total</th>
              <th class="text-end">View</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$recent_sales): ?>
              <tr><td colspan="3" class="text-muted p-3">No sales yet.</td></tr>
            <?php else: foreach ($recent_sales as $s): ?>
              <tr>
                <td><?php echo h($s['sale_no'] ?? ('SALE-' . (int)$s['id'])); ?></td>
                <td class="text-end"><?php echo nf($s['total_amount'] ?? 0); ?></td>
                <td class="text-end">
                  <a class="btn btn-sm btn-outline-primary" href="<?php echo $base; ?>/reception/sale_view.php?id=<?php echo (int)$s['id']; ?>" title="View sale receipt" aria-label="View sale receipt">👁</a>
                </td>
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

</div>

<script>
(function () {
  var BARCODES = <?php
    $b = [];
    foreach ($barcode_recent as $x) {
      $v = trim((string)($x['barcode_value'] ?? ''));
      if ($v !== '') $b[] = $v;
    }
    echo json_encode(array_values(array_unique($b)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  ?>;

  var input = document.getElementById('barcodeSearchInput');
  var hints = document.getElementById('barcodeHints');
  if (!input || !hints || !Array.isArray(BARCODES)) return;

  function esc(s) {
    return String(s)
      .replaceAll('&', '&amp;')
      .replaceAll('<', '&lt;')
      .replaceAll('>', '&gt;')
      .replaceAll('"', '&quot;')
      .replaceAll("'", '&#039;');
  }

  function renderHints(q) {
    q = String(q || '').trim().toLowerCase();
    if (!q) {
      hints.style.display = 'none';
      hints.innerHTML = '';
      return;
    }

    var list = BARCODES
      .filter(function (v) { return String(v).toLowerCase().endsWith(q); })
      .slice(0, 8);

    if (!list.length) {
      hints.style.display = 'none';
      hints.innerHTML = '';
      return;
    }

    hints.innerHTML = list.map(function (v) {
      var last4 = v.slice(-4);
      return '<button type="button" class="list-group-item list-group-item-action" data-barcode="' + esc(v) + '">' +
        esc(v) + ' <span class="text-muted small">(ends: ' + esc(last4) + ')</span></button>';
    }).join('');
    hints.style.display = 'block';
  }

  input.addEventListener('input', function () {
    renderHints(input.value);
  });

  hints.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-barcode]');
    if (!btn) return;
    input.value = btn.getAttribute('data-barcode') || '';
    hints.style.display = 'none';
    input.focus();
  });

  document.addEventListener('click', function (e) {
    if (e.target === input || hints.contains(e.target)) return;
    hints.style.display = 'none';
  });
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
