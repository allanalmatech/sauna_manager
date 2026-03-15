<?php
// reception/banking_new.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

require_login();
// receptionist can create; admin can also create if logged in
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

// ---------------- Calculations for transparency ----------------
// Today totals (sauna + sales) to help receptionist declare correctly
$today = date('Y-m-d');
$fromDT = $today . " 00:00:00";
$toDT   = $today . " 23:59:59";

function safe_sum(mysqli $db, string $sql, string $types, array $params): float {
    try {
        $st = $db->prepare($sql);
        if (!$st) return 0.0;
        if ($types !== '') $st->bind_param($types, ...$params);
        $st->execute();
        $rs = $st->get_result();
        $row = $rs ? $rs->fetch_assoc() : null;
        $st->close();
        return (float)($row['total'] ?? 0);
    } catch (Throwable $e) {
        return 0.0;
    }
}

function has_col_bn(mysqli $db, string $table, string $column): bool {
    try {
        $tbl = $db->real_escape_string($table);
        $col = $db->real_escape_string($column);
        $rs = $db->query("SHOW COLUMNS FROM `{$tbl}` LIKE '{$col}'");
        return $rs ? ($rs->num_rows > 0) : false;
    } catch (Throwable $e) {
        return false;
    }
}

$sauna_total_today = safe_sum(
    $mysqli,
    "SELECT COALESCE(SUM(amount_paid),0) AS total
     FROM receipts
     WHERE COALESCE(approval_status,'Approved') <> 'Rejected'
       AND created_at BETWEEN ? AND ?",
    "ss",
    [$fromDT, $toDT]
);

$sales_total_today = safe_sum(
    $mysqli,
    "SELECT COALESCE(SUM(total_amount),0) AS total FROM sales WHERE created_at BETWEEN ? AND ?",
    "ss",
    [$fromDT, $toDT]
);

$gross_today = $sauna_total_today + $sales_total_today;

$sauna_cash_today = safe_sum(
    $mysqli,
    "SELECT COALESCE(SUM(amount_paid),0) AS total
     FROM receipts
     WHERE COALESCE(approval_status,'Approved') <> 'Rejected'
       AND LOWER(TRIM(payment_method))='cash'
       AND created_at BETWEEN ? AND ?",
    "ss",
    [$fromDT, $toDT]
);

$sales_cash_today = safe_sum(
    $mysqli,
    "SELECT COALESCE(SUM(total_amount),0) AS total
     FROM sales
     WHERE LOWER(TRIM(payment_method))='cash'
       AND created_at BETWEEN ? AND ?",
    "ss",
    [$fromDT, $toDT]
);

$expenses_cash_today = safe_sum(
    $mysqli,
    "SELECT COALESCE(SUM(amount),0) AS total
     FROM expenses
     WHERE LOWER(TRIM(payment_method))='cash'
       AND expense_date BETWEEN ? AND ?",
    "ss",
    [$fromDT, $toDT]
);

// Total banked today so far
$bankedField = has_col_bn($mysqli, 'banking_declarations', 'amount_banked')
    ? 'amount_banked'
    : (has_col_bn($mysqli, 'banking_declarations', 'banked_amount') ? 'banked_amount' : '0');

$banked_so_far = safe_sum(
    $mysqli,
    "SELECT COALESCE(SUM(COALESCE({$bankedField},0)),0) AS total
     FROM banking_declarations
     WHERE (declaration_date = ? OR DATE(created_at) = ?)
       AND LOWER(TRIM(COALESCE(status,''))) IN ('approved','locked')",
    "ss",
    [$today, $today]
);

// Suggested remaining cash in system BEFORE the new banking entry (cash-only, net of cash expenses)
$suggested_cash_before_new = max(0, ($sauna_cash_today + $sales_cash_today) - $expenses_cash_today - $banked_so_far);

// ---------------- Handle POST ----------------
// ---- SAVE ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $declaration_date = trim($_POST['declaration_date'] ?? date('Y-m-d'));
    $shift            = trim($_POST['shift'] ?? 'DAY');

    $opening_float    = (float)($_POST['opening_float'] ?? 0);
    $expected_cash    = (float)($_POST['expected_cash'] ?? 0);
    $declared_cash    = (float)($_POST['declared_cash'] ?? 0);

    // IMPORTANT: you can name input "amount_banked" in HTML
    $amount_banked        = (float)($_POST['amount_banked'] ?? 0);
    $cash_at_hand_after   = $declared_cash - $amount_banked;
    $variance             = $declared_cash - $expected_cash;

    $bank_name        = trim($_POST['bank_name'] ?? '');
    $bank_account     = trim($_POST['bank_account'] ?? '');
    $deposit_reference= trim($_POST['deposit_reference'] ?? '');
    $notes            = trim($_POST['notes'] ?? '');

    $declared_by = (int)($_SESSION['user_id'] ?? 0);
    $status = 'pending';

    // generate declaration number
    $declaration_no = 'DECL-' . date('Ymd-His') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));

    $stmt = $mysqli->prepare("
        INSERT INTO banking_declarations
        (declaration_no, declaration_date, shift,
         opening_float, expected_cash, declared_cash,
         amount_banked, cash_at_hand_after, variance,
         bank_name, bank_account, deposit_reference, notes,
         declared_by, approved_by, status, created_at)
        VALUES
        (?, ?, ?,
         ?, ?, ?,
         ?, ?, ?,
         ?, ?, ?, ?,
         ?, NULL, ?, NOW())
    ");

    if (!$stmt) {
        die("Prepare failed: " . $mysqli->error);
    }

   $stmt->bind_param(
    "sssddddddssssis",
    $declaration_no,
    $declaration_date,
    $shift,
    $opening_float,
    $expected_cash,
    $declared_cash,
    $amount_banked,
    $cash_at_hand_after,
    $variance,
    $bank_name,
    $bank_account,
    $deposit_reference,
    $notes,
    $declared_by,
    $status
);

    $stmt->execute();
    $new_id = (int)$stmt->insert_id;
    $stmt->close();

    header("Location: {$base}/reception/banking_view.php?id={$new_id}");
    exit;
}


