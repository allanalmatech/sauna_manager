<?php
// admin/expenses.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

require_login();
require_role('admin');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set($APP['timezone'] ?? 'Africa/Kampala');
$base = rtrim($APP['base_url'] ?? '', '/');
$currency = $APP['currency'] ?? 'UGX';

// -------------------- CSRF --------------------
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// -------------------- Flash --------------------
function flash_set(string $type, string $msg): void {
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}
function flash_get(): ?array {
    if (empty($_SESSION['flash'])) return null;
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

// -------------------- Load categories --------------------
$cats = [];
$res = $mysqli->query("SELECT id, name FROM expense_categories ORDER BY name ASC");
if ($res) {
    while ($r = $res->fetch_assoc()) $cats[] = $r;
}

// -------------------- Handle Add Expense --------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session. Refresh and try again.');
        header("Location: {$base}/admin/expenses.php");
        exit;
    }

    $category_id = (int)($_POST['category_id'] ?? 0);
    $amount      = (float)($_POST['amount'] ?? 0);
    $method      = trim($_POST['payment_method'] ?? 'Cash');
    $desc        = trim($_POST['description'] ?? '');
    $date        = trim($_POST['expense_date'] ?? date('Y-m-d\TH:i'));

    // Convert HTML datetime-local to MySQL DATETIME
    $expense_date = str_replace('T', ' ', $date) . ':00';

    $allowed_methods = ['Cash','Mobile Money','Bank','Card'];

    if ($category_id <= 0 || $amount <= 0) {
        flash_set('warning', 'Please select category and enter a valid amount.');
    } elseif (!in_array($method, $allowed_methods, true)) {
        flash_set('warning', 'Invalid payment method.');
    } else {
        $user_id = (int)($_SESSION['user_id'] ?? 0);

        $stmt = $mysqli->prepare("
            INSERT INTO expenses (category_id, amount, payment_method, description, expense_date, recorded_by)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->bind_param('idsssi', $category_id, $amount, $method, $desc, $expense_date, $user_id);
        $stmt->execute();
        $stmt->close();

        flash_set('success', 'Expense recorded successfully.');
    }

    header("Location: {$base}/admin/expenses.php");
    exit;
}

// -------------------- Handle Delete Expense --------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session. Refresh and try again.');
        header("Location: {$base}/admin/expenses.php");
        exit;
    }

    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        flash_set('warning', 'Invalid expense ID.');
        header("Location: {$base}/admin/expenses.php");
        exit;
    }

    // OPTIONAL: audit log
    // $uid = (int)($_SESSION['user_id'] ?? 0);
    // $mysqli->query("INSERT INTO audit_logs (user_id, action, details) VALUES ($uid, 'DELETE_EXPENSE', 'Deleted expense ID: $id')");

    $stmt = $mysqli->prepare("DELETE FROM expenses WHERE id = ? LIMIT 1");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();

    flash_set($affected > 0 ? 'success' : 'warning', $affected > 0 ? 'Expense deleted.' : 'Nothing deleted (not found).');
    header("Location: {$base}/admin/expenses.php");
    exit;
}


// -------------------- Handle Edit Expense --------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session. Refresh and try again.');
        header("Location: {$base}/admin/expenses.php");
        exit;
    }

    $id          = (int)($_POST['id'] ?? 0);
    $category_id = (int)($_POST['category_id'] ?? 0);
    $amount      = (float)($_POST['amount'] ?? 0);
    $method      = trim($_POST['payment_method'] ?? 'Cash');
    $desc        = trim($_POST['description'] ?? '');
    $date        = trim($_POST['expense_date'] ?? '');

    // Convert datetime-local to MySQL DATETIME
    $expense_date = $date !== '' ? (str_replace('T', ' ', $date) . ':00') : null;

    $allowed_methods = ['Cash','Mobile Money','Bank','Card'];

    if ($id <= 0 || $category_id <= 0 || $amount <= 0 || $expense_date === null) {
        flash_set('warning', 'Please provide valid edit details.');
        header("Location: {$base}/admin/expenses.php");
        exit;
    }

    if (!in_array($method, $allowed_methods, true)) {
        flash_set('warning', 'Invalid payment method.');
        header("Location: {$base}/admin/expenses.php");
        exit;
    }

    $stmt = $mysqli->prepare("
        UPDATE expenses
        SET category_id=?, amount=?, payment_method=?, description=?, expense_date=?
        WHERE id=?
        LIMIT 1
    ");
    $stmt->bind_param('idsssi', $category_id, $amount, $method, $desc, $expense_date, $id);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();

    flash_set('success', $affected >= 0 ? 'Expense updated.' : 'No changes made.');
    header("Location: {$base}/admin/expenses.php");
    exit;
}

