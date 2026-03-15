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
$is_admin = (($_SESSION['role'] ?? '') === 'admin');

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function nf($n): string { return number_format((float)$n, 0); }

// ---------- Inputs ----------
$id      = (int)($_GET['id'] ?? 0);          // optional
$barcode = trim((string)($_GET['barcode'] ?? ''));
$type    = strtolower(trim((string)($_GET['type'] ?? 'auto'))); // auto | sauna | sale

// Result containers
$foundType = ''; // 'sauna' | 'sale'
$receipt   = null;
$sale      = null;
$items     = [];

// ---------- 1) Find SAUNA receipt ----------
function find_sauna_by_barcode(mysqli $mysqli, string $barcode, bool $isAdmin): ?array {
    $sql = "
        SELECT
            r.id, r.receipt_no, r.barcode_value,
            r.customer_name, r.customer_phone,
            r.valuables_note,
            r.payment_method,
            COALESCE(r.approval_status,'Approved') AS approval_status,
            r.service_id, r.service_price,
            r.amount_paid,
            r.created_at,
            s.name AS service_name,
            u.full_name AS created_by_name
        FROM receipts r
        LEFT JOIN services s ON s.id = r.service_id
        LEFT JOIN users u ON u.id = r.created_by
        WHERE r.barcode_value = ?
    ";
    if (!$isAdmin) {
        $sql .= " AND COALESCE(r.approval_status,'Approved') = 'Approved' ";
    }
    $sql .= "
        ORDER BY r.id DESC
        LIMIT 1
    ";
    $st = $mysqli->prepare($sql);
    $st->bind_param('s', $barcode);
    $st->execute();
    $rs = $st->get_result();
    $row = $rs ? $rs->fetch_assoc() : null;
    $st->close();
    return $row ?: null;
}

function find_sauna_by_id(mysqli $mysqli, int $id, bool $isAdmin): ?array {
    $sql = "
        SELECT
            r.id, r.receipt_no, r.barcode_value,
            r.customer_name, r.customer_phone,
            r.valuables_note,
            r.payment_method,
            COALESCE(r.approval_status,'Approved') AS approval_status,
            r.service_id, r.service_price,
            r.amount_paid,
            r.created_at,
            s.name AS service_name,
            u.full_name AS created_by_name
        FROM receipts r
        LEFT JOIN services s ON s.id = r.service_id
        LEFT JOIN users u ON u.id = r.created_by
        WHERE r.id = ?
    ";
    if (!$isAdmin) {
        $sql .= " AND COALESCE(r.approval_status,'Approved') = 'Approved' ";
    }
    $sql .= "
        LIMIT 1
    ";
    $st = $mysqli->prepare($sql);
    $st->bind_param('i', $id);
    $st->execute();
    $rs = $st->get_result();
    $row = $rs ? $rs->fetch_assoc() : null;
    $st->close();
    return $row ?: null;
}

