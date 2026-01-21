<?php
// admin/products.php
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

function h($s): string { return htmlspecialchars((string)$s); }
function nf($n): string { return number_format((float)$n, 0); }

// -------------------- POST handlers --------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session. Refresh and try again.');
        header("Location: {$base}/admin/products.php");
        exit;
    }

    $action = $_POST['action'] ?? '';

    // ADD
    if ($action === 'add') {
        $name  = trim($_POST['name'] ?? '');
        $sku   = trim($_POST['sku'] ?? '');
        $price = (float)($_POST['price'] ?? 0);
        $cost  = (float)($_POST['cost'] ?? 0);
        $stock = (int)($_POST['stock_qty'] ?? 0);
        $active = (int)($_POST['is_active'] ?? 1);

        if ($name === '' || $price <= 0) {
            flash_set('warning', 'Product name and selling price are required.');
        } else {
            $stmt = $mysqli->prepare("
                INSERT INTO products (name, sku, price, cost, stock_qty, is_active)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->bind_param('ssddii', $name, $sku, $price, $cost, $stock, $active);
            $stmt->execute();
            $stmt->close();
            flash_set('success', 'Product added.');
        }

        header("Location: {$base}/admin/products.php");
        exit;
    }

    // EDIT
    if ($action === 'edit') {
        $id    = (int)($_POST['id'] ?? 0);
        $name  = trim($_POST['name'] ?? '');
        $sku   = trim($_POST['sku'] ?? '');
        $price = (float)($_POST['price'] ?? 0);
        $cost  = (float)($_POST['cost'] ?? 0);
        $stock = (int)($_POST['stock_qty'] ?? 0);
        $active = (int)($_POST['is_active'] ?? 1);

        if ($id <= 0 || $name === '' || $price <= 0) {
            flash_set('warning', 'Invalid product data.');
        } else {
            $stmt = $mysqli->prepare("
                UPDATE products
                SET name=?, sku=?, price=?, cost=?, stock_qty=?, is_active=?
                WHERE id=?
                LIMIT 1
            ");
            $stmt->bind_param('ssddiii', $name, $sku, $price, $cost, $stock, $active, $id);
            $stmt->execute();
            $stmt->close();
            flash_set('success', 'Product updated.');
        }

        header("Location: {$base}/admin/products.php");
        exit;
    }

    // DELETE (soft disable)
    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            flash_set('warning', 'Invalid product ID.');
        } else {
            $stmt = $mysqli->prepare("UPDATE products SET is_active=0 WHERE id=? LIMIT 1");
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
            flash_set('success', 'Product disabled (not deleted).');
        }
        header("Location: {$base}/admin/products.php");
        exit;
    }

    // STOCK ADJUST
    if ($action === 'adjust_stock') {
        $id = (int)($_POST['id'] ?? 0);
        $delta = (int)($_POST['delta'] ?? 0);
        $note = trim($_POST['note'] ?? '');

        if ($id <= 0 || $delta === 0) {
            flash_set('warning', 'Invalid stock adjustment.');
        } else {
            // Update product stock
            $stmt = $mysqli->prepare("UPDATE products SET stock_qty = stock_qty + ? WHERE id=? LIMIT 1");
            $stmt->bind_param('ii', $delta, $id);
            $stmt->execute();
            $stmt->close();

            // Optional: log stock movement if table exists
            // $uid = (int)($_SESSION['user_id'] ?? 0);
            // $st2 = $mysqli->prepare("INSERT INTO stock_movements (product_id, change_qty, note, moved_by) VALUES (?,?,?,?)");
            // $st2->bind_param('iisi', $id, $delta, $note, $uid);
            // $st2->execute();
            // $st2->close();

            flash_set('success', 'Stock adjusted.');
        }
        header("Location: {$base}/admin/products.php");
        exit;
    }
}

// -------------------- Filters --------------------
$q = trim($_GET['q'] ?? '');
$show = $_GET['show'] ?? 'active'; // active | all | disabled

$where = "WHERE 1=1";
$types = "";
$params = [];

