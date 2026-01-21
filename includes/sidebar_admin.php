<?php
// includes/sidebar_admin.php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
$base = rtrim($APP['base_url'] ?? '', '/');

$currentPath = $_SERVER['REQUEST_URI'] ?? '';
function active_link(string $needle, string $currentPath): string {
    return (strpos($currentPath, $needle) !== false) ? 'active' : '';
}
?>
<div class="app-shell">

  <aside class="sidebar">
    <div class="brand">
      <div style="font-size:14px; opacity:.85;">Sauna Manager</div>
      <div style="font-size:12px; opacity:.6;">Admin Panel</div>
    </div>

    <a class="<?php echo active_link('/admin/dashboard.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/dashboard.php">Dashboard</a>
    <a class="<?php echo active_link('/admin/users.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/users.php">Users</a>
    <a class="<?php echo active_link('/admin/services.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/services.php">Services</a>
    <a class="<?php echo active_link('/admin/products.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/products.php">Products</a>
    <a class="<?php echo active_link('/admin/receipts.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/receipts.php">Receipts</a>
    <a class="<?php echo active_link('/admin/expenses.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/expenses.php">Expenses</a>
    <a class="<?php echo active_link('/admin/banking.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/banking.php">Banking</a>
    <a class="<?php echo active_link('/admin/reports.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/reports.php">Reports</a>
    <a class="<?php echo active_link('/admin/finance_report.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/finance_report.php">Finance</a>

    <div style="height:10px;"></div>
    <hr style="border-color: rgba(255,255,255,.10); margin: 10px 14px;">
    <a href="<?php echo $base; ?>../logout.php">Logout</a>
  </aside>

  <section class="content">