// ---------- 2) Find POS Sale ----------
function find_sale_by_barcode_or_sale_no(mysqli $mysqli, string $barcode): ?array {
    // We treat scanned value as sale_no (best) OR a stored barcode_value if you add it later
    $st = $mysqli->prepare("
        SELECT
            s.id, s.sale_no, s.total_amount, s.payment_method, s.created_at,
            u.full_name AS created_by_name
        FROM sales s
        LEFT JOIN users u ON u.id = s.created_by
        WHERE s.sale_no = ?
        ORDER BY s.id DESC
        LIMIT 1
    ");
    $st->bind_param('s', $barcode);
    $st->execute();
    $rs = $st->get_result();
    $row = $rs ? $rs->fetch_assoc() : null;
    $st->close();
    return $row ?: null;
}

function find_sale_by_id(mysqli $mysqli, int $id): ?array {
    $st = $mysqli->prepare("
        SELECT
            s.id, s.sale_no, s.total_amount, s.payment_method, s.created_at,
            u.full_name AS created_by_name
        FROM sales s
        LEFT JOIN users u ON u.id = s.created_by
        WHERE s.id = ?
        LIMIT 1
    ");
    $st->bind_param('i', $id);
    $st->execute();
    $rs = $st->get_result();
    $row = $rs ? $rs->fetch_assoc() : null;
    $st->close();
    return $row ?: null;
}

function load_sale_items(mysqli $mysqli, int $saleId): array {
    $st = $mysqli->prepare("
        SELECT
            si.product_id,
            si.quantity,
            si.unit_price,
            si.line_total,
            p.name AS product_name,
            p.sku AS sku
        FROM sale_items si
        LEFT JOIN products p ON p.id = si.product_id
        WHERE si.sale_id = ?
        ORDER BY si.id ASC
    ");
    $st->bind_param('i', $saleId);
    $st->execute();
    $rs = $st->get_result();
    $items = [];
    if ($rs) while ($r = $rs->fetch_assoc()) $items[] = $r;
    $st->close();
    return $items;
}

// ---------- Lookup logic ----------
if ($barcode !== '') {
    if ($type === 'sauna') {
        $receipt = find_sauna_by_barcode($mysqli, $barcode, $is_admin);
        if ($receipt) $foundType = 'sauna';
    } elseif ($type === 'sale') {
        $sale = find_sale_by_barcode_or_sale_no($mysqli, $barcode);
        if ($sale) {
            $items = load_sale_items($mysqli, (int)$sale['id']);
            $foundType = 'sale';
        }
    } else { // auto
        $receipt = find_sauna_by_barcode($mysqli, $barcode, $is_admin);
        if ($receipt) {
            $foundType = 'sauna';
        } else {
            $sale = find_sale_by_barcode_or_sale_no($mysqli, $barcode);
            if ($sale) {
                $items = load_sale_items($mysqli, (int)$sale['id']);
                $foundType = 'sale';
            }
        }
    }
} elseif ($id > 0) {
    // If id is provided, try based on type (default auto => sauna first)
    if ($type === 'sale') {
        $sale = find_sale_by_id($mysqli, $id);
        if ($sale) {
            $items = load_sale_items($mysqli, (int)$sale['id']);
            $foundType = 'sale';
        }
    } elseif ($type === 'sauna') {
        $receipt = find_sauna_by_id($mysqli, $id, $is_admin);
        if ($receipt) $foundType = 'sauna';
    } else {
        $receipt = find_sauna_by_id($mysqli, $id, $is_admin);
        if ($receipt) {
            $foundType = 'sauna';
        } else {
            $sale = find_sale_by_id($mysqli, $id);
            if ($sale) {
                $items = load_sale_items($mysqli, (int)$sale['id']);
                $foundType = 'sale';
            }
        }
    }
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
.receipt-paper{max-width:420px;margin:0 auto;background:#fff;border:1px dashed #cfd4da;border-radius:10px;}
.receipt-inner{padding:16px 16px 10px 16px;}
.receipt-title{font-size:18px;font-weight:800;text-align:center;}
.receipt-sub{text-align:center;font-size:12px;color:#6c757d;}
.receipt-row{display:flex;justify-content:space-between;gap:12px;font-size:13px;margin-bottom:6px;}
.receipt-row .k{color:#6c757d;}
.receipt-hr{border-top:1px dashed #cfd4da;margin:10px 0;}
.barcode-wrap{text-align:center;padding:10px 0 0;}
.barcode-wrap img{image-rendering:pixelated;image-rendering:crisp-edges;}
.mono{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;}
@media print{
  body *{visibility:hidden!important;}
  .receipt-paper,.receipt-paper *{visibility:visible!important;}
  @page{size:80mm auto;margin:0;}
  html,body{width:80mm;height:auto!important;margin:0!important;padding:0!important;background:#fff!important;overflow:hidden!important;}
  .receipt-paper{position:absolute!important;left:0!important;top:0!important;width:80mm!important;max-width:80mm!important;margin:0!important;padding:0!important;border:none!important;border-radius:0!important;box-shadow:none!important;page-break-inside:avoid!important;page-break-after:avoid!important;}
  header,footer,nav,aside,.sidebar,.navbar,.app-header,.app-sidebar,.no-print{display:none!important;}
}
</style>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3 no-print">
  <div>
    <h4 class="mb-0">Receipt / Sale Lookup</h4>
    <small class="text-muted">Scan barcode to fetch Sauna receipt or POS sale.</small>
  </div>
  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/reception/dashboard.php">Back</a>
    <button class="btn btn-primary" onclick="window.print()">Print</button>

    <?php
      $drawer_btn_text  = '💵 Open Cash Drawer';
      $drawer_btn_class = 'btn btn-warning';
      require __DIR__ . '/../includes/cash_drawer_widget.php';
    ?>
  </div>
</div>

<div class="card shadow-sm mb-3 no-print">
  <div class="card-body">
    <form class="row g-2" method="get" autocomplete="off">
      <div class="col-12 col-md-6">
        <label class="form-label">Scan / Enter Code</label>
        <input id="barcodeInput" name="barcode" class="form-control"
               placeholder="Scan code here..." value="<?php echo h($barcode); ?>">
        <div class="form-text">Click in the field, scan, press Enter.</div>
      </div>

      <div class="col-12 col-md-3">
        <label class="form-label">Type</label>
        <select name="type" class="form-select">
          <option value="auto"  <?php echo $type==='auto'?'selected':''; ?>>Auto (Sauna → POS)</option>
          <option value="sauna" <?php echo $type==='sauna'?'selected':''; ?>>Sauna Receipt</option>
          <option value="sale"  <?php echo $type==='sale'?'selected':''; ?>>POS Sale</option>
        </select>
      </div>

      <div class="col-12 col-md-3 d-grid">
        <button class="btn btn-outline-primary mt-md-4">Find</button>
      </div>
    </form>
  </div>
</div>

<?php if ($foundType === ''): ?>
  <div class="alert alert-warning">Not found. Try scanning again.</div>

  </main></div>
  <?php require_once __DIR__ . '/../includes/footer.php'; ?>
  <script>
    const el = document.getElementById('barcodeInput');
    if (el) el.focus();
  </script>
  <?php exit; ?>
<?php endif; ?>


<?php if ($foundType === 'sauna' && $receipt): ?>
  <!-- ================= SAUNA RECEIPT ================= -->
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

      <div class="receipt-row">
        <div class="k">Status</div>
        <div><?php echo h($receipt['approval_status'] ?? 'Approved'); ?></div>
      </div>

      <div class="barcode-wrap">
        <img
          id="barcodeImg"
          src="<?php echo $base; ?>/reception/barcode.php?text=<?php echo urlencode((string)$receipt['barcode_value']); ?>"
          alt="Barcode"
          style="height:70px; width:auto; max-width:100%;"
        >
        <div id="barcodeFallback" class="mono mt-1" style="display:none;font-weight:700;letter-spacing:1px;">
          <?php echo h($receipt['barcode_value']); ?>
        </div>
      </div>

      <div class="receipt-hr"></div>
      <div class="receipt-sub">Keep this receipt safe. Present it to collect valuables.</div>
    </div>
  </div>

<?php endif; ?>


<?php if ($foundType === 'sale' && $sale): ?>
  <!-- ================= POS SALE RECEIPT ================= -->
  <?php $barcodeText = (string)($sale['sale_no'] ?? ('SALE-' . (int)$sale['id'])); ?>

  <div class="receipt-paper shadow-sm">
    <div class="receipt-inner">
      <div class="receipt-title">SAUNA POS RECEIPT</div>
      <div class="receipt-sub">
        <span class="mono"><?php echo h($barcodeText); ?></span><br>
        <?php echo h(date('Y-m-d H:i', strtotime((string)$sale['created_at']))); ?>
      </div>

      <div class="receipt-hr"></div>

      <div class="receipt-row">
        <div class="k">Payment</div>
        <div><?php echo h(strtoupper((string)$sale['payment_method'])); ?></div>
      </div>

      <div class="receipt-row">
        <div class="k">Cashier</div>
        <div><?php echo h($sale['created_by_name'] ?? '—'); ?></div>
      </div>

      <div class="receipt-hr"></div>

      <div class="receipt-row">
        <div class="k fw-semibold">Item</div>
        <div class="k fw-semibold">Total</div>
      </div>

      <?php if (!$items): ?>
        <div class="text-muted small">No sale items found.</div>
      <?php else: ?>
        <?php foreach ($items as $it): ?>
          <div class="receipt-row">
            <div style="max-width:260px;">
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

      <div class="receipt-hr"></div>

      <div class="receipt-row">
        <div class="k">Subtotal</div>
        <div class="fw-bold"><?php echo nf($sale['total_amount']); ?> <?php echo h($currency); ?></div>
      </div>

      <div class="barcode-wrap">
        <img
          id="saleBarcodeImg"
          src="<?php echo $base; ?>/reception/barcode.php?text=<?php echo urlencode($barcodeText); ?>"
          alt="Barcode"
          style="height:55px; width:auto; max-width:100%;"
        >
        <div id="saleBarcodeFallback" class="mono mt-1" style="display:none;font-weight:700;letter-spacing:1px;">
          <?php echo h($barcodeText); ?>
        </div>
      </div>

      <div class="receipt-hr"></div>
      <div class="receipt-sub">Keep this receipt for reference.</div>
    </div>
  </div>

<?php endif; ?>


<script>
(function () {
  const barcodeInput = document.getElementById('barcodeInput');
  if (barcodeInput) barcodeInput.focus();
})();

(function () {
  const img1 = document.getElementById('barcodeImg');
  const fb1  = document.getElementById('barcodeFallback');
  if (img1 && fb1) {
    img1.onerror = function(){ img1.style.display='none'; fb1.style.display='block'; };
  }

  const img2 = document.getElementById('saleBarcodeImg');
  const fb2  = document.getElementById('saleBarcodeFallback');
  if (img2 && fb2) {
    img2.onerror = function(){ img2.style.display='none'; fb2.style.display='block'; };
  }
})();
</script>

</main>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
