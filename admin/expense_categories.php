<?php
// admin/expense_categories.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

require_login();
require_role('admin');

$base = rtrim($APP['base_url'] ?? '', '/');

// -------------------- CSRF --------------------
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// -------------------- Flash helpers --------------------
function flash_set(string $type, string $msg): void {
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}
function flash_get(): ?array {
    if (empty($_SESSION['flash'])) return null;
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

// -------------------- Handle POST (Add / Edit / Delete) --------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session. Try again.');
        header("Location: {$base}/admin/expense_categories.php");
        exit;
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'add') {
        $name = trim($_POST['name'] ?? '');
        if ($name === '') {
            flash_set('warning', 'Category name is required.');
        } else {
            $stmt = $mysqli->prepare("INSERT INTO expense_categories (name) VALUES (?)");
            $stmt->bind_param('s', $name);
            $stmt->execute();
            $stmt->close();
            flash_set('success', 'Category added.');
        }
    }

    if ($action === 'edit') {
        $id   = (int)($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        if ($id <= 0 || $name === '') {
            flash_set('warning', 'Invalid data.');
        } else {
            $stmt = $mysqli->prepare("UPDATE expense_categories SET name=? WHERE id=?");
            $stmt->bind_param('si', $name, $id);
            $stmt->execute();
            $stmt->close();
            flash_set('success', 'Category updated.');
        }
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $mysqli->prepare("DELETE FROM expense_categories WHERE id=?");
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
            flash_set('success', 'Category deleted.');
        }
    }

    header("Location: {$base}/admin/expense_categories.php");
    exit;
}

// -------------------- Fetch Categories --------------------
$res = $mysqli->query("SELECT id, name FROM expense_categories ORDER BY name ASC");
$categories = [];
if ($res) {
    while ($row = $res->fetch_assoc()) $categories[] = $row;
}

$page_title = "Expense Categories";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_admin.php';

$flash = flash_get();
?>

<div class="d-flex align-items-center justify-content-between mb-3">
  <h4 class="mb-0">Expense Categories</h4>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo htmlspecialchars($flash['type']); ?>">
    <?php echo htmlspecialchars($flash['msg']); ?>
  </div>
<?php endif; ?>

<div class="row g-3">
  <div class="col-12 col-md-4">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Add Category</div>
      <div class="card-body">
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
          <input type="hidden" name="action" value="add">

          <div class="mb-3">
            <label class="form-label">Category Name</label>
            <input type="text" name="name" class="form-control" required>
          </div>

          <button class="btn btn-primary w-100">Add Category</button>
        </form>
      </div>
    </div>
  </div>

  <div class="col-12 col-md-8">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Existing Categories</div>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <thead>
            <tr>
              <th>#</th>
              <th>Name</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$categories): ?>
              <tr><td colspan="3" class="text-muted p-3">No categories found.</td></tr>
            <?php else: foreach ($categories as $c): ?>
              <tr>
                <td><?php echo (int)$c['id']; ?></td>
                <td>
                  <form method="post" class="d-flex gap-2">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="edit">
                    <input type="hidden" name="id" value="<?php echo (int)$c['id']; ?>">
                    <input type="text" name="name" class="form-control form-control-sm"
                           value="<?php echo htmlspecialchars($c['name']); ?>" required>
                    <button class="btn btn-sm btn-outline-primary">Save</button>
                  </form>
                </td>
                <td class="text-end">
                  <form method="post" onsubmit="return confirm('Delete this category?');">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?php echo (int)$c['id']; ?>">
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

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
