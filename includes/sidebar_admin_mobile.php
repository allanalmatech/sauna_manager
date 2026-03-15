<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
$base = rtrim($APP['base_url'] ?? '', '/');

$currentPath = $_SERVER['REQUEST_URI'] ?? '';
function active_link_m(string $needle, string $currentPath): string {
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
<div class="list-group list-group-flush">
  <div class="px-3 py-3 border-bottom">
    <div class="fw-semibold">Sauna Manager</div>
    <div class="text-muted small">Admin Panel</div>
  </div>

  <a class="list-group-item list-group-item-action <?php echo active_link_m('/admin/dashboard.php', $currentPath); ?>"
     href="<?php echo $base; ?>/admin/dashboard.php">Dashboard</a>

  <a class="list-group-item list-group-item-action <?php echo active_link_m('/admin/users.php', $currentPath); ?>"
     href="<?php echo $base; ?>/admin/users.php">Users</a>

  <a class="list-group-item list-group-item-action <?php echo active_link_m('/admin/services.php', $currentPath); ?>"
     href="<?php echo $base; ?>/admin/services.php">Services</a>

  <a class="list-group-item list-group-item-action d-flex align-items-center justify-content-between <?php echo active_link_m('/admin/products.php', $currentPath); ?>"
     href="<?php echo $base; ?>/admin/products.php">
     <span>Products</span>
     <?php if ($pending_products_count > 0): ?><span class="badge text-bg-warning text-dark"><?php echo (int)$pending_products_count; ?></span><?php endif; ?>
  </a>

  <a class="list-group-item list-group-item-action <?php echo active_link_m('/admin/receipts.php', $currentPath); ?>"
     href="<?php echo $base; ?>/admin/receipts.php">Receipts</a>

  <a class="list-group-item list-group-item-action <?php echo active_link_m('/admin/expenses.php', $currentPath); ?>"
     href="<?php echo $base; ?>/admin/expenses.php">Expenses</a>

  <a class="list-group-item list-group-item-action <?php echo active_link_m('/admin/banking.php', $currentPath); ?>"
     href="<?php echo $base; ?>/admin/banking.php">Banking</a>

  <a class="list-group-item list-group-item-action <?php echo active_link_m('/admin/reports.php', $currentPath); ?>"
     href="<?php echo $base; ?>/admin/reports.php">Reports</a>

  <a class="list-group-item list-group-item-action <?php echo active_link_m('/admin/audit_trails.php', $currentPath); ?>"
     href="<?php echo $base; ?>/admin/audit_trails.php">Audit Trails</a>

  <a class="list-group-item list-group-item-action <?php echo active_link_m('/admin/finance_report.php', $currentPath); ?>"
     href="<?php echo $base; ?>/admin/finance_report.php">Finance</a>

  <div class="border-top my-2"></div>

  <a class="list-group-item list-group-item-action text-danger"
     href="<?php echo $base; ?>/logout.php">Logout</a>
</div>
