<?php
// reception/pos_new_sale.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

require_login();
if (!in_array($_SESSION['role'] ?? '', ['receptionist', 'admin'], true)) {
    header("Location: " . rtrim($APP['base_url'] ?? '', '/') . "/index.php");
    exit;
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set($APP['timezone'] ?? 'Africa/Kampala');

$base     = rtrim($APP['base_url'] ?? '', '/');
$currency = $APP['currency'] ?? 'UGX';

function h($s): string { return htmlspecialchars((string)$s); }
function nf($n): string { return number_format((float)$n, 0); }

// ---------------- CSRF ----------------
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ---------------- Flash ----------------
function flash_set(string $type, string $msg): void {
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}
function flash_get(): ?array {
    if (empty($_SESSION['flash'])) return null;
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

$flash = flash_get();

// ---------------- Load active products ----------------
$products = [];
try {
    $rs = $mysqli->query(" 
        SELECT id, name, sku, price, cost, stock_qty, image_path
        FROM products
        WHERE is_active=1 AND COALESCE(approval_status,'Approved')='Approved'
        ORDER BY name ASC
    ");
    if ($rs) while ($r = $rs->fetch_assoc()) $products[] = $r;
} catch (Throwable $e) {
    $products = [];
}

// ---------------- Helpers ----------------
function make_sale_no(): string {
    $rand = strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
    return 'SALE-' . date('Ymd-His') . '-' . $rand;
}

// ---------------- Handle POST ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        flash_set('danger', 'Invalid session. Refresh and try again.');
        header("Location: {$base}/reception/new_sale.php");
        exit;
    }

    $payment_method = trim($_POST['payment_method'] ?? 'cash');
    $allowed_pm = ['cash', 'mobile_money'];
    if (!in_array($payment_method, $allowed_pm, true)) $payment_method = 'cash';

    $items = $_POST['items'] ?? []; // items[product_id] = qty
    if (!is_array($items) || count($items) === 0) {
        flash_set('warning', 'Please select at least one product.');
        header("Location: {$base}/reception/new_sale.php");
        exit;
    }

    // Clean quantities
    $clean = [];
    foreach ($items as $pid => $qty) {
        $pid = (int)$pid;
        $qty = (int)$qty;
        if ($pid > 0 && $qty > 0) $clean[$pid] = $qty;
    }
    if (!$clean) {
        flash_set('warning', 'Please enter quantities greater than 0.');
        header("Location: {$base}/reception/new_sale.php");
        exit;
    }

    // Build a map of product data for selected products
    $ids = array_keys($clean);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('i', count($ids));

    $sql = "
        SELECT id, name, sku, price, cost, stock_qty, is_active
        FROM products
        WHERE id IN ($placeholders)
    ";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param($types, ...$ids);
    $stmt->execute();
    $rs = $stmt->get_result();

    $pmap = [];
    while ($r = $rs->fetch_assoc()) $pmap[(int)$r['id']] = $r;
    $stmt->close();

    // Validate selection (stock + active)
    $errors = [];
    $subtotal = 0.0;
    $total_cost = 0.0;

    foreach ($clean as $pid => $qty) {
        if (!isset($pmap[$pid])) {
            $errors[] = "Product ID {$pid} not found.";
            continue;
        }
        $p = $pmap[$pid];

        if ((int)$p['is_active'] !== 1) {
            $errors[] = "{$p['name']} is not active.";
            continue;
        }

        $stock = (int)$p['stock_qty'];
        if ($qty > $stock) {
            $errors[] = "{$p['name']} has only {$stock} in stock.";
            continue;
        }

        $price = (float)$p['price'];
        $cost  = (float)$p['cost'];

        $subtotal += $price * $qty;
        $total_cost += $cost * $qty;
    }

    if ($errors) {
        flash_set('warning', implode(' ', $errors));
        header("Location: {$base}/reception/new_sale.php");
        exit;
    }

   // Create sale master + sale items + update stock (transaction)
$sale_no     = make_sale_no();
$created_by  = (int)($_SESSION['user_id'] ?? 0);

$mysqli->begin_transaction();

try {
    // 1) Insert sale master FIRST (so we get $sale_id)
    $stSale = $mysqli->prepare("
        INSERT INTO sales (sale_no, total_amount, total_cost, payment_method, created_by, created_at)
        VALUES (?, ?, ?, ?, ?, NOW())
    ");
    if (!$stSale) {
        throw new Exception("Prepare failed (sales): " . $mysqli->error);
    }

    $stSale->bind_param('sddsi', $sale_no, $subtotal, $total_cost, $payment_method, $created_by);

    if (!$stSale->execute()) {
        throw new Exception("Execute failed (sales): " . $stSale->error);
    }

    $sale_id = (int)$stSale->insert_id;
    $stSale->close();

    // 2) Prepare sale_items insert (your real columns)
    $stItem = $mysqli->prepare("
        INSERT INTO sale_items (sale_id, product_id, quantity, unit_price, line_total)
        VALUES (?, ?, ?, ?, ?)
    ");
    if (!$stItem) {
        throw new Exception("Prepare failed (sale_items): " . $mysqli->error);
    }

    // 3) Prepare stock update
    $stStock = $mysqli->prepare("
        UPDATE products
        SET stock_qty = stock_qty - ?
        WHERE id = ?
    ");
    if (!$stStock) {
        throw new Exception("Prepare failed (products stock): " . $mysqli->error);
    }

    // 4) Insert items + reduce stock
    foreach ($clean as $pid => $qty) {
        $p = $pmap[$pid];

        $quantity   = (int)$qty;
        $price      = (float)$p['price'];
        $line_total = $price * $quantity;

        $stItem->bind_param('iiidd', $sale_id, $pid, $quantity, $price, $line_total);

        if (!$stItem->execute()) {
            throw new Exception("Execute failed (sale_items): " . $stItem->error);
        }

        $stStock->bind_param('ii', $quantity, $pid);

        if (!$stStock->execute()) {
            throw new Exception("Execute failed (stock update): " . $stStock->error);
        }
    }

    $stItem->close();
    $stStock->close();

    $mysqli->commit();

    flash_set('success', 'Sale saved successfully.');
    header("Location: {$base}/reception/sale_view.php?id={$sale_id}");
    exit;

} catch (Throwable $e) {
    $mysqli->rollback();
    flash_set('danger', 'Failed to save sale. ' . $e->getMessage());
    header("Location: {$base}/reception/new_sale.php");
    exit;
}

}

// ---------------- Page ----------------
$page_title = "New Sale (POS)";
require_once __DIR__ . '/../includes/header.php';

if (($_SESSION['role'] ?? '') === 'admin') {
    require_once __DIR__ . '/../includes/sidebar_admin.php';
} else {
    require_once __DIR__ . '/../includes/sidebar_reception.php';
}
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">New Sale (POS)</h4>
    <small class="text-muted">Sell drinks/items and automatically reduce stock.</small>
  </div>
  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary" href="<?php echo $base; ?>/reception/dashboard.php">Back</a>
  </div>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo h($flash['type']); ?>">
    <?php echo h($flash['msg']); ?>
  </div>
<?php endif; ?>

<?php if (!$products): ?>
  <div class="alert alert-warning">
    No products found. Go to <b>Admin → Products</b> and add products first.
  </div>

  </main></div>
  <?php require_once __DIR__ . '/../includes/footer.php'; ?>
  <?php exit; ?>
<?php endif; ?>

<style>
.pos-layout{display:grid;grid-template-columns:minmax(0,1fr) 320px;gap:14px;}
.pos-left,.pos-right{background:#f6f8fb;border:1px solid #dbe2eb;border-radius:12px;box-shadow:0 1px 3px rgba(0,0,0,.05);}
.pos-top{padding:10px;border-bottom:1px solid #dbe2eb;position:relative;}
.pos-search-wrap{display:flex;gap:8px;align-items:center;}
.pos-search{padding-left:34px;background:#fff;border:1px solid #cfd6df;border-radius:10px;height:42px;}
.pos-search-icon{position:absolute;left:22px;top:22px;color:#63768a;font-size:14px;}
.pos-hints{position:absolute;left:10px;right:10px;top:56px;z-index:20;background:#fff;border:1px solid #d8dee8;border-radius:10px;max-height:280px;overflow:auto;display:none;}
.pos-hint{display:flex;justify-content:space-between;align-items:center;padding:10px 12px;border-bottom:1px solid #eef2f6;}
.pos-hint:last-child{border-bottom:none;}
.pos-products{padding:10px;}
.pos-products h6{margin:0;font-weight:700;}
.pos-products small{color:#7f8a96;}
.pos-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(128px,1fr));gap:10px;margin-top:10px;}
.pos-card{background:#fff;border:1px solid #dbe2eb;border-radius:12px;overflow:hidden;cursor:pointer;transition:all .12s ease;}
.pos-card:hover{transform:translateY(-1px);border-color:#a9bfd8;}
.pos-thumb{height:88px;background:linear-gradient(135deg,#d8ecff,#b7d3ff);display:flex;align-items:center;justify-content:center;font-weight:800;font-size:20px;color:#164a91;}
.pos-card-body{padding:8px;}
.pos-name{font-size:13px;font-weight:700;line-height:1.2;min-height:30px;}
.pos-price{font-weight:800;color:#0058d5;margin-top:4px;}
.pos-meta{font-size:11px;color:#677787;}

.sale-head{padding:10px;border-bottom:1px solid #dbe2eb;background:#eef2f7;border-radius:12px 12px 0 0;}
.sale-head-top{display:flex;justify-content:space-between;align-items:center;gap:8px;}
.sale-items{padding:12px;min-height:145px;max-height:220px;overflow:auto;border-bottom:1px solid #dbe2eb;}
.sale-empty{text-align:center;color:#8b97a4;padding:24px 8px;font-size:13px;}
.sale-row{display:flex;justify-content:space-between;gap:8px;padding:7px 0;border-bottom:1px dashed #e7edf4;}
.sale-row:last-child{border-bottom:none;}
.sale-controls{display:flex;align-items:center;gap:5px;margin-top:4px;}
.sale-controls button{border:1px solid #c8d4e3;background:#fff;border-radius:6px;width:22px;height:22px;line-height:1;padding:0;}

.sale-totals{padding:10px;border-bottom:1px solid #dbe2eb;font-size:14px;}
.sale-totals .line{display:flex;justify-content:space-between;margin-bottom:6px;}
.sale-totals .line:last-child{margin-bottom:0;font-weight:800;color:#0058d5;}

.payment-box{margin:10px;border:1px solid #dbe2eb;border-radius:12px;background:#fff;padding:10px;}
.payment-box .top{display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;}
.payment-grid{display:grid;grid-template-columns:1fr 1fr;gap:6px;}
.quick-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:6px;margin-top:8px;}
.quick-grid button{border:1px solid #aebdcd;background:#f7fafe;border-radius:8px;padding:6px 4px;font-size:12px;}
.payment-log{margin-top:8px;background:#f4f7fb;border-radius:8px;min-height:28px;padding:6px 8px;color:#708090;font-size:12px;}

.complete-btn{margin:10px;background:#65ad8b;color:#fff;border:none;border-radius:8px;height:42px;font-weight:700;width:calc(100% - 20px);}
.complete-btn:hover{background:#579a7a;}

@media (max-width: 992px){
  .pos-layout{grid-template-columns:1fr;}
}
</style>

<form method="post" id="posForm" autocomplete="off">
  <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
  <div id="itemsInputs"></div>

  <div class="pos-layout">
    <section class="pos-left">
      <div class="pos-top">
        <div class="pos-search-wrap">
          <span class="pos-search-icon">🔍</span>
          <input id="productSearch" class="form-control pos-search" placeholder="Search SKU, name, barcode...">
          <button id="clearSearch" type="button" class="btn btn-sm btn-outline-secondary">Clear</button>
        </div>
        <div id="productHints" class="pos-hints"></div>
      </div>

      <div class="pos-products">
        <h6>Products</h6>
        <small>Tap items to add to cart</small>
        <div id="scanMsg" class="small mt-1"></div>
        <div id="productGrid" class="pos-grid"></div>
      </div>
    </section>

    <aside class="pos-right">
      <div class="sale-head">
        <div class="sale-head-top">
          <div class="fw-semibold">Current Sale</div>
          <button id="clearCartBtn" type="button" class="btn btn-sm btn-outline-secondary">Clear</button>
        </div>
        <small class="text-muted"><span id="itemCount">0</span> items</small>
      </div>

      <div id="saleItems" class="sale-items">
        <div class="sale-empty">Cart is empty</div>
      </div>

      <div class="sale-totals">
        <div class="line"><span class="text-muted">Subtotal</span><span id="subTotal">0</span></div>
        <div class="line"><span class="text-muted">Discount</span><span>0</span></div>
        <div class="line"><span>Grand Total</span><span id="grandTotal">0</span></div>
      </div>

      <div class="payment-box">
        <div class="top">
          <strong>Payment</strong>
          <small class="text-primary"><span id="balanceLabel">Balance</span>: <span id="balance">0</span></small>
        </div>

        <div class="payment-grid">
          <select id="paymentMethod" name="payment_method" class="form-select form-select-sm">
            <option value="cash">Cash</option>
            <option value="mobile_money">Mobile Money</option>
          </select>
          <input id="paymentAmount" type="number" min="0" step="0.01" class="form-control form-control-sm text-end" value="0.00">
        </div>

        <div class="quick-grid">
          <button type="button" data-quick="exact">EXACT</button>
          <button type="button" data-quick="100">+100</button>
          <button type="button" data-quick="500">+500</button>
          <button type="button" data-quick="5000">+5,000</button>
          <button type="button" data-quick="50000">+50,000</button>
          <button id="clearPaymentsBtn" type="button" class="btn btn-outline-danger btn-sm">CLEAR</button>
        </div>

        <div id="paymentLog" class="payment-log">No payments</div>
      </div>

      <button class="complete-btn" type="submit">COMPLETE SALE</button>
    </aside>
  </div>
</form>

<div class="modal fade" id="saleConfirmModal" tabindex="-1" aria-labelledby="saleConfirmModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="saleConfirmModalLabel">Confirm Sale Before Complete</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p class="text-muted mb-2">Review the sale below. If anything is wrong, close this dialog and edit.</p>

        <div class="table-responsive">
          <table class="table table-sm align-middle">
            <thead>
              <tr>
                <th>Item</th>
                <th class="text-end">Qty</th>
                <th class="text-end">Unit</th>
                <th class="text-end">Total</th>
                <th class="text-end">Action</th>
              </tr>
            </thead>
            <tbody id="confirmItemsBody"></tbody>
          </table>
        </div>

        <div class="row g-2 mt-2">
          <div class="col-12 col-md-4">
            <div class="border rounded p-2">
              <div class="small text-muted">Subtotal</div>
              <div class="fw-semibold" id="confirmSubtotal">0</div>
            </div>
          </div>
          <div class="col-12 col-md-4">
            <div class="border rounded p-2">
              <div class="small text-muted">Paid</div>
              <div class="fw-semibold" id="confirmPaid">0</div>
            </div>
          </div>
          <div class="col-12 col-md-4">
            <div class="border rounded p-2">
              <div class="small text-muted">Balance</div>
              <div class="fw-semibold"><span id="confirmBalanceLabel">Balance</span>: <span id="confirmBalance">0</span></div>
            </div>
          </div>
        </div>

        <div class="mt-3">
          <div class="small text-muted mb-1">Payments</div>
          <div id="confirmPayments" class="small border rounded p-2 bg-light">No payments</div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Back & Edit</button>
        <button type="button" id="confirmCompleteBtn" class="btn btn-success">Confirm & Complete Sale</button>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
  const PRODUCTS_LIST = <?php
    $list = [];
    foreach ($products as $p) {
      $list[] = [
        'id' => (int)$p['id'],
        'name' => (string)$p['name'],
        'sku' => trim((string)($p['sku'] ?? '')),
        'price' => (float)$p['price'],
        'stock' => (int)$p['stock_qty'],
        'image' => (string)($p['image_path'] ?? ''),
      ];
    }
    echo json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  ?>;

  const PRODUCTS_BY_ID = {};
  const PRODUCTS_BY_SKU = {};
  PRODUCTS_LIST.forEach((p) => {
    PRODUCTS_BY_ID[p.id] = p;
    if (p.sku) PRODUCTS_BY_SKU[p.sku.toLowerCase()] = p;
  });

  const cart = {};
  const payments = [];

  const form = document.getElementById('posForm');
  const productSearch = document.getElementById('productSearch');
  const clearSearch = document.getElementById('clearSearch');
  const clearCartBtn = document.getElementById('clearCartBtn');
  const productHints = document.getElementById('productHints');
  const productGrid = document.getElementById('productGrid');
  const scanMsg = document.getElementById('scanMsg');
  const saleItems = document.getElementById('saleItems');
  const itemCount = document.getElementById('itemCount');
  const subTotal = document.getElementById('subTotal');
  const grandTotal = document.getElementById('grandTotal');
  const balanceLabel = document.getElementById('balanceLabel');
  const balance = document.getElementById('balance');
  const itemsInputs = document.getElementById('itemsInputs');
  const paymentAmount = document.getElementById('paymentAmount');
  const clearPaymentsBtn = document.getElementById('clearPaymentsBtn');
  const paymentLog = document.getElementById('paymentLog');
  const confirmItemsBody = document.getElementById('confirmItemsBody');
  const confirmSubtotal = document.getElementById('confirmSubtotal');
  const confirmPaid = document.getElementById('confirmPaid');
  const confirmBalanceLabel = document.getElementById('confirmBalanceLabel');
  const confirmBalance = document.getElementById('confirmBalance');
  const confirmPayments = document.getElementById('confirmPayments');
  const confirmCompleteBtn = document.getElementById('confirmCompleteBtn');

  let allowSubmit = false;
  const confirmModalEl = document.getElementById('saleConfirmModal');
  let confirmModal = null;

  function getConfirmModal() {
    if (confirmModal) return confirmModal;
    if (!confirmModalEl) return null;
    if (!window.bootstrap || typeof window.bootstrap.Modal !== 'function') return null;
    confirmModal = new window.bootstrap.Modal(confirmModalEl);
    return confirmModal;
  }

  function normalize(v) { return String(v || '').toLowerCase().trim(); }
  function money(v) { return Math.round(Number(v) || 0).toLocaleString(); }
  function escapeHtml(str) {
    return String(str)
      .replaceAll('&', '&amp;')
      .replaceAll('<', '&lt;')
      .replaceAll('>', '&gt;')
      .replaceAll('"', '&quot;')
      .replaceAll("'", '&#039;');
  }

  function showMsg(text, ok) {
    if (!scanMsg) return;
    scanMsg.textContent = text || '';
    scanMsg.className = ok ? 'small mt-1 text-success' : 'small mt-1 text-danger';
  }

  function searchMatches(q) {
    const x = normalize(q);
    if (!x) return PRODUCTS_LIST;
    return PRODUCTS_LIST.filter((p) => normalize(p.name).includes(x) || normalize(p.sku).includes(x));
  }

  function renderHints() {
    const q = productSearch.value;
    const matches = searchMatches(q).slice(0, 6);
    if (!normalize(q) || !matches.length) {
      productHints.style.display = 'none';
      productHints.innerHTML = '';
      return;
    }

    productHints.innerHTML = matches.map((p) => `
      <div class="pos-hint">
        <div>
          <div class="fw-semibold">${escapeHtml(p.name)}</div>
          <small class="text-muted">${escapeHtml(p.sku || '-')} | Stock ${p.stock}</small>
        </div>
        <button class="btn btn-sm btn-outline-primary" type="button" data-add-product="${p.id}">Add</button>
      </div>
    `).join('');
    productHints.style.display = 'block';
  }

  function renderProductGrid() {
    const matches = searchMatches(productSearch.value);
    if (!matches.length) {
      productGrid.innerHTML = '<div class="text-muted small">No matching products.</div>';
      return;
    }

    productGrid.innerHTML = matches.map((p) => {
      const avatar = escapeHtml((p.name || 'P').split(' ').map((n) => n.charAt(0)).join('').slice(0, 2).toUpperCase());
      const image = String(p.image || '').trim();
      return `
        <button type="button" class="pos-card" data-add-product="${p.id}" ${p.stock <= 0 ? 'disabled' : ''}>
          <div class="pos-thumb">${image ? `<img src="${escapeHtml(image)}" alt="${escapeHtml(p.name)}" style="width:100%;height:100%;object-fit:cover;">` : avatar}</div>
          <div class="pos-card-body">
            <div class="pos-name">${escapeHtml(p.name)}</div>
            <div class="pos-meta">${escapeHtml(p.sku || 'No SKU')}</div>
            <div class="pos-price">${money(p.price)}</div>
          </div>
        </button>
      `;
    }).join('');
  }

  function addToCart(product, qty) {
    if (!product) return;
    const amount = Number(qty || 1);
    if (!cart[product.id]) {
      if (product.stock <= 0) {
        showMsg(product.name + ' is out of stock.', false);
        return;
      }
      cart[product.id] = { ...product, qty: 0 };
    }

    const nextQty = cart[product.id].qty + amount;
    if (nextQty > cart[product.id].stock) {
      showMsg('Stock limit reached for ' + product.name + '.', false);
      return;
    }
    cart[product.id].qty = nextQty;
    showMsg(product.name + ' added.', true);
    renderSale();
  }

  function updateHiddenInputs() {
    itemsInputs.innerHTML = '';
    Object.values(cart).forEach((it) => {
      const inp = document.createElement('input');
      inp.type = 'hidden';
      inp.name = `items[${it.id}]`;
      inp.value = String(it.qty);
      itemsInputs.appendChild(inp);
    });
  }

  function cartTotal() {
    return Object.values(cart).reduce((sum, it) => sum + (it.qty * it.price), 0);
  }

  function paidTotal() {
    return payments.reduce((sum, p) => sum + p.amount, 0);
  }

  function syncBalanceLabels(total, paid) {
    const diff = paid - total;
    const isChange = diff > 0;
    if (balanceLabel) balanceLabel.textContent = isChange ? 'Change' : 'Balance';
    if (confirmBalanceLabel) confirmBalanceLabel.textContent = isChange ? 'Change' : 'Balance';
    const val = isChange ? diff : (total - paid);
    balance.textContent = money(val);
    confirmBalance.textContent = money(val);
  }

  function renderPayments() {
    if (!payments.length) {
      paymentLog.textContent = 'No payments';
      return;
    }
    paymentLog.textContent = payments.map((p) => p.method + ' ' + money(p.amount)).join(' | ');
  }

  function addPaymentEntry(amount) {
    const method = document.getElementById('paymentMethod').value;
    if (!['cash', 'mobile_money'].includes(method)) {
      showMsg('Only Cash and Mobile Money payments are allowed.', false);
      return false;
    }

    const total = cartTotal();
    if (total <= 0) {
      showMsg('Add items before payment.', false);
      return false;
    }

    const val = Number(amount || 0);
    if (!val || val <= 0) {
      showMsg('Enter payment amount first.', false);
      return false;
    }

    payments.push({ method: method, amount: val });
    paymentAmount.value = '0.00';
    renderSale();
    showMsg('Payment added.', true);
    return true;
  }

  function renderSale() {
    const items = Object.values(cart);
    itemCount.textContent = String(items.reduce((n, it) => n + it.qty, 0));

    if (!items.length) {
      saleItems.innerHTML = '<div class="sale-empty">Cart is empty</div>';
      updateHiddenInputs();
      const total = 0;
      subTotal.textContent = money(total);
      grandTotal.textContent = money(total);
      syncBalanceLabels(total, paidTotal());
      renderPayments();
      return;
    }

    saleItems.innerHTML = items.map((it) => `
      <div class="sale-row" data-pid="${it.id}">
        <div>
          <div class="fw-semibold">${escapeHtml(it.name)}</div>
          <small class="text-muted">${escapeHtml(it.sku || 'No SKU')}</small>
          <div class="sale-controls">
            <button type="button" data-op="minus">-</button>
            <small>${it.qty}</small>
            <button type="button" data-op="plus">+</button>
            <button type="button" data-op="remove">x</button>
          </div>
        </div>
        <div class="fw-semibold">${money(it.qty * it.price)}</div>
      </div>
    `).join('');

    const total = cartTotal();
    subTotal.textContent = money(total);
    grandTotal.textContent = money(total);
    syncBalanceLabels(total, paidTotal());
    updateHiddenInputs();
    renderPayments();
    allowSubmit = false;
  }

  function clearSaleState() {
    Object.keys(cart).forEach((k) => delete cart[k]);
    payments.length = 0;
    if (paymentAmount) paymentAmount.value = '0.00';
    allowSubmit = false;
    renderSale();
    showMsg('Cart cleared.', true);
  }

  function renderConfirmSummary() {
    const items = Object.values(cart);
    if (!items.length) {
      confirmItemsBody.innerHTML = '<tr><td colspan="5" class="text-muted">No items in cart.</td></tr>';
    } else {
      confirmItemsBody.innerHTML = items.map((it) => {
        const line = it.qty * it.price;
        return `
          <tr data-cpid="${it.id}">
            <td>${escapeHtml(it.name)}</td>
            <td class="text-end">
              <div class="d-inline-flex align-items-center gap-1">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-cop="minus">-</button>
                <span class="px-1">${it.qty}</span>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-cop="plus">+</button>
              </div>
            </td>
            <td class="text-end">${money(it.price)}</td>
            <td class="text-end fw-semibold">${money(line)}</td>
            <td class="text-end"><button type="button" class="btn btn-sm btn-outline-danger" data-cop="remove">x</button></td>
          </tr>
        `;
      }).join('');
    }

    const total = cartTotal();
    const paid = paidTotal();
    confirmSubtotal.textContent = money(total);
    confirmPaid.textContent = money(paid);
    syncBalanceLabels(total, paid);

    if (!payments.length) {
      confirmPayments.textContent = 'No payments';
    } else {
      confirmPayments.textContent = payments.map((p) => p.method + ' ' + money(p.amount)).join(' | ');
    }
  }

  productSearch.addEventListener('input', () => {
    renderProductGrid();
    renderHints();
  });

  productSearch.addEventListener('keydown', (e) => {
    if (e.key !== 'Enter') return;
    e.preventDefault();

    const q = normalize(productSearch.value);
    if (!q) return;

    const exact = PRODUCTS_BY_SKU[q];
    if (exact) {
      addToCart(exact, 1);
      productSearch.select();
      return;
    }

    const first = searchMatches(q)[0];
    if (first) {
      addToCart(first, 1);
      productSearch.select();
    }
  });

  clearSearch.addEventListener('click', () => {
    productSearch.value = '';
    renderProductGrid();
    renderHints();
    productSearch.focus();
  });

  document.addEventListener('click', (e) => {
    const addBtn = e.target.closest('[data-add-product]');
    if (addBtn) {
      const pid = Number(addBtn.getAttribute('data-add-product') || 0);
      addToCart(PRODUCTS_BY_ID[pid], 1);
      return;
    }

    const opBtn = e.target.closest('[data-op]');
    if (opBtn) {
      const row = opBtn.closest('[data-pid]');
      if (!row) return;
      const pid = Number(row.getAttribute('data-pid') || 0);
      const op = opBtn.getAttribute('data-op');
      if (!cart[pid]) return;

      if (op === 'plus') addToCart(cart[pid], 1);
      if (op === 'minus') {
        cart[pid].qty -= 1;
        if (cart[pid].qty <= 0) delete cart[pid];
        renderSale();
      }
      if (op === 'remove') {
        delete cart[pid];
        renderSale();
      }
      return;
    }

    const copBtn = e.target.closest('[data-cop]');
    if (copBtn) {
      const row = copBtn.closest('[data-cpid]');
      if (!row) return;
      const pid = Number(row.getAttribute('data-cpid') || 0);
      const op = copBtn.getAttribute('data-cop');
      if (!cart[pid]) return;

      if (op === 'plus') addToCart(cart[pid], 1);
      if (op === 'minus') {
        cart[pid].qty -= 1;
        if (cart[pid].qty <= 0) delete cart[pid];
        renderSale();
      }
      if (op === 'remove') {
        delete cart[pid];
        renderSale();
      }
      renderConfirmSummary();
      return;
    }

    const quickBtn = e.target.closest('[data-quick]');
    if (quickBtn) {
      const q = quickBtn.getAttribute('data-quick');
      let nextAmount = 0;
      if (q === 'exact') {
        nextAmount = Math.max(cartTotal() - paidTotal(), 0);
      } else {
        const cur = Number(paymentAmount.value || 0);
        nextAmount = cur + Number(q);
      }
      paymentAmount.value = String(nextAmount);
      addPaymentEntry(nextAmount);
      return;
    }

    if (!productHints.contains(e.target) && e.target !== productSearch) {
      productHints.style.display = 'none';
    }
  });

  if (clearPaymentsBtn) {
    clearPaymentsBtn.addEventListener('click', () => {
      payments.length = 0;
      paymentAmount.value = '0.00';
      renderSale();
      showMsg('Payments cleared.', true);
    });
  }

  if (paymentAmount) {
    paymentAmount.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        addPaymentEntry(Number(paymentAmount.value || 0));
      }
    });
  }

  if (clearCartBtn) {
    clearCartBtn.addEventListener('click', () => {
      clearSaleState();
    });
  }

  form.addEventListener('submit', (e) => {
    if (!Object.keys(cart).length) {
      e.preventDefault();
      showMsg('Please add at least one product.', false);
      return;
    }

    const total = cartTotal();
    const paid = paidTotal();
    if (paid < total) {
      e.preventDefault();
      showMsg('Payment is below total by ' + money(total - paid) + '. Add payment before completing.', false);
      return;
    }

    if (!allowSubmit) {
      e.preventDefault();
      renderConfirmSummary();
      const modal = getConfirmModal();
      if (modal) {
        modal.show();
      } else {
        showMsg('Confirm dialog not ready. Click Complete Sale again.', false);
      }
    }
  });

  if (confirmCompleteBtn) {
    confirmCompleteBtn.addEventListener('click', () => {
      if (paidTotal() < cartTotal()) {
        showMsg('Payment is below total. Add full payment first.', false);
        return;
      }
      allowSubmit = true;
      const modal = getConfirmModal();
      if (modal) modal.hide();
      form.submit();
    });
  }

  renderProductGrid();
  renderSale();
  productSearch.focus();
})();
</script>


</main>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
