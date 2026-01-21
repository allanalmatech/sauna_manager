<?php
// reception/receipt_view.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

require_login(); // admin + receptionist can view

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set($APP['timezone'] ?? 'Africa/Kampala');

$base     = rtrim($APP['base_url'] ?? '', '/');
$currency = $APP['currency'] ?? 'UGX';

// ---------- helpers ----------
function h($s): string { return htmlspecialchars((string)$s); }
function nf($n): string { return number_format((float)$n, 0); }

// ---------- input ----------
$id = (int)($_GET['id'] ?? 0);
$barcode = trim($_GET['barcode'] ?? '');

if ($id <= 0 && $barcode === '') {
    http_response_code(400);
    die('Missing receipt id or barcode.');
}

// ---------- find receipt ----------
if ($id > 0) {
    $stmt = $mysqli->prepare("
        SELECT
          r.*,
          s.name AS service_name,
          u.full_name AS created_by_name
        FROM receipts r
        LEFT JOIN services s ON s.id = r.service_id
        LEFT JOIN users u ON u.id = r.created_by
        WHERE r.id = ?
        LIMIT 1
    ");
    $stmt->bind_param('i', $id);
} else {
    $stmt = $mysqli->prepare("
        SELECT
          r.*,
          s.name AS service_name,
          u.full_name AS created_by_name
        FROM receipts r
        LEFT JOIN services s ON s.id = r.service_id
        LEFT JOIN users u ON u.id = r.created_by
        WHERE r.barcode_value = ?
        LIMIT 1
    ");
    $stmt->bind_param('s', $barcode);
}

$stmt->execute();
$res = $stmt->get_result();
$rc = $res ? $res->fetch_assoc() : null;
$stmt->close();

if (!$rc) {
    http_response_code(404);
    die('Receipt not found.');
}

// ---------- page ----------
$page_title = "Receipt " . ($rc['receipt_no'] ?? '');
require_once __DIR__ . '/../includes/header.php';

// Pick sidebar by role if you have both
if (($_SESSION['role'] ?? '') === 'admin') {
    require_once __DIR__ . '/../includes/sidebar_admin.php';
} else {
    require_once __DIR__ . '/../includes/sidebar_reception.php';
}

// Prepare a value for barcode rendering (fallback to receipt_no)
$barcode_value = (string)($rc['barcode_value'] ?? '');
if ($barcode_value === '') $barcode_value = (string)($rc['receipt_no'] ?? '');

// URL for barcode image generator (we will create this file next if you want)
$barcode_img_url = $base . "/reception/barcode.php?text=" . urlencode($barcode_value);
?>

<style>
/* Print layout */
@media print {
  .no-print { display: none !important; }
  .print-area { margin: 0 !important; padding: 0 !important; }
  body { background: #fff !important; }
}
.receipt-card {
  max-width: 520px;
  margin: 0 auto;
  border: 1px dashed #999;
}
</style>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3 no-print">
  <div>
    <h4 class="mb-0">Receipt View</h4>
    <small class="text-muted">Scan barcode to load this page quickly.</small>
  </div>
  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/admin/receipts.php">Back</a>
    <button class="btn btn-primary" onclick="window.print()">Print</button>
  </div>
</div>

<div class="card shadow-sm receipt-card print-area">
  <div class="card-body">

    <div class="text-center mb-2">
      <div class="fw-bold fs-5"><?php echo h($APP['sauna_name'] ?? 'Sauna Manager'); ?></div>
      <div class="text-muted small">Official Receipt</div>
    </div>

    <hr>

    <div class="d-flex justify-content-between">
      <div class="text-muted small">Receipt #</div>
      <div class="fw-semibold"><?php echo h($rc['receipt_no'] ?? '-'); ?></div>
    </div>

    <div class="d-flex justify-content-between">
      <div class="text-muted small">Date/Time</div>
      <div><?php echo h($rc['created_at'] ?? '-'); ?></div>
    </div>

    <div class="d-flex justify-content-between">
      <div class="text-muted small">Service</div>
      <div><?php echo h($rc['service_name'] ?? '-'); ?></div>
    </div>

    <div class="d-flex justify-content-between">
      <div class="text-muted small">Payment Method</div>
      <div><?php echo h($rc['payment_method'] ?? '-'); ?></div>
    </div>

    <div class="d-flex justify-content-between mt-2">
      <div class="text-muted small">Amount Paid</div>
      <div class="fs-5 fw-bold"><?php echo nf($rc['amount_paid'] ?? 0); ?> <?php echo h($currency); ?></div>
    </div>

    <hr>

    <div class="mb-2">
      <div class="text-muted small">Customer</div>
      <div class="fw-semibold"><?php echo h($rc['customer_name'] ?? 'Walk-in'); ?></div>
      <?php if (!empty($rc['customer_phone'])): ?>
        <div class="text-muted small"><?php echo h($rc['customer_phone']); ?></div>
      <?php endif; ?>
    </div>

    <div class="mb-2">
      <div class="text-muted small">Valuables Left at Counter</div>
      <div><?php echo h($rc['valuables_note'] ?? '-'); ?></div>
    </div>

    <div class="mb-2">
      <div class="text-muted small">Issued By</div>
      <div><?php echo h($rc['created_by_name'] ?? '-'); ?></div>
    </div>

    <hr>

    <div class="text-center">
      <div class="text-muted small mb-1">Barcode</div>
      <img src="<?php echo h($barcode_img_url); ?>" alt="barcode" style="max-width:100%; height:auto;">
      <div class="text-muted small mt-1"><?php echo h($barcode_value); ?></div>
    </div>

    <hr>

    <div class="text-center text-muted small">
      Thank you for visiting.
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
