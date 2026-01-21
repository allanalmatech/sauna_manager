<?php
// reception/sale_view.php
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

$sale_id = (int)($_GET['id'] ?? 0);
if ($sale_id <= 0) {
    header("Location: {$base}/reception/dashboard.php");
    exit;
}

// --------- Fetch sale master ---------
$st = $mysqli->prepare("
    SELECT
        s.id, s.sale_no, s.total_amount, s.total_cost, s.payment_method, s.created_at,
        u.full_name AS created_by_name
    FROM sales s
    LEFT JOIN users u ON u.id = s.created_by
    WHERE s.id = ?
    LIMIT 1
");
$st->bind_param('i', $sale_id);
$st->execute();
$rs = $st->get_result();
$sale = $rs ? $rs->fetch_assoc() : null;
$st->close();

if (!$sale) {
    // show page but with warning
    $sale = null;
}

// --------- Fetch sale items (FK join to products for display) ---------
$items = [];
$st2 = $mysqli->prepare("
    SELECT
        si.id,
        si.product_id,
        si.quantity,
        si.unit_price,
        si.line_total,
        p.name AS product_name,
        p.sku  AS sku
    FROM sale_items si
    LEFT JOIN products p ON p.id = si.product_id
    WHERE si.sale_id = ?
    ORDER BY si.id ASC
");
$st2->bind_param('i', $sale_id);
$st2->execute();
$rs2 = $st2->get_result();
if ($rs2) while ($r = $rs2->fetch_assoc()) $items[] = $r;
$st2->close();

// --------- Page ---------
$page_title = "Sale View";
require_once __DIR__ . '/../includes/header.php';
if (($_SESSION['role'] ?? '') === 'admin') {
    require_once __DIR__ . '/../includes/sidebar_admin.php';
} else {
    require_once __DIR__ . '/../includes/sidebar_reception.php';
}
?>

<style>
/* Printable POS receipt */
.pos-paper {
  max-width: 420px;
  margin: 0 auto;
  background: #fff;
  border: 1px dashed #cfd4da;
  border-radius: 10px;
}
.pos-inner { padding: 16px 16px 10px 16px; }
.pos-title { font-size: 18px; font-weight: 800; text-align: center; }
.pos-sub { text-align: center; font-size: 12px; color: #6c757d; }
.pos-hr { border-top: 1px dashed #cfd4da; margin: 10px 0; }
.pos-row { display:flex; justify-content:space-between; gap:12px; font-size:13px; margin-bottom:6px; }
.pos-row .k { color:#6c757d; }
.mono { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace; }

@media print {

  /* Hide EVERYTHING */
  body * {
    visibility: hidden !important;
  }

  /* Show ONLY the receipt */
  .pos-paper,
  .pos-paper * {
    visibility: visible !important;
  }

  /* Thermal paper settings */
  @page {
    size: 80mm auto;
    margin: 0;
  }

  html, body {
    width: 80mm;
    height: auto !important;
    margin: 0 !important;
    padding: 0 !important;
    background: #fff !important;
    overflow: hidden !important; /* helps cut exactly at end */
  }

  /* Place receipt at top-left and remove decorations */
  .pos-paper {
    position: absolute !important;
    left: 0 !important;
    top: 0 !important;

    width: 80mm !important;
    max-width: 80mm !important;

    margin: 0 !important;
    padding: 0 !important;

    border: none !important;
    border-radius: 0 !important;
    box-shadow: none !important;
    background: #fff !important;

    page-break-inside: avoid !important;
    page-break-after: avoid !important;
  }

  /* Optional: hard-hide layout containers (in case of weird themes) */
  header, footer, nav, aside,
  .sidebar, .navbar, .app-header, .app-sidebar,
  .no-print {
    display: none !important;
  }
}

.barcode-wrap img{
  image-rendering: crisp-edges;
  image-rendering: pixelated;
}



</style>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3 no-print">
  <div>
    <h4 class="mb-0">POS Sale Receipt</h4>
    <small class="text-muted">Printable sale summary.</small>
  </div>
  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/reception/dashboard.php">Back</a>
    <button class="btn btn-primary" onclick="window.print()">Print</button>
  </div>
</div>

<?php if (!$sale): ?>
  <div class="alert alert-warning">Sale not found.</div>
  </main></div>
  <?php require_once __DIR__ . '/../includes/footer.php'; ?>
  <?php exit; ?>
<?php endif; ?>

<div class="pos-paper shadow-sm">
  <div class="pos-inner">
    <div class="pos-title">SAUNA POS RECEIPT</div>
    <div class="pos-sub">
      <span class="mono"><?php echo h($sale['sale_no']); ?></span><br>
      <?php echo h(date('Y-m-d H:i', strtotime($sale['created_at']))); ?>
    </div>

    <div class="pos-hr"></div>

    <div class="pos-row">
      <div class="k">Payment</div>
      <div><?php echo h(strtoupper((string)$sale['payment_method'])); ?></div>
    </div>

    <div class="pos-row">
      <div class="k">Cashier</div>
      <div><?php echo h($sale['created_by_name'] ?? '—'); ?></div>
    </div>

    <div class="pos-hr"></div>

    <div class="pos-row">
      <div class="k fw-semibold">Item</div>
      <div class="k fw-semibold">Total</div>
    </div>

    <?php if (!$items): ?>
      <div class="text-muted small">No sale items found.</div>
    <?php else: ?>
      <?php foreach ($items as $it): ?>
        <div class="pos-row">
          <div style="max-width: 260px;">
            <div class="fw-semibold"><?php echo h($it['product_name'] ?? ('Product #' . (int)$it['product_id'])); ?></div>
            <div class="text-muted small">
              <?php echo h($it['sku'] ?? ''); ?>
              <?php if (!empty($it['sku'])): ?> • <?php endif; ?>
              <?php echo (int)$it['quantity']; ?> × <?php echo nf($it['unit_price']); ?>
            </div>
          </div>
          <div class="fw-semibold"><?php echo nf($it['line_total']); ?></div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>

    <div class="pos-hr"></div>

    <div class="pos-row">
      <div class="k">Subtotal</div>
      <div class="fw-bold"><?php echo nf($sale['total_amount']); ?> <?php echo h($currency); ?></div>
    </div>

    <div class="pos-row">
      <div class="k">Thank you!</div>
      <div class="mono">#<?php echo (int)$sale['id']; ?></div>
    </div>

    <div class="pos-hr"></div>
    <?php
$barcodeText = (string)($sale['sale_no'] ?? ('SALE-' . (int)$sale['id']));
?>

<div class="pos-hr"></div>

<div class="barcode-wrap" style="text-align:center; padding:10px 0 0;">
  <img
    id="saleBarcodeImg"
    src="<?php echo $base; ?>/reception/barcode.php?text=<?php echo urlencode($barcodeText); ?>"
    alt="Barcode"
    style="height:55px; width:auto; max-width:100%;"
  >

  <div id="saleBarcodeFallback" class="mono mt-1" style="display:none; font-weight:700; letter-spacing:1px;">
    <?php echo h($barcodeText); ?>
  </div>
</div>

<script>
(function () {
  const img = document.getElementById('saleBarcodeImg');
  const fallback = document.getElementById('saleBarcodeFallback');
  if (!img || !fallback) return;

  img.onerror = function () {
    img.style.display = 'none';
    fallback.style.display = 'block';
  };
})();
</script>

    <div class="pos-sub">Keep this receipt for reference.</div>
  </div>
</div>

</main>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
