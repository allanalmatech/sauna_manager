<?php
// reception/receipt_view.php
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

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function nf($n): string { return number_format((float)$n, 0); }

// ---------- Find by ID or Barcode ----------
$id = (int)($_GET['id'] ?? 0);
$barcode = trim((string)($_GET['barcode'] ?? ''));

$receipt = null;

if ($barcode !== '') {
    $st = $mysqli->prepare("
        SELECT
            r.id, r.receipt_no, r.barcode_value,
            r.customer_name, r.customer_phone,
            r.valuables_note,
            r.payment_method,
            r.service_id, r.service_price,
            r.amount_paid,
            r.created_at,
            s.name AS service_name,
            u.full_name AS created_by_name
        FROM receipts r
        LEFT JOIN services s ON s.id = r.service_id
        LEFT JOIN users u ON u.id = r.created_by
        WHERE r.barcode_value = ?
        ORDER BY r.id DESC
        LIMIT 1
    ");
    $st->bind_param('s', $barcode);
    $st->execute();
    $rs = $st->get_result();
    $receipt = $rs ? $rs->fetch_assoc() : null;
    $st->close();
} elseif ($id > 0) {
    $st = $mysqli->prepare("
        SELECT
            r.id, r.receipt_no, r.barcode_value,
            r.customer_name, r.customer_phone,
            r.valuables_note,
            r.payment_method,
            r.service_id, r.service_price,
            r.amount_paid,
            r.created_at,
            s.name AS service_name,
            u.full_name AS created_by_name
        FROM receipts r
        LEFT JOIN services s ON s.id = r.service_id
        LEFT JOIN users u ON u.id = r.created_by
        WHERE r.id = ?
        LIMIT 1
    ");
    $st->bind_param('i', $id);
    $st->execute();
    $rs = $st->get_result();
    $receipt = $rs ? $rs->fetch_assoc() : null;
    $st->close();
}

// ---------- Page ----------
$page_title = "Receipt View";
require_once __DIR__ . '/../includes/header.php';
if (($_SESSION['role'] ?? '') === 'admin') {
    require_once __DIR__ . '/../includes/sidebar_admin.php';
} else {
    require_once __DIR__ . '/../includes/sidebar_reception.php';
}
?>

<style>
/* Receipt layout (screen) */
.receipt-paper{
  max-width:420px;
  margin:0 auto;
  background:#fff;
  border:1px dashed #cfd4da;
  border-radius:10px;
}
.receipt-inner{ padding:16px 16px 10px 16px; }
.receipt-title{ font-size:18px; font-weight:800; text-align:center; }
.receipt-sub{ text-align:center; font-size:12px; color:#6c757d; }
.receipt-row{
  display:flex;
  justify-content:space-between;
  gap:12px;
  font-size:13px;
  margin-bottom:6px;
}
.receipt-row .k{ color:#6c757d; }
.receipt-hr{ border-top:1px dashed #cfd4da; margin:10px 0; }
.barcode-wrap{ text-align:center; padding:10px 0 0; }

.barcode-text{
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size:14px;
  font-weight:700;
  letter-spacing:1px;
  text-align:center;
}

/* Critical: keep QR sharp */
.barcode-wrap img{
  image-rendering: pixelated;
  image-rendering: crisp-edges;
}


/* PRINT (ONLY ONE PRINT BLOCK - DO NOT DUPLICATE) */
@media print {

  /* Hide everything */
  body *{ visibility:hidden !important; }

  /* Show only receipt */
  .receipt-paper, .receipt-paper *{ visibility:visible !important; }

  /* Thermal size + auto height */
  @page{ size:80mm auto; margin:0; }

  html, body{
    width:80mm;
    height:auto !important;
    margin:0 !important;
    padding:0 !important;
    background:#fff !important;
    overflow:hidden !important; /* helps cutter stop at end */
  }

  /* Place receipt at top-left and remove decoration */
  .receipt-paper{
    position:absolute !important;
    left:0 !important;
    top:0 !important;

    width:80mm !important;
    max-width:80mm !important;

    margin:0 !important;
    padding:0 !important;

    border:none !important;
    border-radius:0 !important;
    box-shadow:none !important;

    page-break-inside:avoid !important;
    page-break-after:avoid !important;
  }

  /* Kill layout leftovers */
  header, footer, nav, aside,
  .sidebar, .navbar, .app-header,
  .app-sidebar, .no-print{
    display:none !important;
  }
}
</style>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3 no-print">
  <div>
    <h4 class="mb-0">Receipt</h4>
    <small class="text-muted">Scan barcode to fetch customer valuables quickly.</small>
  </div>
  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/reception/dashboard.php">Back</a>
    <button class="btn btn-primary" onclick="window.print()">Print</button>

    <?php
    // Customize button text/style if you want
    $drawer_btn_text  = '💵 Open Cash Drawer';
    $drawer_btn_class = 'btn btn-warning';
    require __DIR__ . '/../includes/cash_drawer_widget.php';
  ?>
  </div>
</div>


<div class="card shadow-sm mb-3 no-print">
  <div class="card-body">
    <form class="row g-2" method="get">
      <div class="col-12 col-md-8">
        <label class="form-label">Scan / Enter Barcode</label>
        <input id="barcodeInput" name="barcode" class="form-control"
               placeholder="Scan barcode value here..." value="<?php echo h($barcode); ?>">
        <div class="form-text">Click in the field, scan barcode, press Enter.</div>
      </div>
      <div class="col-12 col-md-4 d-grid">
        <button class="btn btn-outline-primary mt-md-4">Find Receipt</button>
      </div>
    </form>
  </div>
</div>

<?php if (!$receipt): ?>
  <div class="alert alert-warning">
    Receipt not found. Try scanning again or open from the list.
  </div>

  </main></div>
  <?php require_once __DIR__ . '/../includes/footer.php'; ?>
  <script>
    const el = document.getElementById('barcodeInput');
    if (el) el.focus();
  </script>
  <?php exit; ?>
<?php endif; ?>

<div class="receipt-paper shadow-sm">
  <div class="receipt-inner">
    <div class="receipt-title">SAUNA RECEIPT</div>
    <div class="receipt-sub">
      Sauna Manager • <?php echo h(date('Y-m-d H:i', strtotime((string)$receipt['created_at']))); ?>
    </div>

    <div class="receipt-hr"></div>

    <div class="receipt-row">
      <div class="k">Receipt #</div>
      <div class="fw-semibold"><?php echo h($receipt['receipt_no']); ?></div>
    </div>

    <div class="receipt-row">
      <div class="k">Service</div>
      <div><?php echo h($receipt['service_name'] ?? '—'); ?></div>
    </div>

    <div class="receipt-row">
      <div class="k">Service Price</div>
      <div><?php echo nf($receipt['service_price']); ?> <?php echo h($currency); ?></div>
    </div>

    <div class="receipt-row">
      <div class="k">Amount Paid</div>
      <div class="fw-bold"><?php echo nf($receipt['amount_paid']); ?> <?php echo h($currency); ?></div>
    </div>

    <div class="receipt-row">
      <div class="k">Payment</div>
      <div><?php echo h(strtoupper((string)$receipt['payment_method'])); ?></div>
    </div>

    <div class="receipt-hr"></div>

    <div class="receipt-row">
      <div class="k">Customer</div>
      <div><?php echo h(($receipt['customer_name'] ?? '') !== '' ? $receipt['customer_name'] : 'Walk-in'); ?></div>
    </div>

    <div class="receipt-row">
      <div class="k">Phone</div>
      <div><?php echo h(($receipt['customer_phone'] ?? '') !== '' ? $receipt['customer_phone'] : '—'); ?></div>
    </div>

    <div class="receipt-hr"></div>

    <div class="k small mb-1">Valuables left at counter</div>
    <div class="border rounded p-2" style="font-size:13px;">
      <?php echo nl2br(h(($receipt['valuables_note'] ?? '') !== '' ? $receipt['valuables_note'] : '—')); ?>
    </div>

    <div class="receipt-hr"></div>

    <div class="receipt-row">
      <div class="k">Captured By</div>
      <div><?php echo h($receipt['created_by_name'] ?? '—'); ?></div>
    </div>

   <div class="barcode-wrap">
  <img
    id="barcodeImg"
    src="<?php echo $base; ?>/reception/barcode.php?text=<?php echo urlencode((string)$receipt['barcode_value']); ?>"
    alt="Barcode"
    style="height:70px; width:auto; max-width:100%;"
  >

  <!-- Fallback text if barcode image fails -->
  <div id="barcodeFallback" class="barcode-text mt-1" style="display:none;">
    <?php echo h($receipt['barcode_value']); ?>
  </div>
</div>


    <div class="receipt-hr"></div>
    <div class="receipt-sub">
      Keep this receipt safe. Present it to collect valuables.
    </div>
  </div>
</div>

<script>
(function () {
  const barcodeInput = document.getElementById('barcodeInput');
  if (barcodeInput) barcodeInput.focus();
})();

(function () {
  const img = document.getElementById('barcodeImg');
  const fallback = document.getElementById('barcodeFallback');
  if (!img || !fallback) return;

  img.onerror = function () {
    img.style.display = 'none';
    fallback.style.display = 'block';
  };

  if (!img.src) {
    img.style.display = 'none';
    fallback.style.display = 'block';
  }
})();
</script>

</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