if ($q !== '') {
    $where .= " AND (name LIKE ? OR sku LIKE ?)";
    $types .= "ss";
    $like = "%" . $q . "%";
    $params[] = $like;
    $params[] = $like;
}
if ($show === 'active') {
    $where .= " AND is_active=1";
} elseif ($show === 'disabled') {
    $where .= " AND is_active=0";
}

// -------------------- Fetch products --------------------
$sql = "
SELECT id, name, sku, price, cost, stock_qty, is_active
FROM products
{$where}
ORDER BY name ASC
";

$stmt = $mysqli->prepare($sql);
if ($types !== '') $stmt->bind_param($types, ...$params);
$stmt->execute();
$res = $stmt->get_result();

$products = [];
if ($res) while ($r = $res->fetch_assoc()) $products[] = $r;
$stmt->close();

// -------------------- Page --------------------
$page_title = "Products";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_admin.php';

$flash = flash_get();
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Products</h4>
    <small class="text-muted">Manage drinks & sauna items (pricing + stock).</small>
  </div>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo h($flash['type']); ?>">
    <?php echo h($flash['msg']); ?>
  </div>
<?php endif; ?>

<div class="row g-3">
  <!-- Add product -->
  <div class="col-12 col-lg-4">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Add Product</div>
      <div class="card-body">
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
          <input type="hidden" name="action" value="add">

          <div class="mb-2">
            <label class="form-label">Name</label>
            <input name="name" class="form-control" required>
          </div>

          <div class="mb-2">
            <label class="form-label">SKU (optional)</label>
            <input name="sku" class="form-control" placeholder="e.g. DRINK-001">
          </div>

          <div class="row g-2">
            <div class="col-6">
              <label class="form-label">Price (<?php echo h($currency); ?>)</label>
              <input type="number" step="0.01" min="0" name="price" class="form-control" required>
            </div>
            <div class="col-6">
              <label class="form-label">Cost (optional)</label>
              <input type="number" step="0.01" min="0" name="cost" class="form-control">
            </div>
          </div>

          <div class="row g-2 mt-1">
            <div class="col-6">
              <label class="form-label">Opening Stock</label>
              <input type="number" name="stock_qty" class="form-control" value="0">
            </div>
            <div class="col-6">
              <label class="form-label">Status</label>
              <select name="is_active" class="form-select">
                <option value="1">Active</option>
                <option value="0">Disabled</option>
              </select>
            </div>
          </div>

          <button class="btn btn-primary w-100 mt-3">Add Product</button>
        </form>
      </div>
    </div>
  </div>

  <!-- List -->
  <div class="col-12 col-lg-8">
    <div class="card shadow-sm mb-3">
      <div class="card-body">
        <form class="row g-2 align-items-end" method="get">
          <div class="col-12 col-md-6">
            <label class="form-label">Search</label>
            <input name="q" class="form-control" value="<?php echo h($q); ?>" placeholder="name or sku">
          </div>
          <div class="col-12 col-md-4">
            <label class="form-label">Show</label>
            <select name="show" class="form-select">
              <option value="active" <?php echo $show==='active'?'selected':''; ?>>Active</option>
              <option value="all" <?php echo $show==='all'?'selected':''; ?>>All</option>
              <option value="disabled" <?php echo $show==='disabled'?'selected':''; ?>>Disabled</option>
            </select>
          </div>
          <div class="col-12 col-md-2 d-grid">
            <button class="btn btn-outline-primary">Filter</button>
          </div>
        </form>
      </div>
    </div>

    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Product List</div>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <thead>
            <tr>
              <th>Name</th>
              <th>SKU</th>
              <th class="text-end">Price</th>
              <th class="text-end">Stock</th>
              <th>Status</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$products): ?>
              <tr><td colspan="6" class="text-muted p-3">No products found.</td></tr>
            <?php else: foreach ($products as $p): ?>
              <tr>
                <td class="fw-semibold"><?php echo h($p['name']); ?></td>
                <td class="text-muted small"><?php echo h($p['sku'] ?: '-'); ?></td>
                <td class="text-end"><?php echo nf($p['price']); ?></td>
                <td class="text-end"><?php echo (int)$p['stock_qty']; ?></td>
                <td>
                  <span class="badge bg-<?php echo ((int)$p['is_active']===1) ? 'success' : 'secondary'; ?>">
                    <?php echo ((int)$p['is_active']===1) ? 'Active' : 'Disabled'; ?>
                  </span>
                </td>
                <td class="text-end">

                  <!-- Edit inline form -->
                  <button class="btn btn-sm btn-outline-primary" type="button"
                          data-bs-toggle="collapse" data-bs-target="#editRow<?php echo (int)$p['id']; ?>">
                    Edit
                  </button>

                  <form method="post" class="d-inline" onsubmit="return confirm('Disable this product?');">
                    <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?php echo (int)$p['id']; ?>">
                    <button class="btn btn-sm btn-outline-danger">Disable</button>
                  </form>

                  <!-- Stock adjust -->
                  <button class="btn btn-sm btn-outline-secondary" type="button"
                          data-bs-toggle="collapse" data-bs-target="#stockRow<?php echo (int)$p['id']; ?>">
                    Stock
                  </button>
                </td>
              </tr>

              <!-- Collapsible edit -->
              <tr class="collapse" id="editRow<?php echo (int)$p['id']; ?>">
                <td colspan="6">
                  <form method="post" class="row g-2 align-items-end">
                    <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="edit">
                    <input type="hidden" name="id" value="<?php echo (int)$p['id']; ?>">

                    <div class="col-12 col-md-3">
                      <label class="form-label">Name</label>
                      <input name="name" class="form-control form-control-sm" value="<?php echo h($p['name']); ?>" required>
                    </div>

                    <div class="col-12 col-md-2">
                      <label class="form-label">SKU</label>
                      <input name="sku" class="form-control form-control-sm" value="<?php echo h($p['sku']); ?>">
                    </div>

                    <div class="col-6 col-md-2">
                      <label class="form-label">Price</label>
                      <input type="number" step="0.01" min="0" name="price" class="form-control form-control-sm" value="<?php echo h((string)$p['price']); ?>" required>
                    </div>

                    <div class="col-6 col-md-2">
                      <label class="form-label">Cost</label>
                      <input type="number" step="0.01" min="0" name="cost" class="form-control form-control-sm" value="<?php echo h((string)$p['cost']); ?>">
                    </div>

                    <div class="col-6 col-md-1">
                      <label class="form-label">Stock</label>
                      <input type="number" name="stock_qty" class="form-control form-control-sm" value="<?php echo (int)$p['stock_qty']; ?>">
                    </div>

                    <div class="col-6 col-md-1">
                      <label class="form-label">Status</label>
                      <select name="is_active" class="form-select form-select-sm">
                        <option value="1" <?php echo ((int)$p['is_active']===1)?'selected':''; ?>>Active</option>
                        <option value="0" <?php echo ((int)$p['is_active']===0)?'selected':''; ?>>Disabled</option>
                      </select>
                    </div>

                    <div class="col-12 col-md-1 d-grid">
                      <button class="btn btn-sm btn-primary">Save</button>
                    </div>
                  </form>
                </td>
              </tr>

              <!-- Collapsible stock adjust -->
              <tr class="collapse" id="stockRow<?php echo (int)$p['id']; ?>">
                <td colspan="6">
                  <form method="post" class="row g-2 align-items-end">
                    <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="adjust_stock">
                    <input type="hidden" name="id" value="<?php echo (int)$p['id']; ?>">

                    <div class="col-12 col-md-3">
                      <label class="form-label">Change Qty (+/-)</label>
                      <input type="number" name="delta" class="form-control form-control-sm" placeholder="e.g. 10 or -3" required>
                    </div>
                    <div class="col-12 col-md-7">
                      <label class="form-label">Note (optional)</label>
                      <input name="note" class="form-control form-control-sm" placeholder="e.g. Restock from supplier">
                    </div>
                    <div class="col-12 col-md-2 d-grid">
                      <button class="btn btn-sm btn-outline-primary">Apply</button>
                    </div>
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
