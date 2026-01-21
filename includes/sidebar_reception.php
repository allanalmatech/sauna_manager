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
      🧖 Sauna Manager
      <div class="small opacity-75">Reception</div>
    </div>

    <nav class="mt-2">

      <div class="nav-section">Dashboard</div>
      <a class="nav-link" href="<?php echo $base; ?>/reception/dashboard.php">
        📊 Dashboard
      </a>

      <div class="nav-section">Sauna</div>
      <a class="nav-link" href="<?php echo $base; ?>/reception/new_receipt.php">
        🧾 New Sauna Receipt
      </a>
      <a class="nav-link" href="<?php echo $base; ?>/reception/receipt_view.php">
        🔍 Scan / View Receipt
      </a>

      <div class="nav-section">Sales</div>
      <a class="nav-link" href="<?php echo $base; ?>/reception/new_sale.php">
        🛒 Sell Drinks / Items
      </a>
      <a class="nav-link" href="<?php echo $base; ?>/reception/sales_list.php">
        📦 Sales History
      </a>

      <div class="nav-section">Finance</div>
      <a class="nav-link" href="<?php echo $base; ?>/reception/banking_view.php">
        🏦 Declare Banking
      </a>

      <div class="nav-section">Account</div>
      <a class="nav-link" href="<?php echo $base; ?>/logout.php"
         onclick="return confirm('Logout from system?');">
        🚪 Logout
      </a>

    </nav>
  </aside>

  <main class="app-content">
