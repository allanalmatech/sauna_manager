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
function badge_for_status(string $status): string {
    $x = strtolower($status);
    if ($x === 'approved') return 'success';
    if ($x === 'rejected') return 'danger';
    if ($x === 'pending') return 'warning text-dark';
    return 'secondary';
}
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
        $admin_id = (int)($_SESSION['user_id'] ?? 0);

        if ($name === '' || $price <= 0) {
            flash_set('warning', 'Product name and selling price are required.');
        } else {
            $stmt = $mysqli->prepare("
                INSERT INTO products
                (name, sku, price, cost, stock_qty, is_active, status, approval_status, created_by, approved_by, approved_at)
                VALUES (?, ?, ?, ?, ?, ?, 'active', 'Approved', ?, ?, NOW())
            ");
            $stmt->bind_param('ssddiiii', $name, $sku, $price, $cost, $stock, $active, $admin_id, $admin_id);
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

    // APPROVAL (password-protected)
    if ($action === 'approve_request' || $action === 'reject_request') {
        $id = (int)($_POST['id'] ?? 0);
        $admin_id = (int)($_SESSION['user_id'] ?? 0);

        if ($id <= 0) {
            flash_set('warning', 'Product is required for approval.');
            header("Location: {$base}/admin/products.php");
            exit;
        }

        if ($action === 'approve_request') {
            $stmt = $mysqli->prepare("UPDATE products
                SET approval_status='Approved', approved_by=?, approved_at=NOW(), is_active=1
                WHERE id=? AND COALESCE(approval_status,'Approved')='Pending' LIMIT 1");
            $stmt->bind_param('ii', $admin_id, $id);
            $stmt->execute();
            $aff = $stmt->affected_rows;
            $stmt->close();
            flash_set($aff > 0 ? 'success' : 'warning', $aff > 0 ? 'Product approved and now live.' : 'Product is not pending.');
        } else {
            $stmt = $mysqli->prepare("UPDATE products
                SET approval_status='Rejected', approved_by=?, approved_at=NOW(), is_active=0
                WHERE id=? AND COALESCE(approval_status,'Approved')='Pending' LIMIT 1");
            $stmt->bind_param('ii', $admin_id, $id);
            $stmt->execute();
            $aff = $stmt->affected_rows;
            $stmt->close();
            flash_set($aff > 0 ? 'success' : 'warning', $aff > 0 ? 'Product request rejected.' : 'Product is not pending.');
        }

        header("Location: {$base}/admin/products.php");
        exit;
    }

    if ($action === 'bulk_product_decision') {
        $admin_id = (int)($_SESSION['user_id'] ?? 0);
        $decision = strtolower(trim((string)($_POST['decision'] ?? '')));
        $idsRaw = $_POST['product_ids'] ?? [];
        $ids = [];
        if (is_array($idsRaw)) {
            foreach ($idsRaw as $x) {
                $v = (int)$x;
                if ($v > 0) $ids[$v] = $v;
            }
        }

        if (!$ids || !in_array($decision, ['approve', 'decline'], true)) {
            flash_set('warning', 'Select products and choose Approve or Decline.');
            header("Location: {$base}/admin/products.php");
            exit;
        }

        $idList = implode(',', $ids);
        if ($decision === 'approve') {
            $sql = "UPDATE products
                    SET approval_status='Approved', approved_by={$admin_id}, approved_at=NOW(), is_active=1
                    WHERE id IN ({$idList}) AND COALESCE(approval_status,'Approved')='Pending'";
            $ok = $mysqli->query($sql);
            flash_set($ok ? 'success' : 'danger', $ok ? 'Selected products approved.' : 'Failed to approve selected products.');
        } else {
            $sql = "UPDATE products
                    SET approval_status='Rejected', approved_by={$admin_id}, approved_at=NOW(), is_active=0
                    WHERE id IN ({$idList}) AND COALESCE(approval_status,'Approved')='Pending'";
            $ok = $mysqli->query($sql);
            flash_set($ok ? 'success' : 'danger', $ok ? 'Selected products declined.' : 'Failed to decline selected products.');
        }

        header("Location: {$base}/admin/products.php");
        exit;
    }

    if ($action === 'approve_stock_request' || $action === 'reject_stock_request') {
        $reqId = (int)($_POST['request_id'] ?? 0);
        $admin_id = (int)($_SESSION['user_id'] ?? 0);

        if ($reqId <= 0) {
            flash_set('warning', 'Request is required.');
            header("Location: {$base}/admin/products.php");
            exit;
        }

        $sel = $mysqli->prepare("SELECT id, product_id, requested_stock, status
            FROM product_stock_adjust_requests
            WHERE id=? LIMIT 1");
        if (!$sel) {
            flash_set('danger', 'Could not read stock request.');
            header("Location: {$base}/admin/products.php");
            exit;
        }
        $sel->bind_param('i', $reqId);
        $sel->execute();
        $rs = $sel->get_result();
        $req = $rs ? $rs->fetch_assoc() : null;
        $sel->close();

        if (!$req || strtolower((string)$req['status']) !== 'pending') {
            flash_set('warning', 'Stock request is no longer pending.');
            header("Location: {$base}/admin/products.php");
            exit;
        }

        $mysqli->begin_transaction();
        try {
            if ($action === 'approve_stock_request') {
                $requested_stock = (int)$req['requested_stock'];
                $upP = $mysqli->prepare("UPDATE products SET stock_qty=? WHERE id=? LIMIT 1");
                $pid = (int)$req['product_id'];
                $upP->bind_param('ii', $requested_stock, $pid);
                $upP->execute();
                $upP->close();

                $upR = $mysqli->prepare("UPDATE product_stock_adjust_requests
                    SET status='Approved', reviewed_by=?, reviewed_at=NOW()
                    WHERE id=? LIMIT 1");
                $upR->bind_param('ii', $admin_id, $reqId);
                $upR->execute();
                $upR->close();
                $mysqli->commit();
                flash_set('success', 'Stock request approved and stock updated.');
            } else {
                $upR = $mysqli->prepare("UPDATE product_stock_adjust_requests
                    SET status='Rejected', reviewed_by=?, reviewed_at=NOW()
                    WHERE id=? LIMIT 1");
                $upR->bind_param('ii', $admin_id, $reqId);
                $upR->execute();
                $upR->close();
                $mysqli->commit();
                flash_set('success', 'Stock request rejected.');
            }
        } catch (Throwable $e) {
            $mysqli->rollback();
            flash_set('danger', 'Failed to process stock request.');
        }

        header("Location: {$base}/admin/products.php");
        exit;
    }

    if ($action === 'bulk_stock_decision') {
        $admin_id = (int)($_SESSION['user_id'] ?? 0);
        $decision = strtolower(trim((string)($_POST['decision'] ?? '')));
        $idsRaw = $_POST['request_ids'] ?? [];
        $ids = [];
        if (is_array($idsRaw)) {
            foreach ($idsRaw as $x) {
                $v = (int)$x;
                if ($v > 0) $ids[$v] = $v;
            }
        }

        if (!$ids || !in_array($decision, ['approve', 'decline'], true)) {
            flash_set('warning', 'Select stock requests and choose Approve or Decline.');
            header("Location: {$base}/admin/products.php");
            exit;
        }

        $idList = implode(',', $ids);
        $mysqli->begin_transaction();
        try {
            if ($decision === 'approve') {
                $rows = [];
                $rsBulk = $mysqli->query("SELECT id, product_id, requested_stock
                    FROM product_stock_adjust_requests
                    WHERE status='Pending' AND id IN ({$idList})");
                if ($rsBulk) while ($r = $rsBulk->fetch_assoc()) $rows[] = $r;

                $upP = $mysqli->prepare("UPDATE products SET stock_qty=? WHERE id=? LIMIT 1");
                $upR = $mysqli->prepare("UPDATE product_stock_adjust_requests
                    SET status='Approved', reviewed_by=?, reviewed_at=NOW()
                    WHERE id=? LIMIT 1");

                foreach ($rows as $r) {
                    $stock = (int)$r['requested_stock'];
                    $pid = (int)$r['product_id'];
                    $rid = (int)$r['id'];
                    $upP->bind_param('ii', $stock, $pid);
                    $upP->execute();
                    $upR->bind_param('ii', $admin_id, $rid);
                    $upR->execute();
                }
                $upP->close();
                $upR->close();
                $mysqli->commit();
                flash_set('success', 'Selected stock requests approved.');
            } else {
                $ok = $mysqli->query("UPDATE product_stock_adjust_requests
                    SET status='Rejected', reviewed_by={$admin_id}, reviewed_at=NOW()
                    WHERE status='Pending' AND id IN ({$idList})");
                if (!$ok) throw new RuntimeException('bulk reject failed');
                $mysqli->commit();
                flash_set('success', 'Selected stock requests declined.');
            }
        } catch (Throwable $e) {
            $mysqli->rollback();
            flash_set('danger', 'Failed to process selected stock requests.');
        }

        header("Location: {$base}/admin/products.php");
        exit;
    }

    if ($action === 'bulk_main_product_action') {
        $decision = strtolower(trim((string)($_POST['decision'] ?? '')));
        $idsRaw = $_POST['product_ids'] ?? [];
        $ids = [];
        if (is_array($idsRaw)) {
            foreach ($idsRaw as $x) {
                $v = (int)$x;
                if ($v > 0) $ids[$v] = $v;
            }
        }

        if (!$ids || !in_array($decision, ['enable', 'disable'], true)) {
            flash_set('warning', 'Select products and choose a bulk action.');
            header("Location: {$base}/admin/products.php");
            exit;
        }

        $idList = implode(',', $ids);
        if ($decision === 'enable') {
            $ok = $mysqli->query("UPDATE products
                SET is_active=1
                WHERE id IN ({$idList}) AND COALESCE(approval_status,'Approved')='Approved'");
            flash_set($ok ? 'success' : 'danger', $ok ? 'Selected products enabled.' : 'Failed to enable selected products.');
        } else {
            $ok = $mysqli->query("UPDATE products SET is_active=0 WHERE id IN ({$idList})");
            flash_set($ok ? 'success' : 'danger', $ok ? 'Selected products disabled.' : 'Failed to disable selected products.');
        }

        header("Location: {$base}/admin/products.php");
        exit;
    }
}

// -------------------- Filters --------------------
$q = trim($_GET['q'] ?? '');
$show = $_GET['show'] ?? 'active'; // active | all | disabled | pending | rejected

$where = "WHERE 1=1";
$types = "";
$params = [];

if ($q !== '') {
    $where .= " AND (p.name LIKE ? OR p.sku LIKE ?)";
    $types .= "ss";
    $like = "%" . $q . "%";
    $params[] = $like;
    $params[] = $like;
}
if ($show === 'active') {
    $where .= " AND p.is_active=1";
} elseif ($show === 'disabled') {
    $where .= " AND p.is_active=0";
} elseif ($show === 'pending') {
    $where .= " AND COALESCE(p.approval_status,'Approved')='Pending'";
} elseif ($show === 'rejected') {
    $where .= " AND COALESCE(p.approval_status,'Approved')='Rejected'";
}

// -------------------- Fetch products --------------------
$sql = "
SELECT p.id, p.name, p.sku, p.price, p.cost, p.stock_qty, p.is_active,
       COALESCE(p.approval_status,'Approved') AS approval_status,
       p.approved_at,
       uc.full_name AS created_by_name,
       ua.full_name AS approved_by_name
FROM products p
LEFT JOIN users uc ON uc.id = p.created_by
LEFT JOIN users ua ON ua.id = p.approved_by
{$where}
ORDER BY p.name ASC
";

$stmt = $mysqli->prepare($sql);
if ($types !== '') $stmt->bind_param($types, ...$params);
$stmt->execute();
$res = $stmt->get_result();

$products = [];
if ($res) while ($r = $res->fetch_assoc()) $products[] = $r;
$stmt->close();

$pendingStockReqs = [];
$rsReq = $mysqli->query("SELECT r.id, r.product_id, r.previous_stock, r.requested_stock, r.reason, r.created_at,
        p.name AS product_name, u.full_name AS requested_by_name
    FROM product_stock_adjust_requests r
    INNER JOIN products p ON p.id = r.product_id
    INNER JOIN users u ON u.id = r.requested_by
    WHERE r.status='Pending'
    ORDER BY r.id DESC
    LIMIT 200");
if ($rsReq) while ($x = $rsReq->fetch_assoc()) $pendingStockReqs[] = $x;

$pendingProductApprovals = [];
$rsPendingProducts = $mysqli->query("SELECT p.id, p.name, p.sku, p.price, p.cost, p.stock_qty, p.image_path, p.created_at,
        u.full_name AS created_by_name
    FROM products p
    LEFT JOIN users u ON u.id = p.created_by
    WHERE COALESCE(p.approval_status,'Approved')='Pending'
    ORDER BY p.id DESC
    LIMIT 200");
if ($rsPendingProducts) while ($x = $rsPendingProducts->fetch_assoc()) $pendingProductApprovals[] = $x;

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
              <option value="pending" <?php echo $show==='pending'?'selected':''; ?>>Pending Approval</option>
              <option value="rejected" <?php echo $show==='rejected'?'selected':''; ?>>Rejected</option>
            </select>
          </div>
          <div class="col-12 col-md-2 d-grid">
            <button class="btn btn-outline-primary">Filter</button>
          </div>
        </form>
      </div>
    </div>

    <div class="card shadow-sm">
      <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="fw-semibold">Product List</span>
        <form method="post" id="bulkMainProductForm" class="d-flex align-items-center gap-2">
          <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
          <input type="hidden" name="action" value="bulk_main_product_action">
          <select name="decision" class="form-select form-select-sm" required>
            <option value="">Bulk Actions</option>
            <option value="enable">Enable Selected</option>
            <option value="disable">Disable Selected</option>
          </select>
          <button class="btn btn-sm btn-primary">Apply</button>
        </form>
      </div>
      <?php if ($pendingProductApprovals): ?>
      <div class="card-body border-bottom">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
          <div class="fw-semibold">Pending Product Entry Approvals</div>
          <form method="post" id="bulkProductActionForm" class="d-flex align-items-center gap-2">
            <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
            <input type="hidden" name="action" value="bulk_product_decision">
            <button class="btn btn-sm btn-success" name="decision" value="approve">Approve Selected</button>
            <button class="btn btn-sm btn-outline-danger" name="decision" value="decline">Decline Selected</button>
          </form>
        </div>
        <div class="table-responsive">
          <table class="table table-sm mb-0 align-middle">
            <thead>
              <tr>
                <th style="width:30px;"><input type="checkbox" id="checkAllProducts"></th>
                <th>Image</th>
                <th>Time</th>
                <th>Name</th>
                <th>SKU</th>
                <th class="text-end">Price</th>
                <th class="text-end">Stock</th>
                <th>Submitted By</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($pendingProductApprovals as $r): ?>
                <?php $img = trim((string)($r['image_path'] ?? '')); ?>
                <tr>
                  <td><input type="checkbox" class="chk-product" name="product_ids[]" value="<?php echo (int)$r['id']; ?>" form="bulkProductActionForm"></td>
                  <td>
                    <?php if ($img !== ''): ?>
                      <img src="<?php echo h($img); ?>" alt="product" style="width:44px;height:44px;object-fit:cover;border-radius:8px;">
                    <?php else: ?>
                      <span class="text-muted small">No image</span>
                    <?php endif; ?>
                  </td>
                  <td class="text-muted small"><?php echo h($r['created_at']); ?></td>
                  <td class="fw-semibold"><?php echo h($r['name']); ?></td>
                  <td class="text-muted small"><?php echo h($r['sku'] ?: '-'); ?></td>
                  <td class="text-end"><?php echo nf($r['price']); ?></td>
                  <td class="text-end"><?php echo (int)$r['stock_qty']; ?></td>
                  <td><?php echo h($r['created_by_name'] ?: 'Unknown'); ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
      <?php endif; ?>
      <?php if ($pendingStockReqs): ?>
      <div class="card-body border-bottom">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
          <div class="fw-semibold">Pending Stock Adjustment Requests</div>
          <form method="post" id="bulkStockActionForm" class="d-flex align-items-center gap-2">
            <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
            <input type="hidden" name="action" value="bulk_stock_decision">
            <button class="btn btn-sm btn-success" name="decision" value="approve">Approve Selected</button>
            <button class="btn btn-sm btn-outline-danger" name="decision" value="decline">Decline Selected</button>
          </form>
        </div>
        <div class="table-responsive">
          <table class="table table-sm mb-0 align-middle">
            <thead>
              <tr>
                <th style="width:30px;"><input type="checkbox" id="checkAllStock"></th>
                <th>Time</th>
                <th>Product</th>
                <th>Requested By</th>
                <th class="text-end">From</th>
                <th class="text-end">To</th>
                <th>Reason</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($pendingStockReqs as $r): ?>
                <tr>
                  <td><input type="checkbox" class="chk-stock" name="request_ids[]" value="<?php echo (int)$r['id']; ?>" form="bulkStockActionForm"></td>
                  <td class="text-muted small"><?php echo h($r['created_at']); ?></td>
                  <td class="fw-semibold"><?php echo h($r['product_name']); ?></td>
                  <td><?php echo h($r['requested_by_name']); ?></td>
                  <td class="text-end"><?php echo (int)$r['previous_stock']; ?></td>
                  <td class="text-end"><?php echo (int)$r['requested_stock']; ?></td>
                  <td class="text-muted small"><?php echo h($r['reason']); ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
      <?php endif; ?>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <thead>
            <tr>
              <th style="width:30px;"><input type="checkbox" id="checkAllMainProducts"></th>
              <th>Name</th>
              <th>SKU</th>
              <th class="text-end">Price</th>
              <th class="text-end">Stock</th>
              <th>Live</th>
              <th>Approval</th>
              <th>Submitted By</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$products): ?>
              <tr><td colspan="10" class="text-muted p-3">No products found.</td></tr>
            <?php else: foreach ($products as $p): ?>
              <tr>
                <td><input type="checkbox" class="chk-main-product" name="product_ids[]" value="<?php echo (int)$p['id']; ?>" form="bulkMainProductForm"></td>
                <td class="fw-semibold"><?php echo h($p['name']); ?></td>
                <td class="text-muted small"><?php echo h($p['sku'] ?: '-'); ?></td>
                <td class="text-end"><?php echo nf($p['price']); ?></td>
                <td class="text-end"><?php echo (int)$p['stock_qty']; ?></td>
                <td>
                  <span class="badge bg-<?php echo ((int)$p['is_active']===1) ? 'success' : 'secondary'; ?>">
                    <?php echo ((int)$p['is_active']===1) ? 'Active' : 'Disabled'; ?>
                  </span>
                </td>
                <td>
                  <span class="badge bg-<?php echo h(badge_for_status((string)$p['approval_status'])); ?>"><?php echo h($p['approval_status']); ?></span>
                </td>
                <td class="text-muted small"><?php echo h($p['created_by_name'] ?: 'Admin/System'); ?></td>
                <td class="text-end">

                  <!-- Edit inline form -->
                  <button class="btn btn-sm btn-outline-primary" type="button"
                          data-bs-toggle="collapse" data-bs-target="#editRow<?php echo (int)$p['id']; ?>">
                    Edit
                  </button>

                  <div class="dropdown d-inline-block ms-1">
                    <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                      Actions
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                      <li>
                        <button class="dropdown-item" type="button" data-bs-toggle="collapse" data-bs-target="#stockRow<?php echo (int)$p['id']; ?>">
                          Update Stock
                        </button>
                      </li>
                      <li><hr class="dropdown-divider"></li>
                      <li>
                        <form method="post" onsubmit="return confirm('Disable this product?');">
                          <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                          <input type="hidden" name="action" value="delete">
                          <input type="hidden" name="id" value="<?php echo (int)$p['id']; ?>">
                          <button class="dropdown-item text-danger">Disable Product</button>
                        </form>
                      </li>
                    </ul>
                  </div>

                </td>
              </tr>

              <!-- Collapsible edit -->
              <tr class="collapse" id="editRow<?php echo (int)$p['id']; ?>">
                <td colspan="10">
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
                <td colspan="10">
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

<script>
(function () {
  var checkAllProducts = document.getElementById('checkAllProducts');
  var checkAllStock = document.getElementById('checkAllStock');
  var checkAllMainProducts = document.getElementById('checkAllMainProducts');
  var bulkProductForm = document.getElementById('bulkProductActionForm');
  var bulkStockForm = document.getElementById('bulkStockActionForm');
  var bulkMainProductForm = document.getElementById('bulkMainProductForm');

  if (checkAllProducts) {
    checkAllProducts.addEventListener('change', function () {
      document.querySelectorAll('.chk-product').forEach(function (el) {
        el.checked = checkAllProducts.checked;
      });
    });
  }

  if (checkAllStock) {
    checkAllStock.addEventListener('change', function () {
      document.querySelectorAll('.chk-stock').forEach(function (el) {
        el.checked = checkAllStock.checked;
      });
    });
  }

  if (checkAllMainProducts) {
    checkAllMainProducts.addEventListener('change', function () {
      document.querySelectorAll('.chk-main-product[form="bulkMainProductForm"]').forEach(function (el) {
        el.checked = checkAllMainProducts.checked;
      });
    });
  }

  if (bulkProductForm) {
    bulkProductForm.addEventListener('submit', function (e) {
      var selected = document.querySelectorAll('.chk-product[form="bulkProductActionForm"]:checked').length;
      var btn = document.activeElement;
      var decision = (btn && btn.name === 'decision') ? btn.value : '';
      if (!selected || !decision) {
        e.preventDefault();
        alert('Select at least one product and choose an action.');
        return;
      }
      var verb = decision === 'approve' ? 'approve' : 'decline';
      if (!confirm('You are about to ' + verb + ' ' + selected + ' selected product entr' + (selected === 1 ? 'y' : 'ies') + '. Continue?')) {
        e.preventDefault();
      }
    });
  }

  if (bulkStockForm) {
    bulkStockForm.addEventListener('submit', function (e) {
      var selected = document.querySelectorAll('.chk-stock[form="bulkStockActionForm"]:checked').length;
      var btn = document.activeElement;
      var decision = (btn && btn.name === 'decision') ? btn.value : '';
      if (!selected || !decision) {
        e.preventDefault();
        alert('Select at least one stock request and choose an action.');
        return;
      }
      var verb = decision === 'approve' ? 'approve' : 'decline';
      if (!confirm('You are about to ' + verb + ' ' + selected + ' selected stock request' + (selected === 1 ? '' : 's') + '. Continue?')) {
        e.preventDefault();
      }
    });
  }

  if (bulkMainProductForm) {
    bulkMainProductForm.addEventListener('submit', function (e) {
      var selected = document.querySelectorAll('.chk-main-product[form="bulkMainProductForm"]:checked').length;
      var decisionEl = bulkMainProductForm.querySelector('select[name="decision"]');
      var decision = decisionEl ? decisionEl.value : '';
      if (!selected || !decision) {
        e.preventDefault();
        alert('Select at least one product and choose a bulk action.');
        return;
      }
      var verb = decision === 'enable' ? 'enable' : 'disable';
      if (!confirm('You are about to ' + verb + ' ' + selected + ' selected product' + (selected === 1 ? '' : 's') + '. Continue?')) {
        e.preventDefault();
      }
    });
  }

})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
