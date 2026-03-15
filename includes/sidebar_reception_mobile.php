<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
$base = rtrim($APP['base_url'] ?? '', '/');
?>

<!-- HEADER (blue, top only) -->
<div class="mobile-menu-header px-3 py-3"
     style="background:#0d6efd; color:#fff;">
  <div class="fw-semibold">🧖 Sauna Manager</div>
  <div class="small opacity-75">Reception</div>
</div>

<!-- MENU ITEMS -->
<div class="list-group list-group-flush">

  <div class="px-3 pt-3 text-muted small">Dashboard</div>
  <a class="list-group-item list-group-item-action py-2"
     href="<?php echo $base; ?>/reception/dashboard.php">
    📊 Dashboard
  </a>

  <div class="px-3 pt-3 text-muted small">Sauna</div>
  <a class="list-group-item list-group-item-action py-2"
     href="<?php echo $base; ?>/reception/new_receipt.php">
    🧾 New Sauna Receipt
  </a>
  <a class="list-group-item list-group-item-action py-2"
     href="<?php echo $base; ?>/reception/receipt_view.php">
    🔍 Scan / View Receipt
  </a>

  <div class="px-3 pt-3 text-muted small">Sales</div>
  <a class="list-group-item list-group-item-action py-2"
     href="<?php echo $base; ?>/reception/new_sale.php">
    🛒 Sell Drinks / Items
  </a>
  <a class="list-group-item list-group-item-action py-2"
     href="<?php echo $base; ?>/reception/sales_list.php">
    📦 Sales History
  </a>
  <a class="list-group-item list-group-item-action py-2"
     href="<?php echo $base; ?>/reception/products_entry.php">
    📝 Product Entry
  </a>
  <a class="list-group-item list-group-item-action py-2"
     href="<?php echo $base; ?>/reception/manage_stock.php">
    📥 Manage Stock
  </a>
  <a class="list-group-item list-group-item-action py-2"
     href="<?php echo $base; ?>/reception/expenses.php">
    💸 Expenses
  </a>
  <a class="list-group-item list-group-item-action py-2"
     href="<?php echo $base; ?>/reception/expenses_report.php">
    📈 Expense Report
  </a>

  <div class="px-3 pt-3 text-muted small">Finance</div>
  <a class="list-group-item list-group-item-action py-2"
     href="<?php echo $base; ?>/reception/banking_view.php">
    🏦 Declare Banking
  </a>

  <div class="border-top my-2"></div>

  <a class="list-group-item list-group-item-action py-2 text-danger"
     href="<?php echo $base; ?>/logout.php"
     onclick="return confirm('Logout from system?');">
    🚪 Logout
  </a>
</div>
