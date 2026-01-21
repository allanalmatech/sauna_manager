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
        SELECT id, name, sku, price, cost, stock_qty
        FROM products
        WHERE is_active=1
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
    $allowed_pm = ['cash', 'mobile_money', 'card', 'other'];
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
        header("Location: {$base}/reception/pos_new_sale.php");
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
    header("Location: {$base}/reception/pos_new_sale.php");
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

<form method="post" id="posForm" class="row g-3" autocomplete="off">
  <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">

  <!-- Hidden inputs container (items[ID]=QTY will be generated here) -->
  <div id="itemsInputs"></div>

  <div class="col-12 col-lg-8">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold d-flex align-items-center justify-content-between gap-2">
        <span>Cart</span>

        <!-- SKU scan -->
        <div style="width:260px; max-width:100%;">
          <input id="skuScan" class="form-control form-control-sm"
                 placeholder="Scan SKU..." inputmode="text" autocomplete="off">
        </div>
      </div>

      <div class="card-body border-bottom">
        <div class="text-muted small">
          Tip: Click in the <b>Scan SKU</b> box then scan. Each scan adds +1.
        </div>
        <div id="scanMsg" class="small mt-2"></div>
      </div>

      <div class="table-responsive">
        <table class="table table-sm mb-0 align-middle">
          <thead class="table-light">
            <tr>
              <th>Item</th>
              <th>SKU</th>
              <th class="text-end">Price</th>
              <th class="text-end">Qty</th>
              <th class="text-end">Line Total</th>
              <th class="text-end">Action</th>
            </tr>
          </thead>
          <tbody id="cartBody">
            <tr id="emptyRow">
              <td colspan="6" class="text-muted p-3">Cart is empty. Scan a SKU to add items.</td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="card-body border-top text-muted small">
        Stock is checked before selling. You Cannot sale beyond stock levels available.
      </div>
    </div>
  </div>

  <div class="col-12 col-lg-4">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Payment & Total</div>
      <div class="card-body">
        <div class="mb-3">
          <label class="form-label">Payment Method</label>
          <select name="payment_method" class="form-select">
            <option value="cash">Cash</option>
            <option value="mobile_money">Mobile Money</option>
            <option value="card">Card</option>
            <option value="other">Other</option>
          </select>
        </div>

        <div class="border rounded p-3">
          <div class="d-flex justify-content-between">
            <div class="text-muted">Estimated Total</div>
            <div class="fw-bold"><span id="estTotal">0</span> <?php echo h($currency); ?></div>
          </div>
          <div class="text-muted small mt-2">
            Final total is computed on save (secure).
          </div>
        </div>

        <button class="btn btn-primary w-100 mt-3">Save Sale</button>

        <div class="text-muted small mt-3">
          Stock is reduced automatically after saving.
        </div>
      </div>
    </div>
  </div>
</form>


