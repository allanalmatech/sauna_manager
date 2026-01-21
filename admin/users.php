<?php
// admin/users.php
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

function h($s): string { return htmlspecialchars((string)$s); }

// -------------------- Quick actions (POST) --------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session. Refresh and try again.');
        header("Location: {$base}/admin/users.php");
        exit;
    }

    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    if ($id <= 0) {
        flash_set('warning', 'Invalid user ID.');
        header("Location: {$base}/admin/users.php");
        exit;
    }

    // Prevent admin disabling self (optional safety)
    $me = (int)($_SESSION['user_id'] ?? 0);
    if ($action === 'disable' && $id === $me) {
        flash_set('warning', 'You cannot disable your own account.');
        header("Location: {$base}/admin/users.php");
        exit;
    }

    if ($action === 'disable') {
        $stmt = $mysqli->prepare("UPDATE users SET is_active=0 WHERE id=? LIMIT 1");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();

        flash_set('success', 'User disabled.');
        header("Location: {$base}/admin/users.php");
        exit;
    }

    if ($action === 'enable') {
        $stmt = $mysqli->prepare("UPDATE users SET is_active=1 WHERE id=? LIMIT 1");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();

        flash_set('success', 'User enabled.');
        header("Location: {$base}/admin/users.php");
        exit;
    }
}

// -------------------- Filters --------------------
$q = trim($_GET['q'] ?? '');
$role = trim($_GET['role'] ?? 'all'); // all | admin | receptionist
$status = trim($_GET['status'] ?? 'all'); // all | active | disabled

$where = "WHERE 1=1";
$types = "";
$params = [];

if ($q !== '') {
    $where .= " AND (full_name LIKE ? OR username LIKE ?)";
    $types .= "ss";
    $like = "%" . $q . "%";
    $params[] = $like;
    $params[] = $like;
}
if ($role === 'admin' || $role === 'receptionist') {
    $where .= " AND role = ?";
    $types .= "s";
    $params[] = $role;
}
if ($status === 'active') {
    $where .= " AND is_active = 1";
} elseif ($status === 'disabled') {
    $where .= " AND is_active = 0";
}

// -------------------- Pagination --------------------
$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 15;
$offset = ($page - 1) * $per_page;

$countSql = "SELECT COUNT(*) AS cnt FROM users {$where}";
$stc = $mysqli->prepare($countSql);
if ($types !== '') $stc->bind_param($types, ...$params);
$stc->execute();
$rsc = $stc->get_result();
$total_rows = (int)(($rsc ? $rsc->fetch_assoc()['cnt'] : 0));
$stc->close();

$total_pages = (int)ceil($total_rows / $per_page);

$sql = "
SELECT id, full_name, username, role, is_active, created_at
FROM users
{$where}
ORDER BY created_at DESC, id DESC
LIMIT {$per_page} OFFSET {$offset}
";
$st = $mysqli->prepare($sql);
if ($types !== '') $st->bind_param($types, ...$params);
$st->execute();
$rs = $st->get_result();

$rows = [];
if ($rs) while ($r = $rs->fetch_assoc()) $rows[] = $r;
$st->close();

$page_title = "Users";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_admin.php';

$flash = flash_get();

function build_url(array $extra): string {
    $params = $_GET;
    foreach ($extra as $k => $v) $params[$k] = $v;
    return '?' . http_build_query($params);
}
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Users</h4>
    <small class="text-muted">Manage admin and receptionist accounts.</small>
  </div>
  <div>
    <a class="btn btn-primary" href="<?php echo $base; ?>/admin/user_add.php">+ Add User</a>
  </div>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo h($flash['type']); ?>">
    <?php echo h($flash['msg']); ?>
  </div>
<?php endif; ?>

