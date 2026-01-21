<?php
// admin/services.php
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

$base     = rtrim($APP['base_url'] ?? '', '/');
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

// -------------------- POST handlers --------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session. Refresh and try again.');
        header("Location: {$base}/admin/services.php");
        exit;
    }

    $action = $_POST['action'] ?? '';

    // ADD
    if ($action === 'add') {
        $name  = trim($_POST['name'] ?? '');
        $price = (float)($_POST['price'] ?? 0);

        if ($name === '' || $price <= 0) {
            flash_set('warning', 'Service name and valid price are required.');
        } else {
            $stmt = $mysqli->prepare("INSERT INTO services (name, price, is_active) VALUES (?, ?, 1)");
            $stmt->bind_param('sd', $name, $price);
            $stmt->execute();
            $stmt->close();
            flash_set('success', 'Service added.');
        }

        header("Location: {$base}/admin/services.php");
        exit;
    }

    // EDIT
    if ($action === 'edit') {
        $id    = (int)($_POST['id'] ?? 0);
        $name  = trim($_POST['name'] ?? '');
        $price = (float)($_POST['price'] ?? 0);
        $is_active = (int)($_POST['is_active'] ?? 1);

        if ($id <= 0 || $name === '' || $price <= 0) {
            flash_set('warning', 'Invalid data for update.');
        } else {
            $stmt = $mysqli->prepare("UPDATE services SET name=?, price=?, is_active=? WHERE id=? LIMIT 1");
            $stmt->bind_param('sdii', $name, $price, $is_active, $id);
            $stmt->execute();
            $stmt->close();
            flash_set('success', 'Service updated.');
        }

        header("Location: {$base}/admin/services.php");
        exit;
    }

    // DELETE (soft delete: disable)
    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);

        if ($id <= 0) {
            flash_set('warning', 'Invalid service ID.');
        } else {
            // Do NOT hard delete; receipts may reference service_id
            $stmt = $mysqli->prepare("UPDATE services SET is_active=0 WHERE id=? LIMIT 1");
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
            flash_set('success', 'Service disabled (not deleted).');
        }

        header("Location: {$base}/admin/services.php");
        exit;
    }
}

// -------------------- Fetch services --------------------
$services = [];
$res = $mysqli->query("SELECT id, name, price, is_active FROM services ORDER BY name ASC");
if ($res) {
    while ($r = $res->fetch_assoc()) $services[] = $r;
}

// -------------------- Page --------------------
$page_title = "Services";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_admin.php';

$flash = flash_get();
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Services</h4>
    <small class="text-muted">Manage sauna service list and prices (used by receipts).</small>
  </div>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo htmlspecialchars($flash['type']); ?>">
    <?php echo htmlspecialchars($flash['msg']); ?>
  </div>
<?php endif; ?>

<div class="row g-3">
  <!-- Add -->
  <div class="col-12 col-lg-4">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Add Service</div>
      <div class="card-body">
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
          <input type="hidden" name="action" value="add">

          <div class="mb-3">
            <label class="form-label">Service Name</label>
            <input type="text" name="name" class="form-control" placeholder="e.g. Sauna Session" required>
          </div>

          <div class="mb-3">
            <label class="form-label">Price (<?php echo htmlspecialchars($currency); ?>)</label>
            <input type="number" step="0.01" min="0" name="price" class="form-control" required>
          </div>

          <button class="btn btn-primary w-100">Add Service</button>
        </form>
      </div>
    </div>
  </div>

  <!-- List -->
  <div class="col-12 col-lg-8">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Service List</div>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <thead>
            <tr>
              <th>#</th>
              <th>Name</th>
              <th class="text-end">Price</th>
              <th>Status</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$services): ?>
              <tr><td colspan="5" class="text-muted p-3">No services found.</td></tr>
            <?php else: foreach ($services as $s): ?>
              <tr>
                <td><?php echo (int)$s['id']; ?></td>

                <td>
                  <form method="post" class="d-flex gap-2">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="edit">
                    <input type="hidden" name="id" value="<?php echo (int)$s['id']; ?>">

                    <input type="text" name="name" class="form-control form-control-sm"
                           value="<?php echo htmlspecialchars($s['name']); ?>" required>
                </td>

                <td class="text-end">
                    <input type="number" step="0.01" min="0" name="price" class="form-control form-control-sm text-end"
                           value="<?php echo htmlspecialchars((string)$s['price']); ?>" required>
                </td>

                <td>
                    <select name="is_active" class="form-select form-select-sm">
                      <option value="1" <?php echo ((int)$s['is_active'] === 1) ? 'selected' : ''; ?>>Active</option>
                      <option value="0" <?php echo ((int)$s['is_active'] === 0) ? 'selected' : ''; ?>>Disabled</option>
                    </select>
                </td>

                <td class="text-end">
                    <button class="btn btn-sm btn-outline-primary">Save</button>
                  </form>

                  <form method="post" class="d-inline" onsubmit="return confirm('Disable this service?');">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?php echo (int)$s['id']; ?>">
                    <button class="btn btn-sm btn-outline-danger">Disable</button>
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