// ---------------- Page ----------------
$page_title = "New Banking Declaration";
require_once __DIR__ . '/../includes/header.php';

if (($_SESSION['role'] ?? '') === 'admin') {
    require_once __DIR__ . '/../includes/sidebar_admin.php';
} else {
    require_once __DIR__ . '/../includes/sidebar_reception.php';
}
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
  <div>
    <h4 class="mb-0">New Banking Declaration</h4>
    <small class="text-muted">Record money banked and cash remaining for transparency.</small>
  </div>
  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/reception/banking_list.php">Back to List</a>
  </div>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo h($flash['type']); ?>">
    <?php echo h($flash['msg']); ?>
  </div>
<?php endif; ?>

<div class="row g-3">
  <div class="col-12 col-lg-5">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Today Overview (Auto)</div>
      <div class="card-body">
        <div class="d-flex justify-content-between mb-2">
          <div class="text-muted">Sauna receipts</div>
          <div class="fw-semibold"><?php echo nf($sauna_total_today); ?> <?php echo h($currency); ?></div>
        </div>
        <div class="d-flex justify-content-between mb-2">
          <div class="text-muted">Product sales</div>
          <div class="fw-semibold"><?php echo nf($sales_total_today); ?> <?php echo h($currency); ?></div>
        </div>
        <hr>
        <div class="d-flex justify-content-between mb-2">
          <div class="text-muted">Gross collected</div>
          <div class="fw-bold"><?php echo nf($gross_today); ?> <?php echo h($currency); ?></div>
        </div>
        <div class="d-flex justify-content-between mb-2">
          <div class="text-muted">Banked so far</div>
          <div class="fw-semibold"><?php echo nf($banked_so_far); ?> <?php echo h($currency); ?></div>
        </div>
        <div class="d-flex justify-content-between">
          <div class="text-muted">Suggested cash before new</div>
          <div class="fw-bold"><?php echo nf($suggested_cash_before_new); ?> <?php echo h($currency); ?></div>
        </div>
        <div class="text-muted small mt-2">
          This helps you declare banking accurately. If you carry cash from previous days, include it in your cash at hand.
        </div>
      </div>
    </div>
  </div>

  <div class="col-12 col-lg-7">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Declare Banking</div>
      <div class="card-body">
        <form method="post">
  <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">

  <div class="row g-2">
    <div class="col-12 col-md-6">
      <label class="form-label">Declaration Date</label>
      <input type="date" name="declaration_date" class="form-control" value="<?php echo h(date('Y-m-d')); ?>" required>
    </div>

    <div class="col-12 col-md-6">
      <label class="form-label">Shift</label>
      <select name="shift" class="form-select" required>
        <option value="DAY">DAY</option>
        <option value="NIGHT">NIGHT</option>
      </select>
    </div>

    <div class="col-12 col-md-6 mt-2">
      <label class="form-label">Opening Float (<?php echo h($currency); ?>)</label>
      <input type="number" step="0.01" min="0" name="opening_float" class="form-control" value="0">
      <div class="form-text">Cash float kept for change at start of shift/day.</div>
    </div>

    <div class="col-12 col-md-6 mt-2">
      <label class="form-label">Expected Cash (Auto Suggest) (<?php echo h($currency); ?>)</label>
      <input type="number" step="0.01" min="0" name="expected_cash"
             class="form-control" value="<?php echo h((string)$suggested_cash_before_new); ?>" readonly>
      <div class="form-text">Auto suggested based on cash receipts + cash sales - cash expenses - banked so far.</div>
    </div>

    <div class="col-12 col-md-6 mt-2">
      <label class="form-label">Declared Cash (<?php echo h($currency); ?>)</label>
      <input type="number" step="0.01" min="0" name="declared_cash"
             class="form-control" value="<?php echo h((string)$suggested_cash_before_new); ?>" required>
      <div class="form-text">Actual cash counted at the counter now.</div>
    </div>

    <div class="col-12 col-md-6 mt-2">
      <label class="form-label">Amount Banked (<?php echo h($currency); ?>)</label>
      <input type="number" step="0.01" min="0" name="amount_banked"
             class="form-control" value="0" required>
      <div class="form-text">How much money was deposited to the bank.</div>
    </div>

    <div class="col-12 col-md-6 mt-2">
      <label class="form-label">Bank Name</label>
      <input type="text" name="bank_name" class="form-control" placeholder="e.g. Stanbic" value="">
    </div>

    <div class="col-12 col-md-6 mt-2">
      <label class="form-label">Bank Account</label>
      <input type="text" name="bank_account" class="form-control" placeholder="Account number" value="">
    </div>

    <div class="col-12 mt-2">
      <label class="form-label">Deposit Reference</label>
      <input type="text" name="deposit_reference" class="form-control" placeholder="Slip / Txn ref" value="">
    </div>

    <div class="col-12 mt-2">
      <label class="form-label">Notes (optional)</label>
      <textarea name="notes" class="form-control" rows="3"
        placeholder="e.g. Deposited at Stanbic, slip #1234, left float for change."></textarea>
    </div>
  </div>

  <button class="btn btn-primary w-100 mt-3">Save Declaration</button>
</form>

      </div>
    </div>
  </div>
</div>

</main>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