<div class="card shadow-sm mb-3">
  <div class="card-body">
    <form class="row g-2 align-items-end" method="get">
      <div class="col-12 col-md-5">
        <label class="form-label">Search</label>
        <input name="q" class="form-control" value="<?php echo h($q); ?>" placeholder="name or username">
      </div>
      <div class="col-6 col-md-3">
        <label class="form-label">Role</label>
        <select name="role" class="form-select">
          <option value="all" <?php echo $role==='all'?'selected':''; ?>>All</option>
          <option value="admin" <?php echo $role==='admin'?'selected':''; ?>>Admin</option>
          <option value="receptionist" <?php echo $role==='receptionist'?'selected':''; ?>>Receptionist</option>
        </select>
      </div>
      <div class="col-6 col-md-2">
        <label class="form-label">Status</label>
        <select name="status" class="form-select">
          <option value="all" <?php echo $status==='all'?'selected':''; ?>>All</option>
          <option value="active" <?php echo $status==='active'?'selected':''; ?>>Active</option>
          <option value="disabled" <?php echo $status==='disabled'?'selected':''; ?>>Disabled</option>
        </select>
      </div>
      <div class="col-12 col-md-2 d-grid">
        <button class="btn btn-outline-primary">Filter</button>
      </div>
    </form>

    <div class="text-muted small mt-2">
      Showing <b><?php echo (int)$total_rows; ?></b> user(s)
    </div>
  </div>
</div>

<div class="card shadow-sm">
  <div class="card-header fw-semibold">User List</div>
  <div class="table-responsive">
    <table class="table table-sm mb-0">
      <thead>
        <tr>
          <th>Name</th>
          <th>Username</th>
          <th>Role</th>
          <th>Status</th>
          <th>Created</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="6" class="text-muted p-3">No users found.</td></tr>
        <?php else: foreach ($rows as $u): ?>
          <tr>
            <td class="fw-semibold"><?php echo h($u['full_name']); ?></td>
            <td class="text-muted"><?php echo h($u['username']); ?></td>
            <td>
              <span class="badge bg-<?php echo ($u['role']==='admin') ? 'primary' : 'secondary'; ?>">
                <?php echo h($u['role']); ?>
              </span>
            </td>
            <td>
              <span class="badge bg-<?php echo ((int)$u['is_active']===1) ? 'success' : 'danger'; ?>">
                <?php echo ((int)$u['is_active']===1) ? 'Active' : 'Disabled'; ?>
              </span>
            </td>
            <td class="text-muted small"><?php echo h($u['created_at']); ?></td>
            <td class="text-end">
              <a class="btn btn-sm btn-outline-primary"
                 href="<?php echo $base; ?>/admin/user_edit.php?id=<?php echo (int)$u['id']; ?>">
                 Edit
              </a>

              <?php if ((int)$u['is_active'] === 1): ?>
                <form method="post" class="d-inline" onsubmit="return confirm('Disable this user?');">
                  <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                  <input type="hidden" name="action" value="disable">
                  <input type="hidden" name="id" value="<?php echo (int)$u['id']; ?>">
                  <button class="btn btn-sm btn-outline-danger">Disable</button>
                </form>
              <?php else: ?>
                <form method="post" class="d-inline" onsubmit="return confirm('Enable this user?');">
                  <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                  <input type="hidden" name="action" value="enable">
                  <input type="hidden" name="id" value="<?php echo (int)$u['id']; ?>">
                  <button class="btn btn-sm btn-outline-success">Enable</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>

  <?php if ($total_pages > 1): ?>
    <div class="card-body">
      <nav>
        <ul class="pagination mb-0">
          <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
            <a class="page-link" href="<?php echo build_url(['page' => max(1, $page - 1)]); ?>">Prev</a>
          </li>

          <?php
            $start = max(1, $page - 2);
            $end   = min($total_pages, $page + 2);
            for ($p = $start; $p <= $end; $p++):
          ?>
            <li class="page-item <?php echo $p === $page ? 'active' : ''; ?>">
              <a class="page-link" href="<?php echo build_url(['page' => $p]); ?>"><?php echo $p; ?></a>
            </li>
          <?php endfor; ?>

          <li class="page-item <?php echo $page >= $total_pages ? 'disabled' : ''; ?>">
            <a class="page-link" href="<?php echo build_url(['page' => min($total_pages, $page + 1)]); ?>">Next</a>
          </li>
        </ul>
      </nav>
    </div>
  <?php endif; ?>

</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
