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
$currency = $APP['currency'] ?? 'UGX';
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

function receptionist_pin_ok(mysqli $mysqli, string $pin): bool {
    $hash = get_product_approval_pin_hash($mysqli);
    if ($hash === '') return false;
    return password_verify($pin, $hash);
}

function save_product_image(array $file, string $baseUrl): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'path' => null, 'msg' => ''];
    }

    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'path' => null, 'msg' => 'Image upload failed.'];
    }

    if (($file['size'] ?? 0) > 2 * 1024 * 1024) {
        return ['ok' => false, 'path' => null, 'msg' => 'Image must be 2MB or less.'];
    }

    $tmp = (string)($file['tmp_name'] ?? '');
    $original = (string)($file['name'] ?? '');
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $allowed = ['jpg', 'jpeg', 'png', 'webp'];
    if (!in_array($ext, $allowed, true)) {
        return ['ok' => false, 'path' => null, 'msg' => 'Allowed image types: jpg, jpeg, png, webp.'];
    }

    $targetDir = __DIR__ . '/../assets/img/products';
    if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
        return ['ok' => false, 'path' => null, 'msg' => 'Failed to create image directory.'];
    }

    $newName = 'prod-' . date('YmdHis') . '-' . bin2hex(random_bytes(3)) . '.' . $ext;
    $targetPath = $targetDir . '/' . $newName;
    if (!move_uploaded_file($tmp, $targetPath)) {
        return ['ok' => false, 'path' => null, 'msg' => 'Unable to save uploaded image.'];
    }

    return ['ok' => true, 'path' => $baseUrl . '/assets/img/products/' . $newName, 'msg' => ''];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session. Refresh and try again.');
        header("Location: {$base}/reception/products_entry.php");
        exit;
    }

    $action = (string)($_POST['action'] ?? '');

    if ($action === 'bulk_my_products_action') {
        $decision = strtolower(trim((string)($_POST['decision'] ?? '')));
        $idsRaw = $_POST['product_ids'] ?? [];
        $ids = [];
        if (is_array($idsRaw)) {
            foreach ($idsRaw as $x) {
                $v = (int)$x;
                if ($v > 0) $ids[$v] = $v;
            }
        }

        if (!$ids || !in_array($decision, ['approve', 'discard', 'delete'], true)) {
            flash_set('warning', 'Select products and choose a bulk action.');
            header("Location: {$base}/reception/products_entry.php");
            exit;
        }

        $idList = implode(',', $ids);

        if (!$isAdmin && in_array($decision, ['approve', 'discard'], true)) {
            $pin = trim((string)($_POST['approval_pin'] ?? ''));
            if (!receptionist_pin_ok($mysqli, $pin)) {
                flash_set('danger', 'Invalid approval PIN for bulk action.');
                header("Location: {$base}/reception/products_entry.php");
                exit;
            }
        }

        if ($decision === 'approve') {
            $st = $mysqli->prepare("UPDATE products
                SET approval_status='Approved', approved_by=NULL, approved_at=NOW(), is_active=1
                WHERE created_by=? AND id IN ({$idList})");
            if ($st) {
                $st->bind_param('i', $uid);
                $st->execute();
                $st->close();
                flash_set('success', 'Selected products approved and now live.');
            } else {
                flash_set('danger', 'Failed to approve selected products.');
            }
        } elseif ($decision === 'discard') {
            $st = $mysqli->prepare("UPDATE products
                SET approval_status='Rejected', approved_by=NULL, approved_at=NULL, is_active=0
                WHERE created_by=? AND id IN ({$idList})");
            if ($st) {
                $st->bind_param('i', $uid);
                $st->execute();
                $st->close();
                flash_set('success', 'Selected products discarded.');
            } else {
                flash_set('danger', 'Failed to discard selected products.');
            }
        } else {
            $st = $mysqli->prepare("DELETE FROM products
                WHERE created_by=?
                  AND id IN ({$idList})
                  AND COALESCE(approval_status,'Approved') <> 'Approved'");
            if ($st) {
                $st->bind_param('i', $uid);
                $st->execute();
                $aff = $st->affected_rows;
                $st->close();
                flash_set('success', $aff > 0 ? 'Selected non-approved products deleted.' : 'No deletable products selected (approved items cannot be deleted).');
            } else {
                flash_set('danger', 'Failed to delete selected products.');
            }
        }

        header("Location: {$base}/reception/products_entry.php");
        exit;
    }

    if ($action === 'row_product_decision') {
        $id = (int)($_POST['id'] ?? 0);
        $decision = strtolower(trim((string)($_POST['decision'] ?? '')));
        if ($id <= 0 || !in_array($decision, ['approve', 'discard'], true)) {
            flash_set('warning', 'Invalid product action.');
            header("Location: {$base}/reception/products_entry.php");
            exit;
        }

        if (!$isAdmin) {
            $pin = trim((string)($_POST['approval_pin'] ?? ''));
            if (!receptionist_pin_ok($mysqli, $pin)) {
                flash_set('danger', 'Invalid approval PIN.');
                header("Location: {$base}/reception/products_entry.php");
                exit;
            }
        }

        if ($decision === 'approve') {
            $st = $mysqli->prepare("UPDATE products
                SET approval_status='Approved', approved_by=NULL, approved_at=NOW(), is_active=1
                WHERE id=? AND created_by=? LIMIT 1");
            $st->bind_param('ii', $id, $uid);
            $st->execute();
            $st->close();
            flash_set('success', 'Product approved and now live.');
        } else {
            $st = $mysqli->prepare("UPDATE products
                SET approval_status='Rejected', approved_by=NULL, approved_at=NULL, is_active=0
                WHERE id=? AND created_by=? LIMIT 1");
            $st->bind_param('ii', $id, $uid);
            $st->execute();
            $st->close();
            flash_set('success', 'Product discarded.');
        }

        header("Location: {$base}/reception/products_entry.php");
        exit;
    }

    if ($action === 'delete_entry') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            flash_set('warning', 'Invalid delete request.');
            header("Location: {$base}/reception/products_entry.php");
            exit;
        }

        $stCheck = $mysqli->prepare("SELECT COALESCE(approval_status,'Approved') AS approval_status
            FROM products WHERE id=? AND created_by=? LIMIT 1");
        $stCheck->bind_param('ii', $id, $uid);
        $stCheck->execute();
        $rsCheck = $stCheck->get_result();
        $row = $rsCheck ? $rsCheck->fetch_assoc() : null;
        $stCheck->close();
        if (!$row) {
            flash_set('warning', 'You can only delete your own products.');
            header("Location: {$base}/reception/products_entry.php");
            exit;
        }

        $status = strtolower((string)$row['approval_status']);
        if ($status === 'approved') {
            flash_set('warning', 'Approved products cannot be deleted.');
            header("Location: {$base}/reception/products_entry.php");
            exit;
        }

        $stDel = $mysqli->prepare("DELETE FROM products WHERE id=? AND created_by=? LIMIT 1");
        $stDel->bind_param('ii', $id, $uid);
        $stDel->execute();
        $stDel->close();
        flash_set('success', 'Product deleted.');

        header("Location: {$base}/reception/products_entry.php");
        exit;
    }

    if ($action === 'add_entry') {
        $name  = trim($_POST['name'] ?? '');
        $sku   = trim($_POST['sku'] ?? '');
        $price = (float)($_POST['price'] ?? 0);
        $cost  = (float)($_POST['cost'] ?? 0);
        $stock = (int)($_POST['stock_qty'] ?? 0);

        if ($name === '' || $price <= 0) {
            flash_set('warning', 'Product name and selling price are required.');
            header("Location: {$base}/reception/products_entry.php");
            exit;
        }

        $img = save_product_image($_FILES['image'] ?? [], $base);
        if (!$img['ok']) {
            flash_set('danger', $img['msg']);
            header("Location: {$base}/reception/products_entry.php");
            exit;
        }

        if ($isAdmin) {
            $status = 'Approved';
            $active = 1;
            $st = $mysqli->prepare("INSERT INTO products
                (name, sku, price, cost, stock_qty, is_active, status, approval_status, created_by, approved_by, approved_at, image_path)
                VALUES (?, ?, ?, ?, ?, 1, 'active', ?, ?, ?, NOW(), ?)");
            if ($st) {
                $st->bind_param('ssddisiis', $name, $sku, $price, $cost, $stock, $status, $uid, $uid, $img['path']);
                $st->execute();
                $st->close();
                flash_set('success', 'Product added and published.');
            } else {
                flash_set('danger', 'Failed to add product.');
            }
        } else {
            $status = 'Pending';
            $active = 0;
            $st = $mysqli->prepare("INSERT INTO products
                (name, sku, price, cost, stock_qty, is_active, status, approval_status, created_by, approved_by, approved_at, image_path)
                VALUES (?, ?, ?, ?, ?, ?, 'active', ?, ?, NULL, NULL, ?)");
            if ($st) {
                $st->bind_param('ssddiisis', $name, $sku, $price, $cost, $stock, $active, $status, $uid, $img['path']);
                $st->execute();
                $st->close();
                flash_set('success', 'Product entry submitted. Waiting for admin approval.');
            } else {
                flash_set('danger', 'Failed to submit product entry.');
            }
        }

        header("Location: {$base}/reception/products_entry.php");
        exit;
    }

    if ($action === 'edit_entry') {
        $id    = (int)($_POST['id'] ?? 0);
        $name  = trim($_POST['name'] ?? '');
        $sku   = trim($_POST['sku'] ?? '');
        $price = (float)($_POST['price'] ?? 0);
        $cost  = (float)($_POST['cost'] ?? 0);

        if ($id <= 0 || $name === '' || $price <= 0) {
            flash_set('warning', 'Invalid product data.');
            header("Location: {$base}/reception/products_entry.php");
            exit;
        }

        $stOwn = $mysqli->prepare("SELECT id, image_path, COALESCE(approval_status,'Approved') AS approval_status FROM products WHERE id=? AND created_by=? LIMIT 1");
        $stOwn->bind_param('ii', $id, $uid);
        $stOwn->execute();
        $rsOwn = $stOwn->get_result();
        $own = $rsOwn ? $rsOwn->fetch_assoc() : null;
        $stOwn->close();
        if (!$own) {
            flash_set('warning', 'You can only edit products entered by you.');
            header("Location: {$base}/reception/products_entry.php");
            exit;
        }

        $ownStatus = strtolower((string)($own['approval_status'] ?? 'approved'));
        $approvalPin = trim((string)($_POST['approval_pin'] ?? ''));
        if (!$isAdmin && $ownStatus === 'approved' && !receptionist_pin_ok($mysqli, $approvalPin)) {
            flash_set('warning', 'Approved items require valid admin approval PIN to unlock edit.');
            header("Location: {$base}/reception/products_entry.php");
            exit;
        }

        $imgPath = (string)($own['image_path'] ?? '');
        $img = save_product_image($_FILES['image'] ?? [], $base);
        if (!$img['ok']) {
            flash_set('danger', $img['msg']);
            header("Location: {$base}/reception/products_entry.php");
            exit;
        }
        if (!empty($img['path'])) {
            $imgPath = (string)$img['path'];
        }

        if ($isAdmin) {
            $st = $mysqli->prepare("UPDATE products
                SET name=?, sku=?, price=?, cost=?, image_path=?, approval_status='Approved', approved_by=?, approved_at=NOW(), is_active=1
                WHERE id=? AND created_by=? LIMIT 1");
            $st->bind_param('ssddsiii', $name, $sku, $price, $cost, $imgPath, $uid, $id, $uid);
            $st->execute();
            $st->close();
            flash_set('success', 'Product updated.');
        } else {
            if ($ownStatus === 'approved') {
                $st = $mysqli->prepare("UPDATE products
                    SET name=?, sku=?, price=?, cost=?, image_path=?, approval_status='Approved', approved_at=NOW(), is_active=1
                    WHERE id=? AND created_by=? LIMIT 1");
                $st->bind_param('ssddsii', $name, $sku, $price, $cost, $imgPath, $id, $uid);
                $st->execute();
                $st->close();
                flash_set('success', 'Approved product updated after PIN unlock.');
            } else {
                $st = $mysqli->prepare("UPDATE products
                    SET name=?, sku=?, price=?, cost=?, image_path=?, approval_status='Pending', approved_by=NULL, approved_at=NULL, is_active=0
                    WHERE id=? AND created_by=? LIMIT 1");
                $st->bind_param('ssddsii', $name, $sku, $price, $cost, $imgPath, $id, $uid);
                $st->execute();
                $st->close();
                flash_set('success', 'Product edit submitted. Waiting for admin re-approval.');
            }
        }

        header("Location: {$base}/reception/products_entry.php");
        exit;
    }

    if ($action === 'request_stock_adjust') {
        $id = (int)($_POST['id'] ?? 0);
        $addQty = (int)($_POST['add_qty'] ?? 0);
        $reason = trim($_POST['reason'] ?? '');

        if ($id <= 0 || $reason === '' || $addQty <= 0) {
            flash_set('warning', 'Re-stock quantity and reason are required.');
            header("Location: {$base}/reception/products_entry.php");
            exit;
        }

        $stOwn = $mysqli->prepare("SELECT id, stock_qty FROM products WHERE id=? AND created_by=? LIMIT 1");
        $stOwn->bind_param('ii', $id, $uid);
        $stOwn->execute();
        $rsOwn = $stOwn->get_result();
        $own = $rsOwn ? $rsOwn->fetch_assoc() : null;
        $stOwn->close();
        if (!$own) {
            flash_set('warning', 'You can only request stock adjustment for your own products.');
            header("Location: {$base}/reception/products_entry.php");
            exit;
        }

        $prev = (int)($own['stock_qty'] ?? 0);
        $requestedStock = $prev + $addQty;

        $pin = trim((string)($_POST['approval_pin'] ?? ''));
        $hasPin = ($pin !== '');

        $validPin = $hasPin && receptionist_pin_ok($mysqli, $pin);

        if ($validPin) {
            $mysqli->begin_transaction();
            try {
                if ($isAdmin) {
                    $st = $mysqli->prepare("INSERT INTO product_stock_adjust_requests
                        (product_id, requested_by, previous_stock, requested_stock, reason, status, reviewed_by, reviewed_at, review_note, created_at)
                        VALUES (?, ?, ?, ?, ?, 'Approved', ?, NOW(), 'Auto-approved by PIN', NOW())");
                    if (!$st) throw new RuntimeException('request insert failed');
                    $st->bind_param('iiiisi', $id, $uid, $prev, $requestedStock, $reason, $uid);
                    $st->execute();
                    $st->close();
                } else {
                    $st = $mysqli->prepare("INSERT INTO product_stock_adjust_requests
                        (product_id, requested_by, previous_stock, requested_stock, reason, status, reviewed_by, reviewed_at, review_note, created_at)
                        VALUES (?, ?, ?, ?, ?, 'Approved', NULL, NOW(), 'Auto-approved by PIN', NOW())");
                    if (!$st) throw new RuntimeException('request insert failed');
                    $st->bind_param('iiiis', $id, $uid, $prev, $requestedStock, $reason);
                    $st->execute();
                    $st->close();
                }

                $stUp = $mysqli->prepare("UPDATE products SET stock_qty=? WHERE id=? AND created_by=? LIMIT 1");
                if (!$stUp) throw new RuntimeException('stock update failed');
                $stUp->bind_param('iii', $requestedStock, $id, $uid);
                $stUp->execute();
                $stUp->close();

                $mysqli->commit();
                flash_set('success', 'Stock updated immediately and marked approved.');
            } catch (Throwable $e) {
                $mysqli->rollback();
                flash_set('danger', 'Failed to apply immediate stock update.');
            }
        } else {
            $st = $mysqli->prepare("INSERT INTO product_stock_adjust_requests
                (product_id, requested_by, previous_stock, requested_stock, reason, status, created_at)
                VALUES (?, ?, ?, ?, ?, 'Pending', NOW())");
            if ($st) {
                $st->bind_param('iiiis', $id, $uid, $prev, $requestedStock, $reason);
                $st->execute();
                $st->close();
                if ($hasPin && !$validPin) {
                    flash_set('warning', 'Invalid PIN ignored. Stock request sent to admin for approval.');
                } else {
                    flash_set('success', 'Stock adjustment request submitted for admin approval.');
                }
            } else {
                flash_set('danger', 'Failed to submit stock adjustment request.');
            }
        }

        header("Location: {$base}/reception/products_entry.php");
        exit;
    }

    if ($action === 'bulk_stock_request_decision') {
        $decision = strtolower(trim((string)($_POST['decision'] ?? '')));
        $idsRaw = $_POST['request_ids'] ?? [];
        $ids = [];
        if (is_array($idsRaw)) {
            foreach ($idsRaw as $x) {
                $v = (int)$x;
                if ($v > 0) $ids[$v] = $v;
            }
        }

        if (!$ids || !in_array($decision, ['approve', 'discard'], true)) {
            flash_set('warning', 'Select pending requests and choose Approve or Discard.');
            header("Location: {$base}/reception/products_entry.php");
            exit;
        }

        if (!$isAdmin) {
            $pin = trim((string)($_POST['approval_pin'] ?? ''));
            if (!receptionist_pin_ok($mysqli, $pin)) {
                flash_set('danger', 'Valid approval PIN is required for bulk request action.');
                header("Location: {$base}/reception/products_entry.php");
                exit;
            }
        }

        $idList = implode(',', $ids);
        $rows = [];
        $rs = $mysqli->query("SELECT id, product_id, requested_stock
            FROM product_stock_adjust_requests
            WHERE requested_by={$uid}
              AND status='Pending'
              AND id IN ({$idList})");
        if ($rs) while ($r = $rs->fetch_assoc()) $rows[] = $r;

        if (!$rows) {
            flash_set('warning', 'No pending requests selected.');
            header("Location: {$base}/reception/products_entry.php");
            exit;
        }

        $mysqli->begin_transaction();
        try {
            if ($decision === 'approve') {
                $upProduct = $mysqli->prepare("UPDATE products SET stock_qty=? WHERE id=? AND created_by=? LIMIT 1");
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

                    $upProduct->bind_param('iii', $stock, $pid, $uid);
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
                flash_set('success', 'Selected pending requests approved and stock updated.');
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

        header("Location: {$base}/reception/products_entry.php");
        exit;
    }

    if ($action === 'delete_stock_request') {
        $requestId = (int)($_POST['request_id'] ?? 0);
        if ($requestId <= 0) {
            flash_set('warning', 'Invalid stock request.');
            header("Location: {$base}/reception/products_entry.php");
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

        header("Location: {$base}/reception/products_entry.php");
        exit;
    }
}

$entries = [];
$st = $mysqli->prepare("SELECT p.id, p.name, p.sku, p.price, p.cost, p.stock_qty, p.image_path,
        COALESCE(p.approval_status,'Approved') AS approval_status,
        p.created_at,
        p.approved_at,
        (
          SELECT COUNT(*)
          FROM product_stock_adjust_requests r
          WHERE r.product_id = p.id AND r.requested_by = p.created_by AND r.status='Pending'
        ) AS pending_stock_requests
    FROM products p
    WHERE p.created_by = ?
    ORDER BY p.id DESC
    LIMIT 300");
if ($st) {
    $st->bind_param('i', $uid);
    $st->execute();
    $rs = $st->get_result();
    if ($rs) while ($r = $rs->fetch_assoc()) $entries[] = $r;
    $st->close();
}

$myRequests = [];
$stReq = $mysqli->prepare("SELECT r.id, r.product_id, p.name AS product_name, r.previous_stock, r.requested_stock,
        r.reason, r.status, r.created_at, r.reviewed_at
    FROM product_stock_adjust_requests r
    INNER JOIN products p ON p.id = r.product_id
    WHERE r.requested_by = ?
    ORDER BY r.id DESC
    LIMIT 200");
if ($stReq) {
    $stReq->bind_param('i', $uid);
    $stReq->execute();
    $rsReq = $stReq->get_result();
    if ($rsReq) while ($r = $rsReq->fetch_assoc()) $myRequests[] = $r;
    $stReq->close();
}

$flash = flash_get();
$page_title = 'Product Entry';
require_once __DIR__ . '/../includes/header.php';
if ($isAdmin) {
    require_once __DIR__ . '/../includes/sidebar_admin.php';
} else {
    require_once __DIR__ . '/../includes/sidebar_reception.php';
}
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Product Data Entry</h4>
    <small class="text-muted">Edit only your products. New entries and stock changes require admin approval.</small>
  </div>
  <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addProductModal">+ New Product</button>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo h($flash['type']); ?>"><?php echo h($flash['msg']); ?></div>
<?php endif; ?>

<div class="card shadow-sm mb-3">
  <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
    <span class="fw-semibold">My Products</span>
    <form method="post" id="bulkMyProductsForm" class="d-flex align-items-center gap-2">
      <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
      <input type="hidden" name="action" value="bulk_my_products_action">
      <select name="decision" class="form-select form-select-sm" required>
        <option value="">Bulk Actions</option>
        <option value="approve">Approve Selected</option>
        <option value="discard">Discard Selected</option>
        <option value="delete">Delete Selected</option>
      </select>
      <?php if (!$isAdmin): ?>
        <input type="password" name="approval_pin" class="form-control form-control-sm" placeholder="Approval PIN" inputmode="numeric">
      <?php endif; ?>
      <button class="btn btn-sm btn-primary">Apply</button>
    </form>
  </div>
  <div class="table-responsive">
    <table class="table table-sm mb-0 align-middle">
      <thead>
        <tr>
          <th style="width:30px;"><input type="checkbox" id="checkAllMyProducts"></th>
          <th>Image</th>
          <th>Name</th>
          <th>SKU</th>
          <th class="text-end">Price</th>
          <th class="text-end">Stock</th>
          <th>Approval</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$entries): ?>
          <tr><td colspan="8" class="text-muted p-3">No products entered yet.</td></tr>
        <?php else: foreach ($entries as $p): ?>
          <?php
            $s = strtolower((string)$p['approval_status']);
            $badge = $s === 'approved' ? 'success' : ($s === 'rejected' ? 'danger' : 'warning text-dark');
            $thumb = trim((string)($p['image_path'] ?? ''));
            $lockedEdit = (!$isAdmin && $s === 'approved');
          ?>
          <tr>
            <td><input type="checkbox" class="my-product-check" data-status="<?php echo h(strtolower((string)$p['approval_status'])); ?>" name="product_ids[]" value="<?php echo (int)$p['id']; ?>" form="bulkMyProductsForm"></td>
            <td>
              <?php if ($thumb !== ''): ?>
                <img src="<?php echo h($thumb); ?>" alt="product" style="width:44px;height:44px;object-fit:cover;border-radius:8px;">
              <?php else: ?>
                <div class="text-muted small">No image</div>
              <?php endif; ?>
            </td>
            <td class="fw-semibold"><?php echo h($p['name']); ?></td>
            <td class="text-muted small"><?php echo h($p['sku'] ?: '-'); ?></td>
            <td class="text-end"><?php echo nf($p['price']); ?></td>
            <td class="text-end"><?php echo (int)$p['stock_qty']; ?></td>
            <td><span class="badge bg-<?php echo h($badge); ?>"><?php echo h($p['approval_status']); ?></span></td>
            <td class="text-end">
              <button class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#editRow<?php echo (int)$p['id']; ?>">Edit</button>
              <button class="btn btn-sm btn-outline-secondary ms-1" data-bs-toggle="collapse" data-bs-target="#stockRow<?php echo (int)$p['id']; ?>">Re-stock</button>
            </td>
          </tr>

          <tr class="collapse" id="editRow<?php echo (int)$p['id']; ?>">
            <td colspan="8">
              <form method="post" class="row g-2 align-items-end js-confirm-reception" data-confirm="Save these product changes?" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="action" value="edit_entry">
                <input type="hidden" name="id" value="<?php echo (int)$p['id']; ?>">
                <input type="hidden" name="approval_pin" class="edit-approval-pin" value="">

                <div class="col-12 col-md-3">
                  <label class="form-label">Name</label>
                  <input name="name" class="form-control form-control-sm edit-lockable" value="<?php echo h($p['name']); ?>" <?php echo $lockedEdit ? 'disabled' : ''; ?> required>
                </div>
                <div class="col-12 col-md-2">
                  <label class="form-label">SKU</label>
                  <input name="sku" class="form-control form-control-sm edit-lockable" value="<?php echo h($p['sku']); ?>" <?php echo $lockedEdit ? 'disabled' : ''; ?>>
                </div>
                <div class="col-6 col-md-2">
                  <label class="form-label">Price</label>
                  <input type="number" step="0.01" min="0" name="price" class="form-control form-control-sm edit-lockable" value="<?php echo h((string)$p['price']); ?>" <?php echo $lockedEdit ? 'disabled' : ''; ?> required>
                </div>
                <div class="col-6 col-md-2">
                  <label class="form-label">Cost</label>
                  <input type="number" step="0.01" min="0" name="cost" class="form-control form-control-sm edit-lockable" value="<?php echo h((string)$p['cost']); ?>" <?php echo $lockedEdit ? 'disabled' : ''; ?>>
                </div>
                <div class="col-12 col-md-2">
                  <label class="form-label">Image</label>
                  <input type="file" name="image" accept="image/png,image/jpeg,image/webp" class="form-control form-control-sm edit-lockable" <?php echo $lockedEdit ? 'disabled' : ''; ?>>
                </div>
                <div class="col-12 col-md-1 d-grid">
                  <button class="btn btn-sm btn-primary edit-save-btn" <?php echo $lockedEdit ? 'disabled' : ''; ?>>Save</button>
                </div>
                <div class="col-12 col-md-1 d-grid">
                  <?php if ($s !== 'approved'): ?>
                    <button class="btn btn-sm btn-outline-danger" type="submit" form="deleteForm<?php echo (int)$p['id']; ?>" title="Delete">🗑</button>
                  <?php else: ?>
                    <button class="btn btn-sm btn-outline-secondary" type="button" disabled title="Approved products cannot be deleted">🗑</button>
                  <?php endif; ?>
                </div>
                <?php if ($lockedEdit): ?>
                  <div class="col-12 col-md-2 d-grid">
                    <button type="button" class="btn btn-sm btn-warning js-unlock-edit">Unlock</button>
                  </div>
                  <div class="col-12 small text-muted">This approved item is locked. Click Unlock and enter admin approval PIN.</div>
                <?php else: ?>
                  <div class="col-12 small text-muted">Use trash icon to delete non-approved items.</div>
                <?php endif; ?>
              </form>
            </td>
          </tr>

          <form method="post" id="deleteForm<?php echo (int)$p['id']; ?>" class="js-row-pin-form d-none" data-pin-required="0" data-confirm="Delete this product?">
            <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
            <input type="hidden" name="action" value="delete_entry">
            <input type="hidden" name="id" value="<?php echo (int)$p['id']; ?>">
            <input type="hidden" name="approval_pin" value="">
          </form>

          <tr class="collapse" id="stockRow<?php echo (int)$p['id']; ?>">
            <td colspan="8">
              <form method="post" class="row g-2 align-items-end js-confirm-reception" data-confirm="Submit this stock adjustment request for admin approval?">
                <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="action" value="request_stock_adjust">
                <input type="hidden" name="id" value="<?php echo (int)$p['id']; ?>">

                <div class="col-12 col-md-3">
                  <label class="form-label">Current Stock</label>
                  <input class="form-control form-control-sm" value="<?php echo (int)$p['stock_qty']; ?>" disabled>
                </div>
                <div class="col-12 col-md-3">
                  <label class="form-label">Add Stock Qty</label>
                  <input type="number" min="1" name="add_qty" class="form-control form-control-sm" placeholder="e.g. 10" required>
                </div>
                <div class="col-12 col-md-4">
                  <label class="form-label">Reason (required)</label>
                  <input name="reason" class="form-control form-control-sm" placeholder="Why should stock change?" required>
                </div>
                <?php if (!$isAdmin): ?>
                <div class="col-12 col-md-2">
                  <label class="form-label">Approval PIN (optional)</label>
                  <input type="password" name="approval_pin" class="form-control form-control-sm" inputmode="numeric">
                </div>
                <?php endif; ?>
                <div class="col-12 col-md-2 d-grid">
                  <button class="btn btn-sm btn-outline-primary">Submit Request</button>
                </div>
                <div class="col-12 small text-muted">No PIN: request goes to admin for approval. With valid PIN: stock updates immediately and is auto-approved.</div>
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
    <span class="fw-semibold">My Stock Adjustment Requests</span>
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
          <th>Product</th>
          <th class="text-end">Previous</th>
          <th class="text-end">Requested</th>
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
            $s = strtolower((string)$r['status']);
            $badge = $s === 'approved' ? 'success' : ($s === 'rejected' ? 'danger' : 'warning text-dark');
          ?>
          <tr>
            <td>
              <?php if ($s === 'pending'): ?>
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
              <?php if ($s === 'rejected'): ?>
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

<div class="modal fade" id="addProductModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">New Product Entry</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <form method="post" id="addProductForm" class="js-confirm-reception" data-confirm="Submit new product entry for admin approval?" enctype="multipart/form-data">
          <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
          <input type="hidden" name="action" value="add_entry">

          <div class="row g-2">
            <div class="col-12 col-md-6">
              <label class="form-label">Name</label>
              <input name="name" class="form-control" required>
            </div>
            <div class="col-12 col-md-6">
              <label class="form-label">SKU (optional)</label>
              <input name="sku" class="form-control" placeholder="e.g. DRINK-101">
            </div>
            <div class="col-6">
              <label class="form-label">Price (<?php echo h($currency); ?>)</label>
              <input type="number" step="0.01" min="0" name="price" class="form-control" required>
            </div>
            <div class="col-6">
              <label class="form-label">Cost</label>
              <input type="number" step="0.01" min="0" name="cost" class="form-control" value="0">
            </div>
            <div class="col-6">
              <label class="form-label">Opening Stock</label>
              <input type="number" min="0" name="stock_qty" class="form-control" value="0">
            </div>
            <div class="col-6">
              <label class="form-label">Product Image</label>
              <input type="file" name="image" class="form-control" accept="image/png,image/jpeg,image/webp">
              <div class="form-text">Optional. Max 2MB.</div>
            </div>
          </div>
        </form>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" form="addProductForm" class="btn btn-primary">Submit For Approval</button>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
  var checkAll = document.getElementById('checkAllMyProducts');
  var checkAllStockReq = document.getElementById('checkAllStockReq');
  var bulkMyProductsForm = document.getElementById('bulkMyProductsForm');
  var bulkStockReqForm = document.getElementById('bulkStockReqForm');
  if (checkAll) {
    checkAll.addEventListener('change', function () {
      document.querySelectorAll('.my-product-check').forEach(function (el) {
        el.checked = checkAll.checked;
      });
    });
  }

  if (bulkMyProductsForm) {
    bulkMyProductsForm.addEventListener('submit', function (e) {
      var checked = Array.prototype.slice.call(document.querySelectorAll('.my-product-check[form="bulkMyProductsForm"]:checked'));
      var selected = checked.length;
      var decisionEl = bulkMyProductsForm.querySelector('select[name="decision"]');
      var decision = decisionEl ? decisionEl.value : '';
      if (!selected || !decision) {
        e.preventDefault();
        alert('Select at least one product and choose a bulk action.');
        return;
      }
      if (decision === 'approve' || decision === 'discard') {
        var pinInput = bulkMyProductsForm.querySelector('input[name="approval_pin"]');
        if (pinInput && !String(pinInput.value || '').trim()) {
          e.preventDefault();
          alert('Approval PIN is required for this action.');
          pinInput.focus();
          return;
        }
      }

      if (decision === 'delete') {
        var hasApproved = checked.some(function (el) {
          return (el.getAttribute('data-status') || '').toLowerCase() === 'approved';
        });
        if (hasApproved) {
          alert('Approved products cannot be deleted. Only pending/discarded items will be deleted.');
        }
      }

      var msg = decision === 'approve'
        ? 'Approve ' + selected + ' selected product' + (selected === 1 ? '' : 's') + ' and make live?'
        : (decision === 'discard'
          ? 'Discard ' + selected + ' selected product' + (selected === 1 ? '' : 's') + '?'
          : 'Delete ' + selected + ' selected product' + (selected === 1 ? '' : 's') + '?');
      if (!confirm(msg)) {
        e.preventDefault();
      }
    });
  }

  if (checkAllStockReq) {
    checkAllStockReq.addEventListener('change', function () {
      document.querySelectorAll('.chk-stock-req').forEach(function (el) {
        el.checked = checkAllStockReq.checked;
      });
    });
  }

  if (bulkStockReqForm) {
    bulkStockReqForm.addEventListener('submit', function (e) {
      var selected = document.querySelectorAll('.chk-stock-req[form="bulkStockReqForm"]:checked').length;
      var decisionEl = bulkStockReqForm.querySelector('select[name="decision"]');
      var decision = decisionEl ? decisionEl.value : '';
      if (!selected || !decision) {
        e.preventDefault();
        alert('Select pending requests and choose a bulk action.');
        return;
      }

      var pinInput = bulkStockReqForm.querySelector('input[name="approval_pin"]');
      if (pinInput && !String(pinInput.value || '').trim()) {
        e.preventDefault();
        alert('Approval PIN is required for this action.');
        pinInput.focus();
        return;
      }

      var msg = decision === 'approve'
        ? 'Approve ' + selected + ' pending stock request' + (selected === 1 ? '' : 's') + ' and apply stock changes?'
        : 'Discard ' + selected + ' pending stock request' + (selected === 1 ? '' : 's') + '?';
      if (!confirm(msg)) {
        e.preventDefault();
      }
    });
  }

  document.querySelectorAll('.js-row-pin-form').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      var msg = form.getAttribute('data-confirm') || 'Continue with this action?';
      if (!confirm(msg)) {
        e.preventDefault();
        return;
      }

      var required = form.getAttribute('data-pin-required') === '1';
      if (!required) return;

      var pin = window.prompt('Enter approval PIN:');
      if (pin === null) {
        e.preventDefault();
        return;
      }
      pin = String(pin || '').trim();
      if (!pin) {
        e.preventDefault();
        alert('Approval PIN is required for this action.');
        return;
      }
      var pinField = form.querySelector('input[name="approval_pin"]');
      if (pinField) pinField.value = pin;
    });
  });

  document.querySelectorAll('.js-confirm-reception').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      var msg = form.getAttribute('data-confirm') || 'Submit this request?';
      if (!confirm(msg)) {
        e.preventDefault();
      }
    });
  });

  document.querySelectorAll('.js-unlock-edit').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var form = btn.closest('form');
      if (!form) return;
      var pin = window.prompt('Enter admin approval PIN to unlock editing:');
      if (pin === null) return;
      pin = String(pin || '').trim();
      if (!pin) {
        alert('PIN is required to unlock this item.');
        return;
      }

      var pinField = form.querySelector('.edit-approval-pin');
      if (pinField) pinField.value = pin;
      form.querySelectorAll('.edit-lockable').forEach(function (el) {
        el.disabled = false;
      });
      var saveBtn = form.querySelector('.edit-save-btn');
      if (saveBtn) saveBtn.disabled = false;
      btn.disabled = true;
      btn.textContent = 'Unlocked';
    });
  });
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
