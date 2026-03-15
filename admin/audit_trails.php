<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

require_login();
require_role('admin');

date_default_timezone_set($APP['timezone'] ?? 'Africa/Kampala');

function h($s): string { return htmlspecialchars((string)$s); }

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function flash_set_local(string $type, string $msg): void {
    $_SESSION['audit_flash'] = ['type' => $type, 'msg' => $msg];
}

function flash_get_local(): ?array {
    if (empty($_SESSION['audit_flash'])) return null;
    $f = $_SESSION['audit_flash'];
    unset($_SESSION['audit_flash']);
    return $f;
}

function decode_details(string $raw): array {
    if ($raw === '') return [];
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}

function friendly_route(string $route): string {
    $route = trim($route);
    if ($route === '') return 'System';
    $map = [
        '/login.php' => 'Login Page',
        '/logout.php' => 'Logout',
        '/admin/products.php' => 'Admin Products',
        '/reception/products_entry.php' => 'Reception Product Entry',
        '/reception/manage_stock.php' => 'Reception Manage Stock',
        '/reception/new_sale.php' => 'Reception POS',
        '/reception/new_receipt.php' => 'Reception New Receipt',
        '/admin/receipts.php' => 'Admin Receipts',
        '/admin/dashboard.php' => 'Admin Dashboard',
        '/admin/reports.php' => 'Admin Reports',
    ];
    return $map[$route] ?? $route;
}

function activity_text(string $action, array $d): array {
    if ($action === 'auth:login') {
        $u = (string)($d['username'] ?? 'user');
        return ["Logged in", "{$u} signed in to the system"];
    }
    if ($action === 'auth:logout') {
        $u = (string)($d['username'] ?? 'user');
        return ["Logged out", "{$u} signed out of the system"];
    }

    $route = friendly_route((string)($d['route'] ?? ''));
    $method = (string)($d['method'] ?? '');
    $post = isset($d['post']) && is_array($d['post']) ? $d['post'] : [];
    $postAction = strtolower(trim((string)($post['action'] ?? '')));

    if ($postAction !== '') {
        $labelMap = [
            'add' => 'Added a record',
            'edit' => 'Edited a record',
            'delete' => 'Deleted/disabled a record',
            'adjust_stock' => 'Adjusted stock',
            'approve_request' => 'Approved request',
            'reject_request' => 'Declined request',
            'approve_stock_request' => 'Approved stock request',
            'reject_stock_request' => 'Declined stock request',
            'bulk_product_decision' => 'Processed bulk product approvals',
            'bulk_stock_decision' => 'Processed bulk stock approvals',
            'set_product_approval_pin' => 'Updated approval PIN',
            'add_entry' => 'Submitted new product entry',
            'edit_entry' => 'Submitted product edit',
            'request_stock_adjust' => 'Submitted stock request',
            'restock_item' => 'Submitted re-stock',
            'bulk_stock_request_decision' => 'Processed bulk stock requests',
            'delete_stock_request' => 'Deleted rejected stock request',
        ];
        $title = $labelMap[$postAction] ?? ('Submitted action: ' . $postAction);
        return [$title, $route];
    }

    if (str_starts_with($action, 'request:')) {
        $title = $method !== '' ? ($method . ' request') : 'Action request';
        return [$title, $route];
    }

    return [$action, $route];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set_local('danger', 'Invalid session token. Refresh and try again.');
        header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'audit_trails.php'));
        exit;
    }

    $action = (string)($_POST['action'] ?? '');
    if ($action === 'clear_logs_range') {
        $clearFrom = trim((string)($_POST['clear_from'] ?? ''));
        $clearTo = trim((string)($_POST['clear_to'] ?? ''));
        $confirm = (string)($_POST['confirm_clear'] ?? '');

        if ($confirm !== 'yes') {
            flash_set_local('warning', 'Tick confirmation before clearing logs.');
            header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'audit_trails.php'));
            exit;
        }

        if ($clearFrom === '' || $clearTo === '') {
            flash_set_local('warning', 'Select a valid date range to clear logs.');
            header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'audit_trails.php'));
            exit;
        }

        $fromDT = $clearFrom . ' 00:00:00';
        $toDT = $clearTo . ' 23:59:59';
        if (strtotime($fromDT) === false || strtotime($toDT) === false || $fromDT > $toDT) {
            flash_set_local('warning', 'Invalid clear range.');
            header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'audit_trails.php'));
            exit;
        }

        $stDel = $mysqli->prepare("DELETE FROM audit_logs WHERE created_at BETWEEN ? AND ?");
        if ($stDel) {
            $stDel->bind_param('ss', $fromDT, $toDT);
            $stDel->execute();
            $deleted = (int)$stDel->affected_rows;
            $stDel->close();
            flash_set_local('success', "Cleared {$deleted} audit log entries.");
        } else {
            flash_set_local('danger', 'Failed to clear audit logs.');
        }

        header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'audit_trails.php'));
        exit;
    }
}

