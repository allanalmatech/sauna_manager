<?php
// includes/sidebar_reception.php
if (!isset($base)) {
    $base = rtrim($APP['base_url'] ?? '', '/');
}
?>

<style>
/* Sidebar layout */
.reception-sidebar {
    width: 240px;
    min-height: 100vh;
    background: #0d6efd;
    color: #fff;
}

.reception-sidebar .brand {
    font-size: 1.2rem;
    font-weight: 600;
    padding: 1rem;
    border-bottom: 1px solid rgba(255,255,255,.2);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: .5rem;
}

.sidebar-toggle-btn{
    border: 1px solid rgba(255,255,255,.3);
    background: rgba(255,255,255,.12);
    color: #fff;
    border-radius: 8px;
    font-size: .9rem;
    line-height: 1;
    width: 32px;
    height: 32px;
}

.reception-sidebar .nav-icon{
    width: 1.35rem;
    text-align: center;
    display: inline-block;
}

.reception-sidebar a {
    color: rgba(255,255,255,.9);
    text-decoration: none;
}

.reception-sidebar .nav-link {
    padding: .65rem 1rem;
    border-radius: .25rem;
    margin: .15rem .5rem;
}

.reception-sidebar .nav-link:hover,
.reception-sidebar .nav-link.active {
    background: rgba(255,255,255,.2);
    color: #fff;
}

.reception-sidebar .nav-section {
    font-size: .75rem;
    text-transform: uppercase;
    opacity: .7;
    padding: .75rem 1rem .25rem;
}

.app-wrapper {
    display: flex;
}

.app-content {
    flex-grow: 1;
    padding: 1rem 1.25rem;
    background: #f8f9fa;
}
</style>

<div class="app-wrapper">
  <aside class="reception-sidebar">
    <div class="brand">
      <div>
        <div>🧖 Sauna Manager</div>
        <div class="small opacity-75 sidebar-sub">Reception</div>
      </div>
      <button type="button" class="sidebar-toggle-btn" data-sidebar-toggle aria-label="Toggle sidebar">☰</button>
    </div>

    <nav class="mt-2">

      <div class="nav-section">Dashboard</div>
      <a class="nav-link" href="<?php echo $base; ?>/reception/dashboard.php">
        <span class="nav-icon">📊</span><span class="nav-label">Dashboard</span>
      </a>

      <div class="nav-section">Sauna</div>
      <a class="nav-link" href="<?php echo $base; ?>/reception/new_receipt.php">
        <span class="nav-icon">🧾</span><span class="nav-label">New Sauna Receipt</span>
      </a>
      <a class="nav-link" href="<?php echo $base; ?>/reception/receipt_view.php">
        <span class="nav-icon">🔍</span><span class="nav-label">Scan / View Receipt</span>
      </a>

      <div class="nav-section">Sales</div>
      <a class="nav-link" href="<?php echo $base; ?>/reception/new_sale.php">
        <span class="nav-icon">🛒</span><span class="nav-label">Sell Drinks / Items</span>
      </a>
      <a class="nav-link" href="<?php echo $base; ?>/reception/sales_list.php">
        <span class="nav-icon">📦</span><span class="nav-label">Sales History</span>
      </a>
      <a class="nav-link" href="<?php echo $base; ?>/reception/products_entry.php">
        <span class="nav-icon">📝</span><span class="nav-label">Product Entry</span>
      </a>
      <a class="nav-link" href="<?php echo $base; ?>/reception/manage_stock.php">
        <span class="nav-icon">📥</span><span class="nav-label">Manage Stock</span>
      </a>
      <a class="nav-link" href="<?php echo $base; ?>/reception/expenses.php">
        <span class="nav-icon">💸</span><span class="nav-label">Expenses</span>
      </a>
      <a class="nav-link" href="<?php echo $base; ?>/reception/expenses_report.php">
        <span class="nav-icon">📈</span><span class="nav-label">Expense Report</span>
      </a>

      <div class="nav-section">Finance</div>
      <a class="nav-link" href="<?php echo $base; ?>/reception/banking_view.php">
        <span class="nav-icon">🏦</span><span class="nav-label">Declare Banking</span>
      </a>

      <div class="nav-section">Account</div>
      <a class="nav-link" href="<?php echo $base; ?>/logout.php"
         onclick="return confirm('Logout from system?');">
        <span class="nav-icon">🚪</span><span class="nav-label">Logout</span>
      </a>

    </nav>
  </aside>

  <main class="app-content">
