<?php
// includes/sidebar_admin.php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
$base = rtrim($APP['base_url'] ?? '', '/');

$currentPath = $_SERVER['REQUEST_URI'] ?? '';
function active_link(string $needle, string $currentPath): string {
    return (strpos($currentPath, $needle) !== false) ? 'active' : '';
}

$pending_products_count = 0;
if (isset($mysqli) && $mysqli instanceof mysqli) {
    $rsPending = $mysqli->query("SELECT COUNT(*) AS cnt FROM products WHERE COALESCE(approval_status,'Approved')='Pending'");
    if ($rsPending) {
        $rowPending = $rsPending->fetch_assoc();
        $pending_products_count = (int)($rowPending['cnt'] ?? 0);
    }
}
?>
<div class="app-shell">

  <aside class="sidebar">
    <div class="brand">
      <div>
        <div style="font-size:14px; opacity:.85;">Sauna Manager</div>
        <div class="sidebar-sub" style="font-size:12px; opacity:.6;">Admin Panel</div>
      </div>
      <button type="button" class="sidebar-toggle-btn" data-sidebar-toggle aria-label="Toggle sidebar">☰</button>
    </div>

    <a class="<?php echo active_link('/admin/dashboard.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/dashboard.php"><span class="nav-icon">D</span><span class="nav-label">Dashboard</span></a>
    <a class="<?php echo active_link('/admin/users.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/users.php"><span class="nav-icon">U</span><span class="nav-label">Users</span></a>
    <a class="<?php echo active_link('/admin/services.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/services.php"><span class="nav-icon">S</span><span class="nav-label">Services</span></a>
    <a class="<?php echo active_link('/admin/products.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/products.php">
      <span class="nav-icon">P</span>
      <span class="nav-label">Products<?php if ($pending_products_count > 0): ?> <span class="badge text-bg-warning text-dark"><?php echo (int)$pending_products_count; ?></span><?php endif; ?></span>
    </a>
    <a class="<?php echo active_link('/admin/receipts.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/receipts.php"><span class="nav-icon">R</span><span class="nav-label">Receipts</span></a>
    <a class="<?php echo active_link('/admin/expenses.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/expenses.php"><span class="nav-icon">E</span><span class="nav-label">Expenses</span></a>
    <a class="<?php echo active_link('/admin/banking.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/banking.php"><span class="nav-icon">B</span><span class="nav-label">Banking</span></a>
    <a class="<?php echo active_link('/admin/reports.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/reports.php"><span class="nav-icon">Rp</span><span class="nav-label">Reports</span></a>
    <a class="<?php echo active_link('/admin/audit_trails.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/audit_trails.php"><span class="nav-icon">AT</span><span class="nav-label">Audit Trails</span></a>
    <a class="<?php echo active_link('/admin/finance_report.php', $currentPath); ?>" href="<?php echo $base; ?>/admin/finance_report.php"><span class="nav-icon">F</span><span class="nav-label">Finance</span></a>

    <div style="height:10px;"></div>
    <hr style="border-color: rgba(255,255,255,.10); margin: 10px 14px;">
    <a href="<?php echo $base; ?>/logout.php"><span class="nav-icon">L</span><span class="nav-label">Logout</span></a>
  </aside>

  <section class="content">
