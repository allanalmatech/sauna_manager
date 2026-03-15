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

$base = rtrim($APP['base_url'] ?? '', '/');
$uid = (int)($_SESSION['user_id'] ?? 0);
$isAdmin = (($_SESSION['role'] ?? '') === 'admin');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function h($s): string { return htmlspecialchars((string)$s); }
function nf($n): string { return number_format((float)$n, 0); }

function flash_set(string $type, string $msg): void {
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}
function flash_get(): ?array {
    if (empty($_SESSION['flash'])) return null;
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

function get_product_approval_pin_hash(mysqli $mysqli): string {
    $st = $mysqli->prepare("SELECT setting_value FROM app_settings WHERE setting_key='product_approval_pin_hash' LIMIT 1");
    if (!$st) return '';
    $st->execute();
    $rs = $st->get_result();
    $row = $rs ? $rs->fetch_assoc() : null;
    $st->close();
    return (string)($row['setting_value'] ?? '');
}

function approval_pin_ok(mysqli $mysqli, string $pin): bool {
    $hash = get_product_approval_pin_hash($mysqli);
    if ($hash === '' || $pin === '') return false;
    return password_verify($pin, $hash);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session. Refresh and try again.');
        header("Location: {$base}/reception/manage_stock.php");
        exit;
    }

    $action = (string)($_POST['action'] ?? '');
    if ($action === 'restock_item') {
        $productId = (int)($_POST['product_id'] ?? 0);
        $addQty = (int)($_POST['add_qty'] ?? 0);
        $reason = trim((string)($_POST['reason'] ?? ''));
        $pin = trim((string)($_POST['approval_pin'] ?? ''));

        if ($productId <= 0 || $addQty <= 0 || $reason === '') {
            flash_set('warning', 'Product, re-stock quantity and reason are required.');
            header("Location: {$base}/reception/manage_stock.php");
            exit;
        }

        $st = $mysqli->prepare("SELECT id, stock_qty FROM products WHERE id=? LIMIT 1");
        if (!$st) {
            flash_set('danger', 'Could not load product.');
            header("Location: {$base}/reception/manage_stock.php");
            exit;
        }
        $st->bind_param('i', $productId);
        $st->execute();
        $rs = $st->get_result();
        $product = $rs ? $rs->fetch_assoc() : null;
        $st->close();

        if (!$product) {
            flash_set('warning', 'Product not found.');
            header("Location: {$base}/reception/manage_stock.php");
            exit;
        }

        $previousStock = (int)($product['stock_qty'] ?? 0);
        $requestedStock = $previousStock + $addQty;
        $hasPin = ($pin !== '');
        $validPin = $hasPin && approval_pin_ok($mysqli, $pin);

        if ($validPin) {
            $mysqli->begin_transaction();
            try {
                if ($isAdmin) {
                    $stReq = $mysqli->prepare("INSERT INTO product_stock_adjust_requests
                        (product_id, requested_by, previous_stock, requested_stock, reason, status, reviewed_by, reviewed_at, review_note, created_at)
                        VALUES (?, ?, ?, ?, ?, 'Approved', ?, NOW(), 'Auto-approved by PIN', NOW())");
                    if (!$stReq) throw new RuntimeException('insert failed');
                    $stReq->bind_param('iiiisi', $productId, $uid, $previousStock, $requestedStock, $reason, $uid);
                    $stReq->execute();
                    $stReq->close();
                } else {
                    $stReq = $mysqli->prepare("INSERT INTO product_stock_adjust_requests
                        (product_id, requested_by, previous_stock, requested_stock, reason, status, reviewed_by, reviewed_at, review_note, created_at)
                        VALUES (?, ?, ?, ?, ?, 'Approved', NULL, NOW(), 'Auto-approved by PIN', NOW())");
                    if (!$stReq) throw new RuntimeException('insert failed');
                    $stReq->bind_param('iiiis', $productId, $uid, $previousStock, $requestedStock, $reason);
                    $stReq->execute();
                    $stReq->close();
                }

                $stUp = $mysqli->prepare("UPDATE products SET stock_qty=? WHERE id=? LIMIT 1");
                if (!$stUp) throw new RuntimeException('update failed');
                $stUp->bind_param('ii', $requestedStock, $productId);
                $stUp->execute();
                $stUp->close();

                $mysqli->commit();
                flash_set('success', 'Stock updated immediately and marked approved.');
            } catch (Throwable $e) {
                $mysqli->rollback();
                flash_set('danger', 'Failed to apply immediate re-stock update.');
            }
        } else {
            $stReq = $mysqli->prepare("INSERT INTO product_stock_adjust_requests
                (product_id, requested_by, previous_stock, requested_stock, reason, status, created_at)
                VALUES (?, ?, ?, ?, ?, 'Pending', NOW())");
            if ($stReq) {
                $stReq->bind_param('iiiis', $productId, $uid, $previousStock, $requestedStock, $reason);
                $stReq->execute();
                $stReq->close();
                if ($hasPin && !$validPin) {
                    flash_set('warning', 'Invalid PIN ignored. Re-stock request sent to admin.');
                } else {
                    flash_set('success', 'Re-stock request sent to admin for approval.');
                }
            } else {
                flash_set('danger', 'Failed to submit re-stock request.');
            }
        }

        header("Location: {$base}/reception/manage_stock.php");
        exit;
    }

    if ($action === 'bulk_stock_request_decision') {
        $decision = strtolower(trim((string)($_POST['decision'] ?? '')));
        $idsRaw = $_POST['request_ids'] ?? [];
        $pin = trim((string)($_POST['approval_pin'] ?? ''));

        $ids = [];
        if (is_array($idsRaw)) {
            foreach ($idsRaw as $x) {
                $v = (int)$x;
                if ($v > 0) $ids[$v] = $v;
            }
        }

        if (!$ids || !in_array($decision, ['approve', 'discard'], true)) {
            flash_set('warning', 'Select pending requests and choose Approve or Discard.');
            header("Location: {$base}/reception/manage_stock.php");
            exit;
        }

        if (!$isAdmin && !approval_pin_ok($mysqli, $pin)) {
            flash_set('danger', 'Valid approval PIN is required for bulk stock request action.');
            header("Location: {$base}/reception/manage_stock.php");
            exit;
        }

        $idList = implode(',', $ids);
        $rows = [];
        $rsBulk = $mysqli->query("SELECT id, product_id, requested_stock
            FROM product_stock_adjust_requests
            WHERE requested_by={$uid}
              AND status='Pending'
              AND id IN ({$idList})");
        if ($rsBulk) while ($r = $rsBulk->fetch_assoc()) $rows[] = $r;

        if (!$rows) {
            flash_set('warning', 'No pending requests selected.');
            header("Location: {$base}/reception/manage_stock.php");
            exit;
        }

        $mysqli->begin_transaction();
        try {
            if ($decision === 'approve') {
                $upProduct = $mysqli->prepare("UPDATE products SET stock_qty=? WHERE id=? LIMIT 1");

                if ($isAdmin) {
                    $upReq = $mysqli->prepare("UPDATE product_stock_adjust_requests
                        SET status='Approved', reviewed_by=?, reviewed_at=NOW(), review_note='Approved via bulk action'
                        WHERE id=? AND requested_by=? LIMIT 1");
                } else {
                    $upReq = $mysqli->prepare("UPDATE product_stock_adjust_requests
                        SET status='Approved', reviewed_by=NULL, reviewed_at=NOW(), review_note='Approved via bulk action'
                        WHERE id=? AND requested_by=? LIMIT 1");
                }

                foreach ($rows as $r) {
                    $stock = (int)$r['requested_stock'];
                    $pid = (int)$r['product_id'];
                    $rid = (int)$r['id'];

                    $upProduct->bind_param('ii', $stock, $pid);
                    $upProduct->execute();

                    if ($isAdmin) {
                        $upReq->bind_param('iii', $uid, $rid, $uid);
                    } else {
                        $upReq->bind_param('ii', $rid, $uid);
                    }
                    $upReq->execute();
                }

                $upProduct->close();
                $upReq->close();
                $mysqli->commit();
                flash_set('success', 'Selected pending requests approved and applied.');
            } else {
                $sql = "UPDATE product_stock_adjust_requests
                    SET status='Rejected', reviewed_by=" . ($isAdmin ? (string)$uid : "NULL") . ", reviewed_at=NOW(), review_note='Discarded via bulk action'
                    WHERE requested_by={$uid}
                      AND status='Pending'
                      AND id IN ({$idList})";
                $ok = $mysqli->query($sql);
                if (!$ok) throw new RuntimeException('discard failed');
                $mysqli->commit();
                flash_set('success', 'Selected pending requests discarded.');
            }
        } catch (Throwable $e) {
            $mysqli->rollback();
            flash_set('danger', 'Failed to process selected stock requests.');
        }

        header("Location: {$base}/reception/manage_stock.php");
        exit;
    }

    if ($action === 'delete_stock_request') {
        $requestId = (int)($_POST['request_id'] ?? 0);
        if ($requestId <= 0) {
            flash_set('warning', 'Invalid stock request.');
            header("Location: {$base}/reception/manage_stock.php");
            exit;
        }

        if ($isAdmin) {
            $st = $mysqli->prepare("DELETE FROM product_stock_adjust_requests WHERE id=? AND status='Rejected' LIMIT 1");
            if ($st) {
                $st->bind_param('i', $requestId);
                $st->execute();
                $aff = $st->affected_rows;
                $st->close();
                flash_set($aff > 0 ? 'success' : 'warning', $aff > 0 ? 'Rejected request deleted.' : 'Only rejected requests can be deleted.');
            } else {
                flash_set('danger', 'Failed to delete request.');
            }
        } else {
            $st = $mysqli->prepare("DELETE FROM product_stock_adjust_requests
                WHERE id=? AND requested_by=? AND status='Rejected' LIMIT 1");
            if ($st) {
                $st->bind_param('ii', $requestId, $uid);
                $st->execute();
                $aff = $st->affected_rows;
                $st->close();
                flash_set($aff > 0 ? 'success' : 'warning', $aff > 0 ? 'Rejected request deleted.' : 'Only your rejected requests can be deleted.');
            } else {
                flash_set('danger', 'Failed to delete request.');
            }
        }

        header("Location: {$base}/reception/manage_stock.php");
        exit;
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$where = 'WHERE 1=1';
$types = '';
$params = [];
if ($q !== '') {
    $where .= ' AND (p.name LIKE ? OR p.sku LIKE ?)';
    $types = 'ss';
    $like = '%' . $q . '%';
    $params[] = $like;
    $params[] = $like;
}

$products = [];
$sql = "SELECT p.id, p.name, p.sku, p.stock_qty, p.price, p.is_active, COALESCE(p.approval_status,'Approved') AS approval_status
    FROM products p
    {$where}
    ORDER BY p.name ASC";
$st = $mysqli->prepare($sql);
if ($st) {
    if ($types !== '') $st->bind_param($types, ...$params);
    $st->execute();
    $rs = $st->get_result();
    if ($rs) while ($r = $rs->fetch_assoc()) $products[] = $r;
    $st->close();
}

$myRequests = [];
$stReq = $mysqli->prepare("SELECT r.id, p.name AS product_name, r.previous_stock, r.requested_stock,
        r.reason, r.status, r.created_at, r.reviewed_at
    FROM product_stock_adjust_requests r
    INNER JOIN products p ON p.id = r.product_id
    WHERE r.requested_by = ?
    ORDER BY r.id DESC
    LIMIT 150");
if ($stReq) {
    $stReq->bind_param('i', $uid);
    $stReq->execute();
    $rsReq = $stReq->get_result();
    if ($rsReq) while ($r = $rsReq->fetch_assoc()) $myRequests[] = $r;
    $stReq->close();
}

$flash = flash_get();
$page_title = 'Manage Stock';
require_once __DIR__ . '/../includes/header.php';
if ($isAdmin) {
    require_once __DIR__ . '/../includes/sidebar_admin.php';
} else {
    require_once __DIR__ . '/../includes/sidebar_reception.php';
}
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Manage Stock</h4>
    <small class="text-muted">Re-stock any item. No PIN sends admin request; valid PIN updates immediately.</small>
  </div>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo h($flash['type']); ?>"><?php echo h($flash['msg']); ?></div>
<?php endif; ?>

<div class="card shadow-sm mb-3">
  <div class="card-body border-bottom">
    <form class="row g-2 align-items-end" method="get">
      <div class="col-12 col-md-10">
        <label class="form-label">Search Items</label>
        <input name="q" class="form-control" value="<?php echo h($q); ?>" placeholder="Search by product name or SKU">
      </div>
      <div class="col-12 col-md-2 d-grid">
        <button class="btn btn-outline-primary">Filter</button>
      </div>
    </form>
  </div>

  <div class="table-responsive">
    <table class="table table-sm mb-0 align-middle">
      <thead>
        <tr>
          <th>Item</th>
          <th>SKU</th>
          <th class="text-end">Stock</th>
          <th class="text-end">Price</th>
          <th>Approval</th>
          <th class="text-end">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$products): ?>
          <tr><td colspan="6" class="text-muted p-3">No products found.</td></tr>
        <?php else: foreach ($products as $p): ?>
          <?php
            $s = strtolower((string)$p['approval_status']);
            $badge = $s === 'approved' ? 'success' : ($s === 'rejected' ? 'danger' : 'warning text-dark');
          ?>
          <tr>
            <td class="fw-semibold"><?php echo h($p['name']); ?></td>
            <td class="text-muted small"><?php echo h($p['sku'] ?: '-'); ?></td>
            <td class="text-end"><?php echo (int)$p['stock_qty']; ?></td>
            <td class="text-end"><?php echo nf($p['price']); ?></td>
            <td><span class="badge bg-<?php echo h($badge); ?>"><?php echo h($p['approval_status']); ?></span></td>
            <td class="text-end">
              <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#restockRow<?php echo (int)$p['id']; ?>">Re-stock</button>
            </td>
          </tr>
          <tr class="collapse" id="restockRow<?php echo (int)$p['id']; ?>">
            <td colspan="6">
              <form method="post" class="row g-2 align-items-end" onsubmit="return confirm('Submit this re-stock action?');">
                <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="action" value="restock_item">
                <input type="hidden" name="product_id" value="<?php echo (int)$p['id']; ?>">

                <div class="col-12 col-md-3">
                  <label class="form-label">Current Stock</label>
                  <input class="form-control form-control-sm" value="<?php echo (int)$p['stock_qty']; ?>" disabled>
                </div>
                <div class="col-12 col-md-3">
                  <label class="form-label">Add Stock Qty</label>
                  <input type="number" min="1" name="add_qty" class="form-control form-control-sm" required>
                </div>
                <div class="col-12 col-md-4">
                  <label class="form-label">Reason (required)</label>
                  <input name="reason" class="form-control form-control-sm" placeholder="Why are you re-stocking?" required>
                </div>
                <div class="col-12 col-md-2">
                  <label class="form-label">Approval PIN (optional)</label>
                  <input type="password" name="approval_pin" class="form-control form-control-sm" inputmode="numeric">
                </div>
                <div class="col-12 col-md-2 d-grid">
                  <button class="btn btn-sm btn-primary">Submit</button>
                </div>
              </form>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card shadow-sm">
  <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
    <span class="fw-semibold">My Recent Stock Requests</span>
    <form method="post" id="bulkStockReqForm" class="d-flex align-items-center gap-2">
      <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
      <input type="hidden" name="action" value="bulk_stock_request_decision">
      <select name="decision" class="form-select form-select-sm" required>
        <option value="">Bulk Actions</option>
        <option value="approve">Approve Pending</option>
        <option value="discard">Discard Pending</option>
      </select>
      <?php if (!$isAdmin): ?>
        <input type="password" name="approval_pin" class="form-control form-control-sm" placeholder="Approval PIN" inputmode="numeric" required>
      <?php endif; ?>
      <button class="btn btn-sm btn-primary">Apply</button>
    </form>
  </div>
  <div class="table-responsive">
    <table class="table table-sm mb-0">
      <thead>
        <tr>
          <th style="width:30px;"><input type="checkbox" id="checkAllStockReq"></th>
          <th>Time</th>
          <th>Item</th>
          <th class="text-end">From</th>
          <th class="text-end">To</th>
          <th>Reason</th>
          <th>Status</th>
          <th class="text-end">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$myRequests): ?>
          <tr><td colspan="8" class="text-muted p-3">No stock requests yet.</td></tr>
        <?php else: foreach ($myRequests as $r): ?>
          <?php
            $x = strtolower((string)$r['status']);
            $badge = $x === 'approved' ? 'success' : ($x === 'rejected' ? 'danger' : 'warning text-dark');
          ?>
          <tr>
            <td>
              <?php if ($x === 'pending'): ?>
                <input type="checkbox" class="chk-stock-req" name="request_ids[]" value="<?php echo (int)$r['id']; ?>" form="bulkStockReqForm">
              <?php else: ?>
                <input type="checkbox" disabled>
              <?php endif; ?>
            </td>
            <td class="text-muted small"><?php echo h($r['created_at']); ?></td>
            <td class="fw-semibold"><?php echo h($r['product_name']); ?></td>
            <td class="text-end"><?php echo (int)$r['previous_stock']; ?></td>
            <td class="text-end"><?php echo (int)$r['requested_stock']; ?></td>
            <td class="text-muted small"><?php echo h($r['reason']); ?></td>
            <td><span class="badge bg-<?php echo h($badge); ?>"><?php echo h($r['status']); ?></span></td>
            <td class="text-end">
              <?php if ($x === 'rejected'): ?>
                <form method="post" class="d-inline" onsubmit="return confirm('Delete this rejected request?');">
                  <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                  <input type="hidden" name="action" value="delete_stock_request">
                  <input type="hidden" name="request_id" value="<?php echo (int)$r['id']; ?>">
                  <button class="btn btn-sm btn-outline-danger" title="Delete rejected request">🗑</button>
                </form>
              <?php else: ?>
                <span class="text-muted small">-</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
(function () {
  var checkAll = document.getElementById('checkAllStockReq');
  var bulkForm = document.getElementById('bulkStockReqForm');

  if (checkAll) {
    checkAll.addEventListener('change', function () {
      document.querySelectorAll('.chk-stock-req').forEach(function (el) {
        el.checked = checkAll.checked;
      });
    });
  }

  if (bulkForm) {
    bulkForm.addEventListener('submit', function (e) {
      var selected = document.querySelectorAll('.chk-stock-req[form="bulkStockReqForm"]:checked').length;
      var decisionEl = bulkForm.querySelector('select[name="decision"]');
      var decision = decisionEl ? decisionEl.value : '';
      if (!selected || !decision) {
        e.preventDefault();
        alert('Select pending requests and choose a bulk action.');
        return;
      }

      var msg = decision === 'approve'
        ? 'Approve ' + selected + ' pending request' + (selected === 1 ? '' : 's') + ' and apply stock changes?'
        : 'Discard ' + selected + ' pending request' + (selected === 1 ? '' : 's') + '?';
      if (!confirm(msg)) {
        e.preventDefault();
      }
    });
  }
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
