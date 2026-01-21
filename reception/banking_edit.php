<?php
// reception/banking_edit.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notifications.php';

require_login();
if (!in_array($_SESSION['role'] ?? '', ['receptionist', 'admin'], true)) {
    header("Location: " . rtrim($APP['base_url'] ?? '', '/') . "/index.php");
    exit;
}

if (session_status() === PHP_SESSION_NONE) session_start();

date_default_timezone_set($APP['timezone'] ?? 'Africa/Kampala');

$base = rtrim($APP['base_url'] ?? '', '/');
$currency = $APP['currency'] ?? 'UGX';

function h($s): string { return htmlspecialchars((string)$s); }
function nf($n): string { return number_format((float)$n, 0); }

function flash_set(string $type, string $msg): void {
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id <= 0) {
    header("Location: {$base}/reception/banking_list.php");
    exit;
}

// Load declaration
$st = $mysqli->prepare("
  SELECT b.*, u1.full_name AS declared_by_name
  FROM banking_declarations b
  LEFT JOIN users u1 ON u1.id=b.declared_by
  WHERE b.id=? LIMIT 1
");
$st->bind_param("i", $id);
$st->execute();
$decl = $st->get_result()->fetch_assoc();
$st->close();

if (!$decl) {
    header("Location: {$base}/reception/banking_list.php");
    exit;
}

$status = strtolower(trim((string)$decl['status']));
if ($status === 'locked') {
    flash_set('danger', 'This declaration is LOCKED and cannot be edited.');
    header("Location: {$base}/reception/banking_view.php?id={$id}");
    exit;
}

// Handle POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $opening_float     = (float)($_POST['opening_float'] ?? 0);
    $expected_cash     = (float)($_POST['expected_cash'] ?? 0);
    $declared_cash     = (float)($_POST['declared_cash'] ?? 0);
    $amount_banked     = (float)($_POST['amount_banked'] ?? 0);
    $bank_name         = trim($_POST['bank_name'] ?? '');
    $bank_account      = trim($_POST['bank_account'] ?? '');
    $deposit_reference = trim($_POST['deposit_reference'] ?? '');
    $notes             = trim($_POST['notes'] ?? '');

    if ($amount_banked > $declared_cash) {
        flash_set('warning', 'Amount banked cannot exceed declared cash.');
        header("Location: {$base}/reception/banking_edit.php?id={$id}");
        exit;
    }

    $cash_at_hand_after = $declared_cash - $amount_banked;
    $variance = $declared_cash - $expected_cash;

    // PENDING or REJECTED => update directly
    if ($status === 'pending' || $status === 'rejected') {

        $up = $mysqli->prepare("
          UPDATE banking_declarations
          SET opening_float=?, expected_cash=?, declared_cash=?,
              amount_banked=?, cash_at_hand_after=?, variance=?,
              bank_name=?, bank_account=?, deposit_reference=?, notes=?
          WHERE id=?
        ");
        $up->bind_param(
            "ddddddssssi",
            $opening_float, $expected_cash, $declared_cash,
            $amount_banked, $cash_at_hand_after, $variance,
            $bank_name, $bank_account, $deposit_reference, $notes,
            $id
        );
        $up->execute();
        $up->close();

        flash_set('success', 'Declaration updated.');
        header("Location: {$base}/reception/banking_view.php?id={$id}");
        exit;
    }

    // APPROVED => create edit request + notify admin (do NOT change the row yet)
    if ($status === 'approved') {

        $payload = [
            'opening_float' => $opening_float,
            'expected_cash' => $expected_cash,
            'declared_cash' => $declared_cash,
            'amount_banked' => $amount_banked,
            'cash_at_hand_after' => $cash_at_hand_after,
            'variance' => $variance,
            'bank_name' => $bank_name,
            'bank_account' => $bank_account,
            'deposit_reference' => $deposit_reference,
            'notes' => $notes,
        ];
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);

        $uid = (int)($_SESSION['user_id'] ?? 0);

        $rq = $mysqli->prepare("
          INSERT INTO declaration_edit_requests (declaration_id, requested_by, payload_json, status)
          VALUES (?, ?, ?, 'pending')
        ");
        $rq->bind_param("iis", $id, $uid, $json);
        $rq->execute();
        $rq->close();

        notify_role(
            $mysqli,
            'admin',
            'Edit request for APPROVED declaration',
            "Declaration {$decl['declaration_no']} has a pending edit request.",
            "{$base}/admin/declaration_edit_requests.php"
        );

        flash_set('success', 'Edit request sent to admin for approval.');
        header("Location: {$base}/reception/banking_view.php?id={$id}");
        exit;
    }
}

// Page UI
$page_title = "Edit Declaration";
require_once __DIR__ . '/../includes/header.php';
if (($_SESSION['role'] ?? '') === 'admin') require_once __DIR__ . '/../includes/sidebar_admin.php';
else require_once __DIR__ . '/../includes/sidebar_reception.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
  <div>
    <h4 class="mb-0">Edit Declaration</h4>
    <small class="text-muted"><?php echo h($decl['declaration_no']); ?> • Status: <?php echo h(strtoupper($decl['status'])); ?></small>
  </div>
  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/reception/banking_view.php?id=<?php echo (int)$id; ?>">Back</a>
  </div>
</div>

<div class="card shadow-sm">
  <div class="card-body">
    <form method="post" class="row g-2">

      <div class="col-12 col-md-6">
        <label class="form-label">Opening Float (<?php echo h($currency); ?>)</label>
        <input class="form-control" type="number" step="0.01" min="0"
               name="opening_float" value="<?php echo h((string)$decl['opening_float']); ?>">
      </div>

      <div class="col-12 col-md-6">
        <label class="form-label">Expected Cash (<?php echo h($currency); ?>)</label>
        <input class="form-control" type="number" step="0.01" min="0"
               name="expected_cash" value="<?php echo h((string)$decl['expected_cash']); ?>">
      </div>

      <div class="col-12 col-md-6">
        <label class="form-label">Declared Cash (<?php echo h($currency); ?>)</label>
        <input class="form-control" type="number" step="0.01" min="0"
               name="declared_cash" value="<?php echo h((string)$decl['declared_cash']); ?>" required>
      </div>

      <div class="col-12 col-md-6">
        <label class="form-label">Amount Banked (<?php echo h($currency); ?>)</label>
        <input class="form-control" type="number" step="0.01" min="0"
               name="amount_banked" value="<?php echo h((string)$decl['amount_banked']); ?>" required>
      </div>

      <div class="col-12 col-md-6">
        <label class="form-label">Bank Name</label>
        <input class="form-control" type="text" name="bank_name" value="<?php echo h((string)$decl['bank_name']); ?>">
      </div>

      <div class="col-12 col-md-6">
        <label class="form-label">Bank Account</label>
        <input class="form-control" type="text" name="bank_account" value="<?php echo h((string)$decl['bank_account']); ?>">
      </div>

      <div class="col-12">
        <label class="form-label">Deposit Reference</label>
        <input class="form-control" type="text" name="deposit_reference" value="<?php echo h((string)$decl['deposit_reference']); ?>">
      </div>

      <div class="col-12">
        <label class="form-label">Notes</label>
        <textarea class="form-control" rows="3" name="notes"><?php echo h((string)$decl['notes']); ?></textarea>
      </div>

      <div class="col-12">
        <?php if ($status === 'approved'): ?>
          <div class="alert alert-warning mb-2">
            This declaration is <b>APPROVED</b>. Your changes will be sent to Admin for approval before they apply.
          </div>
        <?php endif; ?>

        <button class="btn btn-primary w-100">Save</button>
      </div>

    </form>
  </div>
</div>

</main></div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
