<?php
// admin/user_add.php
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

// -------------------- Handle POST --------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session. Refresh and try again.');
        header("Location: {$base}/admin/user_add.php");
        exit;
    }

    $full_name = trim($_POST['full_name'] ?? '');
    $username  = trim($_POST['username'] ?? '');
    $password  = (string)($_POST['password'] ?? '');
    $role      = trim($_POST['role'] ?? 'receptionist');
    $is_active = (int)($_POST['is_active'] ?? 1);

    $allowed_roles = ['admin', 'receptionist'];

    if ($full_name === '' || $username === '' || $password === '') {
        flash_set('warning', 'Full name, username and password are required.');
        header("Location: {$base}/admin/user_add.php");
        exit;
    }

    if (!in_array($role, $allowed_roles, true)) {
        flash_set('warning', 'Invalid role selected.');
        header("Location: {$base}/admin/user_add.php");
        exit;
    }

    if (strlen($password) < 6) {
        flash_set('warning', 'Password must be at least 6 characters.');
        header("Location: {$base}/admin/user_add.php");
        exit;
    }

    // Check username exists
    $stmt = $mysqli->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $res = $stmt->get_result();
    $exists = $res && $res->num_rows > 0;
    $stmt->close();

    if ($exists) {
        flash_set('warning', 'Username already exists. Choose another.');
        header("Location: {$base}/admin/user_add.php");
        exit;
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);

    $stmt = $mysqli->prepare("
        INSERT INTO users (full_name, username, password_hash, role, is_active)
        VALUES (?, ?, ?, ?, ?)
    ");
    $stmt->bind_param('ssssi', $full_name, $username, $hash, $role, $is_active);
    $stmt->execute();
    $stmt->close();

    flash_set('success', 'User created successfully.');
    header("Location: {$base}/admin/users.php");
    exit;
}

// -------------------- Page --------------------
$page_title = "Add User";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_admin.php';

$flash = flash_get();
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Add User</h4>
    <small class="text-muted">Create admin or receptionist accounts.</small>
  </div>
  <div>
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/admin/users.php">Back to Users</a>
  </div>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo h($flash['type']); ?>">
    <?php echo h($flash['msg']); ?>
  </div>
<?php endif; ?>

<div class="row justify-content-center">
  <div class="col-12 col-lg-7 col-xl-6">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">User Details</div>
      <div class="card-body">
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">

          <div class="mb-3">
            <label class="form-label">Full Name</label>
            <input type="text" name="full_name" class="form-control" required>
          </div>

          <div class="mb-3">
            <label class="form-label">Username</label>
            <input type="text" name="username" class="form-control" required>
          </div>

          <div class="mb-3">
            <label class="form-label">Password</label>
            <input type="password" name="password" class="form-control" required minlength="6">
            <div class="form-text">Minimum 6 characters.</div>
          </div>

          <div class="row g-2">
            <div class="col-12 col-md-6">
              <label class="form-label">Role</label>
              <select name="role" class="form-select" required>
                <option value="receptionist">Receptionist</option>
                <option value="admin">Admin</option>
              </select>
            </div>

            <div class="col-12 col-md-6">
              <label class="form-label">Status</label>
              <select name="is_active" class="form-select" required>
                <option value="1">Active</option>
                <option value="0">Disabled</option>
              </select>
            </div>
          </div>

          <button class="btn btn-primary w-100 mt-3">Create User</button>
        </form>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