// -------------------- Handle Expense Edit Requests --------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'approve_edit_request') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session. Refresh and try again.');
        header("Location: {$base}/admin/expenses.php");
        exit;
    }

    $req_id = (int)($_POST['request_id'] ?? 0);
    if ($req_id <= 0) {
        flash_set('warning', 'Invalid request.');
        header("Location: {$base}/admin/expenses.php");
        exit;
    }

    $st = $mysqli->prepare("SELECT id, expense_id, requested_data, status FROM expense_edit_requests WHERE id=? LIMIT 1");
    $st->bind_param('i', $req_id);
    $st->execute();
    $rs = $st->get_result();
    $req = $rs ? $rs->fetch_assoc() : null;
    $st->close();

    if (!$req || strtolower((string)$req['status']) !== 'pending') {
        flash_set('warning', 'Request is no longer pending.');
        header("Location: {$base}/admin/expenses.php");
        exit;
    }

    $data = json_decode((string)$req['requested_data'], true);
    if (!is_array($data)) {
        flash_set('danger', 'Request payload is invalid.');
        header("Location: {$base}/admin/expenses.php");
        exit;
    }

    $category_id = (int)($data['category_id'] ?? 0);
    $amount = (float)($data['amount'] ?? 0);
    $method = trim((string)($data['payment_method'] ?? 'Cash'));
    $desc = trim((string)($data['description'] ?? ''));
    $expense_date = trim((string)($data['expense_date'] ?? ''));

    if ($category_id <= 0 || $amount <= 0 || $expense_date === '') {
        flash_set('danger', 'Request data incomplete.');
        header("Location: {$base}/admin/expenses.php");
        exit;
    }

    $admin_id = (int)($_SESSION['user_id'] ?? 0);
    $mysqli->begin_transaction();
    try {
        $up = $mysqli->prepare("UPDATE expenses
            SET category_id=?, amount=?, payment_method=?, description=?, expense_date=?
            WHERE id=? LIMIT 1");
        $expense_id = (int)$req['expense_id'];
        $up->bind_param('idsssi', $category_id, $amount, $method, $desc, $expense_date, $expense_id);
        $up->execute();
        $up->close();

        $ur = $mysqli->prepare("UPDATE expense_edit_requests
            SET status='Approved', reviewed_by=?, reviewed_at=NOW()
            WHERE id=? LIMIT 1");
        $ur->bind_param('ii', $admin_id, $req_id);
        $ur->execute();
        $ur->close();

        $mysqli->commit();
        flash_set('success', 'Expense edit request approved and applied.');
    } catch (Throwable $e) {
        $mysqli->rollback();
        flash_set('danger', 'Failed to approve expense request.');
    }

    header("Location: {$base}/admin/expenses.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reject_edit_request') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session. Refresh and try again.');
        header("Location: {$base}/admin/expenses.php");
        exit;
    }
    $req_id = (int)($_POST['request_id'] ?? 0);
    $admin_id = (int)($_SESSION['user_id'] ?? 0);
    if ($req_id > 0) {
        $st = $mysqli->prepare("UPDATE expense_edit_requests
            SET status='Rejected', reviewed_by=?, reviewed_at=NOW()
            WHERE id=? AND status='Pending' LIMIT 1");
        $st->bind_param('ii', $admin_id, $req_id);
        $st->execute();
        $st->close();
        flash_set('success', 'Expense edit request rejected.');
    }
    header("Location: {$base}/admin/expenses.php");
    exit;
}


// -------------------- Filters --------------------
$from = $_GET['from'] ?? date('Y-m-01');
$to   = $_GET['to'] ?? date('Y-m-d');
$catf = (int)($_GET['cat'] ?? 0);
$pmf  = $_GET['pm'] ?? 'all';

$allowed_pm = ['all','Cash','Mobile Money','Bank','Card'];
if (!in_array($pmf, $allowed_pm, true)) $pmf = 'all';

$where = "WHERE e.expense_date BETWEEN ? AND ?";
$types = "ss";
$params = [$from . ' 00:00:00', $to . ' 23:59:59'];

if ($catf > 0) {
    $where .= " AND e.category_id = ?";
    $types .= "i";
    $params[] = $catf;
}

if ($pmf !== 'all') {
    $where .= " AND e.payment_method = ?";
    $types .= "s";
    $params[] = $pmf;
}

// -------------------- Fetch expenses --------------------
$sql = "
SELECT e.id, e.category_id, e.amount, e.payment_method, e.description, e.expense_date,
       c.name AS category_name,
       u.full_name AS recorded_name
FROM expenses e
JOIN expense_categories c ON c.id = e.category_id
LEFT JOIN users u ON u.id = e.recorded_by
{$where}
ORDER BY e.expense_date DESC, e.id DESC
";

$stmt = $mysqli->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$res = $stmt->get_result();
$expenses = [];
if ($res) {
    while ($r = $res->fetch_assoc()) $expenses[] = $r;
}
$stmt->close();

// Totals
$tot_stmt = $mysqli->prepare("
    SELECT
      COALESCE(SUM(e.amount),0) AS total,
      COALESCE(SUM(CASE WHEN e.payment_method='Cash' THEN e.amount ELSE 0 END),0) AS cash_total
    FROM expenses e
    {$where}
");
$tot_stmt->bind_param($types, ...$params);
$tot_stmt->execute();
$tot_res = $tot_stmt->get_result();
$tot = $tot_res ? $tot_res->fetch_assoc() : ['total'=>0,'cash_total'=>0];
$tot_stmt->close();

$pending_edit_reqs = [];
$rsReq = $mysqli->query("SELECT r.id, r.expense_id, r.reason, r.created_at,
        u.full_name AS requester_name, e.amount AS current_amount, e.expense_date,
        c.name AS category_name, r.requested_data
    FROM expense_edit_requests r
    INNER JOIN expenses e ON e.id = r.expense_id
    LEFT JOIN users u ON u.id = r.requested_by
    LEFT JOIN expense_categories c ON c.id = e.category_id
    WHERE r.status='Pending'
    ORDER BY r.id DESC
    LIMIT 200");
if ($rsReq) while ($x = $rsReq->fetch_assoc()) $pending_edit_reqs[] = $x;

// -------------------- Page --------------------
$page_title = "Expenses";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_admin.php';

$flash = flash_get();
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Expenses</h4>
    <small class="text-muted">Record expenses with payment method (cash/bank/momo) for transparent finance.</small>
  </div>
  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/admin/expense_categories.php">Categories</a>
  </div>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo htmlspecialchars($flash['type']); ?>">
    <?php echo htmlspecialchars($flash['msg']); ?>
  </div>
<?php endif; ?>

<div class="row g-3">
  <!-- Add expense -->
  <div class="col-12 col-lg-4">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Add Expense</div>
      <div class="card-body">
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
          <input type="hidden" name="action" value="add">

          <div class="mb-3">
            <label class="form-label">Category</label>
            <select name="category_id" class="form-select" required>
              <option value="">-- Select --</option>
              <?php foreach ($cats as $c): ?>
                <option value="<?php echo (int)$c['id']; ?>"><?php echo htmlspecialchars($c['name']); ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="mb-3">
            <label class="form-label">Amount (<?php echo htmlspecialchars($currency); ?>)</label>
            <input type="number" step="0.01" min="0" name="amount" class="form-control" required>
          </div>

          <div class="mb-3">
            <label class="form-label">Payment Method</label>
            <select name="payment_method" class="form-select" required>
              <option>Cash</option>
              <option>Mobile Money</option>
              <option>Bank</option>
              <option>Card</option>
            </select>
          </div>

          <div class="mb-3">
            <label class="form-label">Expense Date/Time</label>
            <input type="datetime-local" name="expense_date" class="form-control"
                   value="<?php echo htmlspecialchars(date('Y-m-d\TH:i')); ?>">
          </div>

          <div class="mb-3">
            <label class="form-label">Description</label>
            <textarea name="description" class="form-control" rows="3" placeholder="e.g. Bought cleaning supplies"></textarea>
          </div>

          <button class="btn btn-primary w-100">Save Expense</button>
        </form>
      </div>
    </div>
  </div>

  <!-- Filters + list -->
  <div class="col-12 col-lg-8">
    <?php if ($pending_edit_reqs): ?>
    <div class="card shadow-sm mb-3">
      <div class="card-header fw-semibold">Pending Previous-Day Expense Edit Requests</div>
      <div class="table-responsive">
        <table class="table table-sm mb-0 align-middle">
          <thead>
            <tr>
              <th>Time</th>
              <th>Requester</th>
              <th>Expense</th>
              <th>Reason</th>
              <th>Requested Change</th>
              <th class="text-end">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($pending_edit_reqs as $r): ?>
              <?php $reqData = json_decode((string)$r['requested_data'], true) ?: []; ?>
              <tr>
                <td class="text-muted small"><?php echo htmlspecialchars($r['created_at']); ?></td>
                <td><?php echo htmlspecialchars($r['requester_name'] ?: '-'); ?></td>
                <td class="small">#<?php echo (int)$r['expense_id']; ?> • <?php echo htmlspecialchars($r['category_name'] ?? '-'); ?><br><span class="text-muted">Current: <?php echo number_format((float)$r['current_amount'],0); ?> @ <?php echo htmlspecialchars((string)$r['expense_date']); ?></span></td>
                <td class="small"><?php echo htmlspecialchars($r['reason']); ?></td>
                <td class="small text-muted">
                  Amount: <?php echo number_format((float)($reqData['amount'] ?? 0),0); ?>,
                  Method: <?php echo htmlspecialchars((string)($reqData['payment_method'] ?? '-')); ?>
                </td>
                <td class="text-end">
                  <form method="post" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="approve_edit_request">
                    <input type="hidden" name="request_id" value="<?php echo (int)$r['id']; ?>">
                    <button class="btn btn-sm btn-success" onclick="return confirm('Approve and apply this expense edit request?');">Approve</button>
                  </form>
                  <form method="post" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="reject_edit_request">
                    <input type="hidden" name="request_id" value="<?php echo (int)$r['id']; ?>">
                    <button class="btn btn-sm btn-outline-danger" onclick="return confirm('Reject this expense edit request?');">Reject</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php endif; ?>

    <div class="card shadow-sm mb-3">
      <div class="card-body">
        <form class="row g-2 align-items-end" method="get">
          <div class="col-12 col-md-3">
            <label class="form-label">From</label>
            <input type="date" name="from" class="form-control" value="<?php echo htmlspecialchars($from); ?>">
          </div>
          <div class="col-12 col-md-3">
            <label class="form-label">To</label>
            <input type="date" name="to" class="form-control" value="<?php echo htmlspecialchars($to); ?>">
          </div>
          <div class="col-12 col-md-3">
            <label class="form-label">Category</label>
            <select name="cat" class="form-select">
              <option value="0">All</option>
              <?php foreach ($cats as $c): ?>
                <option value="<?php echo (int)$c['id']; ?>" <?php echo $catf === (int)$c['id'] ? 'selected' : ''; ?>>
                  <?php echo htmlspecialchars($c['name']); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-12 col-md-3">
            <label class="form-label">Method</label>
            <select name="pm" class="form-select">
              <?php foreach ($allowed_pm as $pm): ?>
                <option value="<?php echo htmlspecialchars($pm); ?>" <?php echo $pmf === $pm ? 'selected' : ''; ?>>
                  <?php echo htmlspecialchars($pm); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-12 d-grid">
            <button class="btn btn-outline-primary">Apply Filters</button>
          </div>
        </form>

        <hr>

        <div class="row g-2">
          <div class="col-12 col-md-6">
            <div class="border rounded p-2">
              <div class="text-muted small">Total Expenses (filtered)</div>
              <div class="fw-bold"><?php echo number_format((float)$tot['total'], 0); ?> <?php echo htmlspecialchars($currency); ?></div>
            </div>
          </div>
          <div class="col-12 col-md-6">
            <div class="border rounded p-2">
              <div class="text-muted small">Cash Expenses (filtered)</div>
              <div class="fw-bold"><?php echo number_format((float)$tot['cash_total'], 0); ?> <?php echo htmlspecialchars($currency); ?></div>
            </div>
          </div>
        </div>

      </div>
    </div>

    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Expense Records</div>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <thead>
            <tr>
              <th>Date</th>
              <th>Category</th>
              <th>Description</th>
              <th>Method</th>
              <th class="text-end">Amount</th>
              <th>Recorded By</th>
              <th class="text-end">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$expenses): ?>
              <tr><td colspan="7" class="text-muted p-3">No expenses found.</td></tr>
            <?php else: foreach ($expenses as $e): ?>
             <tr>
  <td class="text-muted small"><?php echo htmlspecialchars($e['expense_date']); ?></td>
  <td><?php echo htmlspecialchars($e['category_name']); ?></td>
  <td><?php echo htmlspecialchars($e['description'] ?: '-'); ?></td>
  <td><?php echo htmlspecialchars($e['payment_method']); ?></td>
  <td class="text-end"><?php echo number_format((float)$e['amount'], 0); ?></td>
  <td><?php echo htmlspecialchars($e['recorded_name'] ?? '-'); ?></td>

  <td class="text-end">
    <button
      type="button"
      class="btn btn-sm btn-outline-primary"
      data-bs-toggle="modal"
      data-bs-target="#editExpenseModal"
      data-id="<?php echo (int)$e['id']; ?>"
      data-amount="<?php echo htmlspecialchars((string)$e['amount']); ?>"
      data-method="<?php echo htmlspecialchars($e['payment_method']); ?>"
      data-desc="<?php echo htmlspecialchars($e['description']); ?>"
      data-date="<?php echo htmlspecialchars(date('Y-m-d\TH:i', strtotime($e['expense_date']))); ?>"
      data-category="<?php echo (int)$e['category_id']; ?>"
    >
      Edit
    </button>

    <form method="post" class="d-inline" onsubmit="return confirm('Delete this expense?');">
      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
      <input type="hidden" name="action" value="delete">
      <input type="hidden" name="id" value="<?php echo (int)$e['id']; ?>">
      <button class="btn btn-sm btn-outline-danger">Delete</button>
    </form>
  </td>
</tr>



            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>

  </div>
</div>

<!-- Edit Expense Modal -->
<div class="modal fade" id="editExpenseModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
        <input type="hidden" name="action" value="edit">
        <input type="hidden" name="id" id="edit_id">

        <div class="modal-header">
          <h5 class="modal-title">Edit Expense</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>

        <div class="modal-body">

          <div class="mb-3">
            <label class="form-label">Category</label>
            <select name="category_id" id="edit_category" class="form-select" required>
              <?php foreach ($cats as $c): ?>
                <option value="<?php echo (int)$c['id']; ?>">
                  <?php echo htmlspecialchars($c['name']); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="mb-3">
            <label class="form-label">Amount (<?php echo htmlspecialchars($currency); ?>)</label>
            <input type="number" step="0.01" min="0" name="amount" id="edit_amount" class="form-control" required>
          </div>

          <div class="mb-3">
            <label class="form-label">Payment Method</label>
            <select name="payment_method" id="edit_method" class="form-select" required>
              <option>Cash</option>
              <option>Mobile Money</option>
              <option>Bank</option>
              <option>Card</option>
            </select>
          </div>

          <div class="mb-3">
            <label class="form-label">Expense Date/Time</label>
            <input type="datetime-local" name="expense_date" id="edit_date" class="form-control" required>
          </div>

          <div class="mb-3">
            <label class="form-label">Description</label>
            <textarea name="description" id="edit_desc" class="form-control" rows="3"></textarea>
          </div>

        </div>

        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
          <button class="btn btn-primary">Save Changes</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  const modal = document.getElementById('editExpenseModal');
  if (!modal) return;

  modal.addEventListener('show.bs.modal', function (event) {
    const btn = event.relatedTarget;

    document.getElementById('edit_id').value = btn.getAttribute('data-id');
    document.getElementById('edit_amount').value = btn.getAttribute('data-amount');
    document.getElementById('edit_method').value = btn.getAttribute('data-method') || 'Cash';
    document.getElementById('edit_desc').value = btn.getAttribute('data-desc') || '';
    document.getElementById('edit_date').value = btn.getAttribute('data-date');

    const cat = btn.getAttribute('data-category');
    if (cat) document.getElementById('edit_category').value = cat;
  });
});
</script>


<?php require_once __DIR__ . '/../includes/footer.php'; ?>