$range = strtolower(trim((string)($_GET['range'] ?? 'day')));
$allowedRange = ['day', 'week', 'custom'];
if (!in_array($range, $allowedRange, true)) $range = 'day';

$today = date('Y-m-d');
$from = $_GET['from'] ?? $today;
$to = $_GET['to'] ?? $today;

if ($range === 'day') {
    $from = $today;
    $to = $today;
} elseif ($range === 'week') {
    $from = date('Y-m-d', strtotime('monday this week'));
    $to = date('Y-m-d');
}

$userId = (int)($_GET['user_id'] ?? 0);
$actionQ = trim((string)($_GET['action_q'] ?? ''));

$fromDT = $from . ' 00:00:00';
$toDT = $to . ' 23:59:59';

$users = [];
$rsUsers = $mysqli->query("SELECT id, full_name, username, role FROM users ORDER BY full_name ASC");
if ($rsUsers) while ($u = $rsUsers->fetch_assoc()) $users[] = $u;

$where = "WHERE a.created_at BETWEEN ? AND ?";
$types = 'ss';
$params = [$fromDT, $toDT];

if ($userId > 0) {
    $where .= " AND a.user_id = ?";
    $types .= 'i';
    $params[] = $userId;
}

if ($actionQ !== '') {
    $where .= " AND (a.action LIKE ? OR a.details LIKE ?)";
    $types .= 'ss';
    $params[] = '%' . $actionQ . '%';
    $params[] = '%' . $actionQ . '%';
}

$sql = "SELECT a.id, a.user_id, a.action, a.details, a.created_at,
        u.full_name, u.username, u.role
    FROM audit_logs a
    LEFT JOIN users u ON u.id = a.user_id
    {$where}
    ORDER BY a.id DESC
    LIMIT 1000";

$rows = [];
$st = $mysqli->prepare($sql);
if ($st) {
    $st->bind_param($types, ...$params);
    $st->execute();
    $rs = $st->get_result();
    if ($rs) while ($r = $rs->fetch_assoc()) $rows[] = $r;
    $st->close();
}

$summary = ['total' => 0];
$st2 = $mysqli->prepare("SELECT COUNT(*) AS total FROM audit_logs a {$where}");
if ($st2) {
    $st2->bind_param($types, ...$params);
    $st2->execute();
    $rs2 = $st2->get_result();
    $summary = $rs2 ? ($rs2->fetch_assoc() ?: ['total' => 0]) : ['total' => 0];
    $st2->close();
}

$page_title = 'Audit Trails';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_admin.php';

$flash = flash_get_local();
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Audit Trail Reports</h4>
    <small class="text-muted">High-level activity log by user, day, week, or timeframe.</small>
  </div>
  <div class="d-flex align-items-center gap-2">
    <span class="badge bg-primary">Total: <?php echo (int)$summary['total']; ?></span>
    <button class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#clearLogsModal">Clear Old Logs</button>
  </div>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo h($flash['type']); ?> mb-3"><?php echo h($flash['msg']); ?></div>
<?php endif; ?>