<script>
(function () {
  // Products from PHP -> JS map by SKU
  const PRODUCTS = <?php
    $map = [];
    foreach ($products as $p) {
      $sku = trim((string)($p['sku'] ?? ''));
      if ($sku !== '') {
        $map[$sku] = [
          'id' => (int)$p['id'],
          'name' => (string)$p['name'],
          'sku' => $sku,
          'price' => (float)$p['price'],
          'stock' => (int)$p['stock_qty'],
        ];
      }
    }
    echo json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  ?>;

  const skuScan   = document.getElementById('skuScan');
  const cartBody  = document.getElementById('cartBody');
  const emptyRow  = document.getElementById('emptyRow');
  const itemsInputs = document.getElementById('itemsInputs');
  const estTotalEl = document.getElementById('estTotal');
  const scanMsgEl  = document.getElementById('scanMsg');

  // Cart state: productId -> {id,name,sku,price,stock,qty}
  const cart = {};

  function money(n){ return Math.round(n).toString(); }

  function setScanMsg(text, ok=false){
    if (!scanMsgEl) return;
    scanMsgEl.textContent = text || '';
    scanMsgEl.className = ok ? 'small mt-2 text-success' : 'small mt-2 text-danger';
  }

  function upsertHiddenInputs(){
    itemsInputs.innerHTML = '';
    Object.values(cart).forEach(it => {
      const inp = document.createElement('input');
      inp.type = 'hidden';
      inp.name = `items[${it.id}]`;
      inp.value = String(it.qty);
      itemsInputs.appendChild(inp);
    });
  }

  function recalcTotal(){
    let total = 0;
    Object.values(cart).forEach(it => total += it.qty * it.price);
    estTotalEl.textContent = money(total);
  }

  function renderCart(){
    // clear existing rows
    cartBody.innerHTML = '';
    const items = Object.values(cart);

    if (!items.length){
      const tr = document.createElement('tr');
      tr.id = 'emptyRow';
      tr.innerHTML = `<td colspan="6" class="text-muted p-3">Cart is empty. Scan a SKU to add items.</td>`;
      cartBody.appendChild(tr);
      upsertHiddenInputs();
      recalcTotal();
      return;
    }

    items.forEach(it => {
      const tr = document.createElement('tr');
      tr.dataset.pid = String(it.id);

      tr.innerHTML = `
        <td class="fw-semibold">${escapeHtml(it.name)}</td>
        <td class="text-muted">${escapeHtml(it.sku)}</td>
        <td class="text-end">${money(it.price)}</td>

        <td class="text-end">
          <div class="d-inline-flex align-items-center gap-1">
            <button type="button" class="btn btn-sm btn-outline-secondary btnMinus">−</button>
            <input type="number" class="form-control form-control-sm text-end qtyInput"
                   value="${it.qty}" min="1" max="${it.stock}" style="width:70px;">
            <button type="button" class="btn btn-sm btn-outline-secondary btnPlus">+</button>
          </div>
          <div class="text-muted small mt-1">Stock: ${it.stock}</div>
        </td>

        <td class="text-end fw-semibold">${money(it.qty * it.price)}</td>

        <td class="text-end">
          <button type="button" class="btn btn-sm btn-outline-danger btnRemove">✕</button>
        </td>
      `;

      cartBody.appendChild(tr);
    });

    upsertHiddenInputs();
    recalcTotal();
  }

  function addBySku(rawSku){
    const sku = (rawSku || '').trim();
    if (!sku) return;

    const p = PRODUCTS[sku];
    if (!p){
      setScanMsg(`SKU not found: ${sku}`);
      return;
    }

    // Already in cart?
    if (!cart[p.id]){
      if (p.stock <= 0){
        setScanMsg(`${p.name} is out of stock.`);
        return;
      }
      cart[p.id] = {...p, qty: 1};
      setScanMsg(`${p.name} added.`, true);
    } else {
      if (cart[p.id].qty + 1 > cart[p.id].stock){
        setScanMsg(`Cannot add more. ${p.name} stock limit reached.`);
        return;
      }
      cart[p.id].qty += 1;
      setScanMsg(`${p.name} qty: ${cart[p.id].qty}`, true);
    }

    renderCart();
  }

  // Event delegation for + / - / X
  cartBody.addEventListener('click', (e) => {
    const btn = e.target;
    const row = btn.closest('tr');
    if (!row) return;

    const pid = parseInt(row.dataset.pid || '0', 10);
    if (!pid || !cart[pid]) return;

    if (btn.classList.contains('btnPlus')){
      if (cart[pid].qty + 1 > cart[pid].stock){
        setScanMsg(`Stock limit reached for ${cart[pid].name}.`);
        return;
      }
      cart[pid].qty += 1;
      renderCart();
    }

    if (btn.classList.contains('btnMinus')){
      cart[pid].qty -= 1;
      if (cart[pid].qty <= 0){
        delete cart[pid];
      }
      renderCart();
    }

    if (btn.classList.contains('btnRemove')){
      delete cart[pid];
      renderCart();
    }
  });

  // Qty input manual edit
  cartBody.addEventListener('input', (e) => {
    const inp = e.target;
    if (!inp.classList.contains('qtyInput')) return;

    const row = inp.closest('tr');
    if (!row) return;

    const pid = parseInt(row.dataset.pid || '0', 10);
    if (!pid || !cart[pid]) return;

    let v = parseInt(inp.value || '1', 10);
    if (isNaN(v) || v < 1) v = 1;
    if (v > cart[pid].stock) v = cart[pid].stock;

    cart[pid].qty = v;
    renderCart();
  });

  // Scanner: most sends Enter at end
  skuScan.addEventListener('keydown', (e) => {
    if (e.key === 'Enter'){
      e.preventDefault();
      addBySku(skuScan.value);
      skuScan.value = '';
    }
  });

  // Keep focus ready for scanner
  window.addEventListener('load', () => skuScan.focus());

  function escapeHtml(str){
    return String(str)
      .replaceAll('&','&amp;')
      .replaceAll('<','&lt;')
      .replaceAll('>','&gt;')
      .replaceAll('"','&quot;')
      .replaceAll("'","&#039;");
  }

  // initial
  renderCart();
})();
</script>


</main>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
