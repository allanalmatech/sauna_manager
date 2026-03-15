<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

require_login();
if (!in_array($_SESSION['role'] ?? '', ['receptionist', 'admin'], true)) {
    header('Location: ' . rtrim($APP['base_url'] ?? '', '/') . '/index.php');
    exit;
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set($APP['timezone'] ?? 'Africa/Kampala');

$base = rtrim($APP['base_url'] ?? '', '/');
$currency = $APP['currency'] ?? 'UGX';
$uid = (int)($_SESSION['user_id'] ?? 0);
$isAdmin = (($_SESSION['role'] ?? '') === 'admin');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function h($s): string { return htmlspecialchars((string)$s); }
function nf($n): string { return number_format((float)$n, 0); }
function flash_set(string $type, string $msg): void { $_SESSION['flash'] = ['type'=>$type,'msg'=>$msg]; }
function flash_get(): ?array {
    if (empty($_SESSION['flash'])) return null;
    $f = $_SESSION['flash']; unset($_SESSION['flash']); return $f;
}

$cats = [];
$rsCats = $mysqli->query("SELECT id, name FROM expense_categories ORDER BY name ASC");
if ($rsCats) while ($c = $rsCats->fetch_assoc()) $cats[] = $c;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session token.');
        header("Location: {$base}/reception/expenses.php");
        exit;
    }

    $action = (string)($_POST['action'] ?? '');

    if ($action === 'add') {
        $category_id = (int)($_POST['category_id'] ?? 0);
        $amount = (float)($_POST['amount'] ?? 0);
        $method = trim((string)($_POST['payment_method'] ?? 'Cash'));
        $desc = trim((string)($_POST['description'] ?? ''));
        $date = trim((string)($_POST['expense_date'] ?? date('Y-m-d\TH:i')));
        $expense_date = str_replace('T', ' ', $date) . ':00';
        $allowed_methods = ['Cash','Mobile Money','Bank','Card'];

        if ($category_id <= 0 || $amount <= 0) {
            flash_set('warning', 'Category and valid amount are required.');
        } elseif (!in_array($method, $allowed_methods, true)) {
            flash_set('warning', 'Invalid payment method.');
        } else {
            $st = $mysqli->prepare("INSERT INTO expenses
                (category_id, amount, payment_method, description, expense_date, recorded_by, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?)");
            if ($st) {
                $st->bind_param('idsssii', $category_id, $amount, $method, $desc, $expense_date, $uid, $uid);
                $st->execute();
                $st->close();
                flash_set('success', 'Expense recorded.');
            } else {
                flash_set('danger', 'Failed to record expense.');
            }
        }

        header("Location: {$base}/reception/expenses.php");
        exit;
    }

    if ($action === 'edit') {
        $id = (int)($_POST['id'] ?? 0);
        $category_id = (int)($_POST['category_id'] ?? 0);
        $amount = (float)($_POST['amount'] ?? 0);
        $method = trim((string)($_POST['payment_method'] ?? 'Cash'));
        $desc = trim((string)($_POST['description'] ?? ''));
        $date = trim((string)($_POST['expense_date'] ?? ''));
        $reason = trim((string)($_POST['edit_reason'] ?? ''));
        $expense_date = $date !== '' ? (str_replace('T', ' ', $date) . ':00') : '';
        $allowed_methods = ['Cash','Mobile Money','Bank','Card'];

        if ($id <= 0 || $category_id <= 0 || $amount <= 0 || $expense_date === '' || !in_array($method, $allowed_methods, true)) {
            flash_set('warning', 'Valid edit details are required.');
            header("Location: {$base}/reception/expenses.php");
            exit;
        }

        $stGet = $mysqli->prepare("SELECT id, expense_date, recorded_by FROM expenses WHERE id=? LIMIT 1");
        $stGet->bind_param('i', $id);
        $stGet->execute();
        $rsGet = $stGet->get_result();
        $old = $rsGet ? $rsGet->fetch_assoc() : null;
        $stGet->close();

        if (!$old || (!$isAdmin && (int)$old['recorded_by'] !== $uid)) {
            flash_set('warning', 'You can only edit your own expenses.');
            header("Location: {$base}/reception/expenses.php");
            exit;
        }

        $oldDate = date('Y-m-d', strtotime((string)$old['expense_date']));
        $today = date('Y-m-d');

        if ($isAdmin || $oldDate === $today) {
            $st = $mysqli->prepare("UPDATE expenses
                SET category_id=?, amount=?, payment_method=?, description=?, expense_date=?
                WHERE id=? LIMIT 1");
            if ($st) {
                $st->bind_param('idsssi', $category_id, $amount, $method, $desc, $expense_date, $id);
                $st->execute();
                $st->close();
                flash_set('success', 'Expense updated.');
            } else {
                flash_set('danger', 'Failed to update expense.');
            }
        } else {
            if ($reason === '') {
                flash_set('warning', 'Reason is required for previous-day edits.');
                header("Location: {$base}/reception/expenses.php");
                exit;
            }
            $payload = json_encode([
                'category_id' => $category_id,
                'amount' => $amount,
                'payment_method' => $method,
                'description' => $desc,
                'expense_date' => $expense_date,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $st = $mysqli->prepare("INSERT INTO expense_edit_requests
                (expense_id, requested_by, requested_data, reason, status, created_at)
                VALUES (?, ?, ?, ?, 'Pending', NOW())");
            if ($st) {
                $st->bind_param('iiss', $id, $uid, $payload, $reason);
                $st->execute();
                $st->close();
                flash_set('success', 'Previous-day expense edit sent for admin approval.');
            } else {
                flash_set('danger', 'Failed to create edit approval request.');
            }
        }

        header("Location: {$base}/reception/expenses.php");
        exit;
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $stGet = $mysqli->prepare("SELECT id, expense_date, recorded_by FROM expenses WHERE id=? LIMIT 1");
        $stGet->bind_param('i', $id);
        $stGet->execute();
        $rsGet = $stGet->get_result();
        $old = $rsGet ? $rsGet->fetch_assoc() : null;
        $stGet->close();

        if (!$old || (!$isAdmin && (int)$old['recorded_by'] !== $uid)) {
            flash_set('warning', 'You can only delete your own expenses.');
            header("Location: {$base}/reception/expenses.php");
            exit;
        }

        $oldDate = date('Y-m-d', strtotime((string)$old['expense_date']));
        $today = date('Y-m-d');
        if (!$isAdmin && $oldDate !== $today) {
            flash_set('warning', 'Only current-day expenses can be deleted.');
            header("Location: {$base}/reception/expenses.php");
            exit;
        }

        $st = $mysqli->prepare("DELETE FROM expenses WHERE id=? LIMIT 1");
        if ($st) {
            $st->bind_param('i', $id);
            $st->execute();
            $st->close();
            flash_set('success', 'Expense deleted.');
        } else {
            flash_set('danger', 'Failed to delete expense.');
        }

        header("Location: {$base}/reception/expenses.php");
        exit;
    }
}

$from = $_GET['from'] ?? date('Y-m-01');
$to = $_GET['to'] ?? date('Y-m-d');
$fromDT = $from . ' 00:00:00';
$toDT = $to . ' 23:59:59';

$where = "WHERE e.expense_date BETWEEN ? AND ?";
$types = 'ss';
$params = [$fromDT, $toDT];
if (!$isAdmin) {
    $where .= " AND e.recorded_by=?";
    $types .= 'i';
    $params[] = $uid;
}

$expenses = [];
$sql = "SELECT e.id, e.category_id, e.amount, e.payment_method, e.description, e.expense_date,
        c.name AS category_name, u.full_name AS recorded_name, e.recorded_by
    FROM expenses e
    JOIN expense_categories c ON c.id = e.category_id
    LEFT JOIN users u ON u.id = e.recorded_by
    {$where}
    ORDER BY e.expense_date DESC, e.id DESC";
$st = $mysqli->prepare($sql);
if ($st) {
    $st->bind_param($types, ...$params);
    $st->execute();
    $rs = $st->get_result();
    if ($rs) while ($r = $rs->fetch_assoc()) $expenses[] = $r;
    $st->close();
}

$myReqs = [];
$stReq = $mysqli->prepare("SELECT r.id, r.expense_id, r.reason, r.status, r.created_at, e.amount, e.expense_date
    FROM expense_edit_requests r
    INNER JOIN expenses e ON e.id = r.expense_id
    WHERE r.requested_by=?
    ORDER BY r.id DESC
    LIMIT 100");
if ($stReq) {
    $stReq->bind_param('i', $uid);
    $stReq->execute();
    $rsReq = $stReq->get_result();
    if ($rsReq) while ($r = $rsReq->fetch_assoc()) $myReqs[] = $r;
    $stReq->close();
}

$totals = ['total' => 0, 'cash' => 0];
$stTot = $mysqli->prepare("SELECT COALESCE(SUM(amount),0) AS total,
    COALESCE(SUM(CASE WHEN payment_method='Cash' THEN amount ELSE 0 END),0) AS cash
    FROM expenses e {$where}");
if ($stTot) {
    $stTot->bind_param($types, ...$params);
    $stTot->execute();
    $rsTot = $stTot->get_result();
    $totals = $rsTot ? ($rsTot->fetch_assoc() ?: $totals) : $totals;
    $stTot->close();
}

$flash = flash_get();
$page_title = 'Expenses';
require_once __DIR__ . '/../includes/header.php';
if ($isAdmin) require_once __DIR__ . '/../includes/sidebar_admin.php'; else require_once __DIR__ . '/../includes/sidebar_reception.php';
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Expenses</h4>
    <small class="text-muted">Current-day expenses can be edited/deleted. Previous-day edits require admin approval.</small>
  </div>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo h($flash['type']); ?>"><?php echo h($flash['msg']); ?></div>
<?php endif; ?>

<div class="row g-3">
  <div class="col-12 col-lg-4">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Add Expense</div>
      <div class="card-body">
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
          <input type="hidden" name="action" value="add">

          <div class="mb-2">
            <label class="form-label">Category</label>
            <select name="category_id" class="form-select" required>
              <option value="">-- Select --</option>
              <?php foreach ($cats as $c): ?>
                <option value="<?php echo (int)$c['id']; ?>"><?php echo h($c['name']); ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="mb-2">
            <label class="form-label">Amount (<?php echo h($currency); ?>)</label>
            <input type="number" step="0.01" min="0" name="amount" class="form-control" required>
          </div>

          <div class="mb-2">
            <label class="form-label">Payment Method</label>
            <select name="payment_method" class="form-select">
              <option>Cash</option>
              <option>Mobile Money</option>
              <option>Bank</option>
              <option>Card</option>
            </select>
          </div>

          <div class="mb-2">
            <label class="form-label">Expense Date/Time</label>
            <input type="datetime-local" name="expense_date" class="form-control" value="<?php echo h(date('Y-m-d\TH:i')); ?>">
          </div>

          <div class="mb-2">
            <label class="form-label">Description</label>
            <textarea name="description" class="form-control" rows="3"></textarea>
          </div>

          <button class="btn btn-primary w-100">Save Expense</button>
        </form>
      </div>
    </div>

    <div class="card shadow-sm mt-3">
      <div class="card-body">
        <div class="text-muted small">My Expenses (filtered)</div>
        <div class="fs-5 fw-bold"><?php echo nf($totals['total']); ?> <?php echo h($currency); ?></div>
        <div class="small text-muted">Cash: <?php echo nf($totals['cash']); ?> <?php echo h($currency); ?></div>
      </div>
    </div>
  </div>

  <div class="col-12 col-lg-8">
    <div class="card shadow-sm mb-3">
      <div class="card-body">
        <form method="get" class="row g-2 align-items-end">
          <div class="col-12 col-md-5">
            <label class="form-label">From</label>
            <input type="date" name="from" value="<?php echo h($from); ?>" class="form-control">
          </div>
          <div class="col-12 col-md-5">
            <label class="form-label">To</label>
            <input type="date" name="to" value="<?php echo h($to); ?>" class="form-control">
          </div>
          <div class="col-12 col-md-2 d-grid">
            <button class="btn btn-outline-primary">Filter</button>
          </div>
        </form>
      </div>
    </div>

    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Expense Records</div>
      <div class="table-responsive">
        <table class="table table-sm mb-0 align-middle">
          <thead>
            <tr>
              <th>Date</th>
              <th>Category</th>
              <th>Description</th>
              <th>Method</th>
              <th class="text-end">Amount</th>
              <th class="text-end">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$expenses): ?>
              <tr><td colspan="6" class="text-muted p-3">No expenses found.</td></tr>
            <?php else: foreach ($expenses as $e): ?>
              <?php
                $rowDay = date('Y-m-d', strtotime((string)$e['expense_date']));
                $isToday = ($rowDay === date('Y-m-d'));
                $canDirectEdit = $isAdmin || $isToday;
              ?>
              <tr>
                <td class="text-muted small"><?php echo h($e['expense_date']); ?></td>
                <td><?php echo h($e['category_name']); ?></td>
                <td><?php echo h($e['description'] ?: '-'); ?></td>
                <td><?php echo h($e['payment_method']); ?></td>
                <td class="text-end"><?php echo nf($e['amount']); ?></td>
                <td class="text-end">
                  <button type="button" class="btn btn-sm btn-outline-primary"
                          data-bs-toggle="modal" data-bs-target="#editExpenseModal"
                          data-id="<?php echo (int)$e['id']; ?>"
                          data-category="<?php echo (int)$e['category_id']; ?>"
                          data-amount="<?php echo h((string)$e['amount']); ?>"
                          data-method="<?php echo h($e['payment_method']); ?>"
                          data-desc="<?php echo h($e['description']); ?>"
                          data-date="<?php echo h(date('Y-m-d\TH:i', strtotime((string)$e['expense_date']))); ?>"
                          data-today="<?php echo $canDirectEdit ? '1' : '0'; ?>">Edit</button>

                  <?php if ($canDirectEdit): ?>
                    <form method="post" class="d-inline" onsubmit="return confirm('Delete this expense?');">
                      <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?php echo (int)$e['id']; ?>">
                      <button class="btn btn-sm btn-outline-danger">Delete</button>
                    </form>
                  <?php else: ?>
                    <span class="text-muted small">No delete</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="card shadow-sm mt-3">
      <div class="card-header fw-semibold">My Previous-Day Edit Requests</div>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <thead>
            <tr>
              <th>Time</th>
              <th>Expense ID</th>
              <th>Reason</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$myReqs): ?>
              <tr><td colspan="4" class="text-muted p-3">No edit requests yet.</td></tr>
            <?php else: foreach ($myReqs as $r): ?>
              <?php $sx = strtolower((string)$r['status']); $badge = $sx==='approved'?'success':($sx==='rejected'?'danger':'warning text-dark'); ?>
              <tr>
                <td class="text-muted small"><?php echo h($r['created_at']); ?></td>
                <td>#<?php echo (int)$r['expense_id']; ?></td>
                <td class="text-muted small"><?php echo h($r['reason']); ?></td>
                <td><span class="badge bg-<?php echo h($badge); ?>"><?php echo h($r['status']); ?></span></td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="editExpenseModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
        <input type="hidden" name="action" value="edit">
        <input type="hidden" name="id" id="edit_id">

        <div class="modal-header">
          <h5 class="modal-title">Edit Expense</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>

        <div class="modal-body">
          <div class="mb-2">
            <label class="form-label">Category</label>
            <select name="category_id" id="edit_category" class="form-select" required>
              <?php foreach ($cats as $c): ?>
                <option value="<?php echo (int)$c['id']; ?>"><?php echo h($c['name']); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mb-2">
            <label class="form-label">Amount</label>
            <input type="number" step="0.01" min="0" name="amount" id="edit_amount" class="form-control" required>
          </div>
          <div class="mb-2">
            <label class="form-label">Payment Method</label>
            <select name="payment_method" id="edit_method" class="form-select" required>
              <option>Cash</option><option>Mobile Money</option><option>Bank</option><option>Card</option>
            </select>
          </div>
          <div class="mb-2">
            <label class="form-label">Expense Date/Time</label>
            <input type="datetime-local" name="expense_date" id="edit_date" class="form-control" required>
          </div>
          <div class="mb-2">
            <label class="form-label">Description</label>
            <textarea name="description" id="edit_desc" class="form-control" rows="2"></textarea>
          </div>
          <div class="mb-2" id="edit_reason_wrap" style="display:none;">
            <label class="form-label">Reason for previous-day edit (required)</label>
            <textarea name="edit_reason" id="edit_reason" class="form-control" rows="2"></textarea>
          </div>
        </div>

        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
          <button class="btn btn-primary">Save</button>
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
    document.getElementById('edit_id').value = btn.getAttribute('data-id') || '';
    document.getElementById('edit_category').value = btn.getAttribute('data-category') || '';
    document.getElementById('edit_amount').value = btn.getAttribute('data-amount') || '';
    document.getElementById('edit_method').value = btn.getAttribute('data-method') || 'Cash';
    document.getElementById('edit_desc').value = btn.getAttribute('data-desc') || '';
    document.getElementById('edit_date').value = btn.getAttribute('data-date') || '';

    const isToday = btn.getAttribute('data-today') === '1';
    const wrap = document.getElementById('edit_reason_wrap');
    const input = document.getElementById('edit_reason');
    if (!isToday) {
      wrap.style.display = 'block';
      input.required = true;
    } else {
      wrap.style.display = 'none';
      input.required = false;
      input.value = '';
    }
  });
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
