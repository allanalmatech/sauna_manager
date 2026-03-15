<?php
// reception/new_receipt.php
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

// ---------------- CSRF ----------------
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ---------------- Flash ----------------
function flash_set(string $type, string $msg): void {
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}
function flash_get(): ?array {
    if (empty($_SESSION['flash'])) return null;
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

$flash = flash_get();

// ---------------- Load active services ----------------
$services = [];
try {
    $rs = $mysqli->query("SELECT id, name, price FROM services WHERE is_active=1 ORDER BY name ASC");
    if ($rs) while ($r = $rs->fetch_assoc()) $services[] = $r;
} catch (Throwable $e) {
    $services = [];
}

// ---------------- Helper to generate receipt number + barcode ----------------
function make_receipt_no(): string {
    // Example: RCP-20260109-153012-7F3A
    $rand = strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
    return 'RCP-' . date('Ymd-His') . '-' . $rand;
}
function make_barcode_value(string $receipt_no): string {
    // Keep barcode simple & unique; scanners work great with text
    // Example: SM|RCP-20260109-153012-7F3A
    return 'SM|' . $receipt_no;
}

// ---------------- Handle POST ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session. Refresh and try again.');
        header("Location: {$base}/reception/new_receipt.php");
        exit;
    }

    $service_id      = (int)($_POST['service_id'] ?? 0);
    $payment_method  = trim($_POST['payment_method'] ?? 'cash');
    $customer_name   = trim($_POST['customer_name'] ?? '');
    $customer_phone  = trim($_POST['customer_phone'] ?? '');
    $valuables_note  = trim($_POST['valuables_note'] ?? '');
    $amount_paid_in  = (float)($_POST['amount_paid'] ?? 0);

    $allowed_pm = ['cash', 'mobile_money', 'card', 'other'];
    if (!in_array($payment_method, $allowed_pm, true)) $payment_method = 'cash';

    if ($service_id <= 0) {
        flash_set('warning', 'Please select a service.');
        header("Location: {$base}/reception/new_receipt.php");
        exit;
    }

    // Fetch service price
    $stmt = $mysqli->prepare("SELECT id, name, price FROM services WHERE id=? LIMIT 1");
    $stmt->bind_param('i', $service_id);
    $stmt->execute();
    $rs = $stmt->get_result();
    $svc = $rs ? $rs->fetch_assoc() : null;
    $stmt->close();

    if (!$svc) {
        flash_set('warning', 'Selected service not found.');
        header("Location: {$base}/reception/new_receipt.php");
        exit;
    }

    $service_price = (float)$svc['price'];

    // If amount not provided, auto use service price
    if ($amount_paid_in <= 0) {
        $amount_paid_in = $service_price;
    }

    // Optional guard: must not be less than service price (you can relax if discounts exist)
    if ($amount_paid_in < $service_price) {
        flash_set('warning', 'Amount paid cannot be less than service price.');
        header("Location: {$base}/reception/new_receipt.php");
        exit;
    }

    $receipt_no = make_receipt_no();
    $barcode_value = make_barcode_value($receipt_no);
    $created_by = (int)($_SESSION['user_id'] ?? 0);

    // Insert receipt
$st2 = $mysqli->prepare(" 
INSERT INTO receipts
(receipt_no, service_id, service_price, amount_paid, payment_method,
 customer_name, customer_phone, valuables_note, barcode_value, created_by,
 approval_status, approved_by, approved_at, created_at)
VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', NULL, NULL, NOW())
");

$st2->bind_param(
    'siddsssssi',
    $receipt_no,
    $service_id,
    $service_price,   // 👈 ADD THIS
    $amount_paid_in,
    $payment_method,
    $customer_name,
    $customer_phone,
    $valuables_note,
    $barcode_value,
    $created_by
);

    $st2->execute();
    $new_id = $st2->insert_id;
    $st2->close();

    flash_set('success', 'Receipt captured and sent for admin approval.');
    header("Location: {$base}/reception/receipt_view.php?id=" . (int)$new_id);
    exit;
}

// ---------------- Page ----------------
$page_title = "New Sauna Receipt";
require_once __DIR__ . '/../includes/header.php';

if (($_SESSION['role'] ?? '') === 'admin') {
    require_once __DIR__ . '/../includes/sidebar_admin.php';
} else {
    require_once __DIR__ . '/../includes/sidebar_reception.php';
}
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">New Sauna Receipt</h4>
    <small class="text-muted">Capture valuables + payment, then print the receipt with barcode.</small>
  </div>
  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/reception/dashboard.php">Back</a>
  </div>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo h($flash['type']); ?>">
    <?php echo h($flash['msg']); ?>
  </div>
<?php endif; ?>

<div class="row g-3">
  <div class="col-12 col-lg-7">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Receipt Details</div>
      <div class="card-body">
        <?php if (!$services): ?>
          <div class="alert alert-warning mb-0">
            No services found. Go to <b>Admin → Services</b> and add services first.
          </div>
        <?php else: ?>
          <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">

            <div class="mb-3">
              <label class="form-label">Service</label>
              <select name="service_id" class="form-select" required>
                <option value="">-- Select service --</option>
                <?php foreach ($services as $s): ?>
                  <option value="<?php echo (int)$s['id']; ?>">
                    <?php echo h($s['name']); ?> — <?php echo nf($s['price']); ?> <?php echo h($currency); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="row g-2">
              <div class="col-12 col-md-6">
                <label class="form-label">Payment Method</label>
                <select name="payment_method" class="form-select">
                  <option value="cash">Cash</option>
                  <option value="mobile_money">Mobile Money</option>
                  <option value="card">Card</option>
                  <option value="other">Other</option>
                </select>
              </div>

              <div class="col-12 col-md-6">
                <label class="form-label">Amount Paid (<?php echo h($currency); ?>)</label>
                <input type="number" step="0.01" min="0" name="amount_paid" class="form-control"
                       placeholder="Leave empty to auto-use service price">
              </div>
            </div>

            <hr>

            <div class="mb-2">
              <label class="form-label">Customer Name (optional)</label>
              <input name="customer_name" class="form-control" placeholder="Walk-in / Name">
            </div>

            <div class="mb-3">
              <label class="form-label">Customer Phone (optional)</label>
              <input name="customer_phone" class="form-control" placeholder="+256...">
            </div>

            <div class="mb-3">
              <label class="form-label">Valuables Left at Counter</label>
              <textarea name="valuables_note" class="form-control" rows="3"
                        placeholder="e.g. Phone + Wallet + Car keys" required></textarea>
              <div class="form-text">This will appear on the printed receipt.</div>
            </div>

            <button class="btn btn-primary w-100">Create Receipt</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="col-12 col-lg-5">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">How it Works</div>
      <div class="card-body">
        <ol class="mb-0">
          <li>Select sauna service.</li>
          <li>Record valuables left at counter.</li>
          <li>Save receipt → system generates a barcode.</li>
          <li>Print the receipt.</li>
          <li>When customer returns, scan barcode → view receipt details.</li>
        </ol>
        <hr>
        <div class="text-muted small">
          Tip: keep valuables notes clear (keys, phone, wallet, ID, etc).
        </div>
      </div>
    </div>
  </div>
</div>

</main>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