<div class="modal fade" id="clearLogsModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title text-danger">Clear Old Logs</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <form method="post" id="clearLogsForm" onsubmit="return confirm('This will permanently delete selected audit logs. Continue?');">
          <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
          <input type="hidden" name="action" value="clear_logs_range">

          <div class="mb-2">
            <label class="form-label">From</label>
            <input type="date" name="clear_from" class="form-control" required>
          </div>

          <div class="mb-2">
            <label class="form-label">To</label>
            <input type="date" name="clear_to" class="form-control" required>
          </div>

          <div class="form-check mt-2">
            <input class="form-check-input" type="checkbox" name="confirm_clear" value="yes" id="confirmClearLogs" required>
            <label class="form-check-label" for="confirmClearLogs">I understand this permanently deletes logs in this range.</label>
          </div>
        </form>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" form="clearLogsForm" class="btn btn-danger">Clear Logs</button>
      </div>
    </div>
  </div>
</div>

<div class="card shadow-sm mb-3">
  <div class="card-body">
    <form method="get" class="row g-2 align-items-end">
      <div class="col-12 col-md-2">
        <label class="form-label">Range</label>
        <select name="range" class="form-select">
          <option value="day" <?php echo $range === 'day' ? 'selected' : ''; ?>>Per Day</option>
          <option value="week" <?php echo $range === 'week' ? 'selected' : ''; ?>>Per Week</option>
          <option value="custom" <?php echo $range === 'custom' ? 'selected' : ''; ?>>Timeframe</option>
        </select>
      </div>

      <div class="col-12 col-md-2">
        <label class="form-label">From</label>
        <input type="date" name="from" class="form-control" value="<?php echo h($from); ?>">
      </div>

      <div class="col-12 col-md-2">
        <label class="form-label">To</label>
        <input type="date" name="to" class="form-control" value="<?php echo h($to); ?>">
      </div>

      <div class="col-12 col-md-3">
        <label class="form-label">User</label>
        <select name="user_id" class="form-select">
          <option value="0">All Users</option>
          <?php foreach ($users as $u): ?>
            <option value="<?php echo (int)$u['id']; ?>" <?php echo $userId === (int)$u['id'] ? 'selected' : ''; ?>>
              <?php echo h($u['full_name'] . ' (' . $u['username'] . ' - ' . $u['role'] . ')'); ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="col-12 col-md-2">
        <label class="form-label">Activity Keyword</label>
        <input name="action_q" class="form-control" placeholder="e.g. login, stock, product" value="<?php echo h($actionQ); ?>">
      </div>

      <div class="col-12 col-md-1 d-grid">
        <button class="btn btn-primary">Filter</button>
      </div>
    </form>
  </div>
</div>

<div class="card shadow-sm">
  <div class="card-header fw-semibold">Audit Entries</div>
  <div class="table-responsive">
    <table class="table table-sm mb-0 align-middle">
      <thead>
        <tr>
          <th style="width:140px;">Time</th>
          <th style="width:220px;">User</th>
          <th style="width:260px;">Activity</th>
          <th>Context</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="4" class="text-muted p-3">No audit entries found for selected filters.</td></tr>
        <?php else: foreach ($rows as $r): ?>
          <?php
            $details = decode_details((string)$r['details']);
            [$title, $ctx] = activity_text((string)$r['action'], $details);
          ?>
          <tr>
            <td class="text-muted small"><?php echo h($r['created_at']); ?></td>
            <td>
              <div class="fw-semibold"><?php echo h($r['full_name'] ?: 'Unknown'); ?></div>
              <div class="small text-muted"><?php echo h(($r['username'] ?? '-') . ' | ' . ($r['role'] ?? '-')); ?></div>
            </td>
            <td>
              <div class="fw-semibold"><?php echo h($title); ?></div>
              <div class="small text-muted"><?php echo h((string)$r['action']); ?></div>
            </td>
            <td>
              <div><?php echo h($ctx); ?></div>
              <?php if (!empty($details['ip'])): ?>
                <div class="small text-muted">IP: <?php echo h((string)$details['ip']); ?></div>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
