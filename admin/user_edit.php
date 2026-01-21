<?php
// admin/user_edit.php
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

// -------------------- Get user --------------------
$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    header("Location: {$base}/admin/users.php");
    exit;
}

$stmt = $mysqli->prepare("SELECT id, full_name, username, role, is_active FROM users WHERE id=? LIMIT 1");
$stmt->bind_param('i', $id);
$stmt->execute();
$res = $stmt->get_result();
$user = $res ? $res->fetch_assoc() : null;
$stmt->close();

if (!$user) {
    flash_set('warning', 'User not found.');
    header("Location: {$base}/admin/users.php");
    exit;
}

// -------------------- Handle POST --------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session. Refresh and try again.');
        header("Location: {$base}/admin/user_edit.php?id={$id}");
        exit;
    }

    $action = $_POST['action'] ?? 'save';

    // Save details
    if ($action === 'save') {
        $full_name = trim($_POST['full_name'] ?? '');
        $username  = trim($_POST['username'] ?? '');
        $role      = trim($_POST['role'] ?? 'receptionist');
        $is_active = (int)($_POST['is_active'] ?? 1);

        $allowed_roles = ['admin', 'receptionist'];

        if ($full_name === '' || $username === '') {
            flash_set('warning', 'Full name and username are required.');
            header("Location: {$base}/admin/user_edit.php?id={$id}");
            exit;
        }

        if (!in_array($role, $allowed_roles, true)) {
            flash_set('warning', 'Invalid role selected.');
            header("Location: {$base}/admin/user_edit.php?id={$id}");
            exit;
        }

        // Ensure username is unique (excluding current user)
        $st2 = $mysqli->prepare("SELECT id FROM users WHERE username=? AND id<>? LIMIT 1");
        $st2->bind_param('si', $username, $id);
        $st2->execute();
        $rs2 = $st2->get_result();
        $exists = $rs2 && $rs2->num_rows > 0;
        $st2->close();

        if ($exists) {
            flash_set('warning', 'Username already in use.');
            header("Location: {$base}/admin/user_edit.php?id={$id}");
            exit;
        }

        $st3 = $mysqli->prepare("UPDATE users SET full_name=?, username=?, role=?, is_active=? WHERE id=? LIMIT 1");
        $st3->bind_param('sssii', $full_name, $username, $role, $is_active, $id);
        $st3->execute();
        $st3->close();

        flash_set('success', 'User updated.');
        header("Location: {$base}/admin/users.php");
        exit;
    }

    // Reset password
    if ($action === 'reset_password') {
        $password = (string)($_POST['password'] ?? '');

        if (strlen($password) < 6) {
            flash_set('warning', 'Password must be at least 6 characters.');
            header("Location: {$base}/admin/user_edit.php?id={$id}");
            exit;
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $st4 = $mysqli->prepare("UPDATE users SET password_hash=? WHERE id=? LIMIT 1");
        $st4->bind_param('si', $hash, $id);
        $st4->execute();
        $st4->close();

        flash_set('success', 'Password reset successfully.');
        header("Location: {$base}/admin/user_edit.php?id={$id}");
        exit;
    }

    // Disable user quickly
    if ($action === 'disable') {
        $st5 = $mysqli->prepare("UPDATE users SET is_active=0 WHERE id=? LIMIT 1");
        $st5->bind_param('i', $id);
        $st5->execute();
        $st5->close();

        flash_set('success', 'User disabled.');
        header("Location: {$base}/admin/users.php");
        exit;
    }
}

// Refresh user (in case of changes)
$stmt = $mysqli->prepare("SELECT id, full_name, username, role, is_active FROM users WHERE id=? LIMIT 1");
$stmt->bind_param('i', $id);
$stmt->execute();
$res = $stmt->get_result();
$user = $res ? $res->fetch_assoc() : $user;
$stmt->close();

// -------------------- Page --------------------
$page_title = "Edit User";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_admin.php';

$flash = flash_get();
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Edit User</h4>
    <small class="text-muted">Update user details, role and password.</small>
  </div>
  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/admin/users.php">Back</a>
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
      <div class="card-header fw-semibold">User Details</div>
      <div class="card-body">
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
          <input type="hidden" name="action" value="save">

          <div class="mb-3">
            <label class="form-label">Full Name</label>
            <input type="text" name="full_name" class="form-control" value="<?php echo h($user['full_name']); ?>" required>
          </div>

          <div class="mb-3">
            <label class="form-label">Username</label>
            <input type="text" name="username" class="form-control" value="<?php echo h($user['username']); ?>" required>
          </div>

          <div class="row g-2">
            <div class="col-12 col-md-6">
              <label class="form-label">Role</label>
              <select name="role" class="form-select">
                <option value="receptionist" <?php echo ($user['role']==='receptionist')?'selected':''; ?>>Receptionist</option>
                <option value="admin" <?php echo ($user['role']==='admin')?'selected':''; ?>>Admin</option>
              </select>
            </div>
            <div class="col-12 col-md-6">
              <label class="form-label">Status</label>
              <select name="is_active" class="form-select">
                <option value="1" <?php echo ((int)$user['is_active']===1)?'selected':''; ?>>Active</option>
                <option value="0" <?php echo ((int)$user['is_active']===0)?'selected':''; ?>>Disabled</option>
              </select>
            </div>
          </div>

          <button class="btn btn-primary w-100 mt-3">Save Changes</button>
        </form>
      </div>
    </div>
  </div>

  <div class="col-12 col-lg-5">
    <div class="card shadow-sm mb-3">
      <div class="card-header fw-semibold">Reset Password</div>
      <div class="card-body">
        <form method="post" onsubmit="return confirm('Reset password for this user?');">
          <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
          <input type="hidden" name="action" value="reset_password">

          <div class="mb-3">
            <label class="form-label">New Password</label>
            <input type="password" name="password" class="form-control" minlength="6" required>
          </div>

          <button class="btn btn-outline-primary w-100">Reset Password</button>
        </form>
      </div>
    </div>

    <div class="card shadow-sm">
      <div class="card-header fw-semibold text-danger">Danger Zone</div>
      <div class="card-body">
        <form method="post" onsubmit="return confirm('Disable this user?');">
          <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
          <input type="hidden" name="action" value="disable">
          <button class="btn btn-outline-danger w-100">Disable User</button>
        </form>
        <div class="small text-muted mt-2">
          Disabling prevents login but keeps records for transparency.
        </div>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
