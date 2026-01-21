<?php
// reception/sales_list.php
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

// ---------------- Filters ----------------
$from = trim($_GET['from'] ?? '');
$to   = trim($_GET['to'] ?? '');
$q    = trim($_GET['q'] ?? ''); // sale_no search
$pm   = trim($_GET['pm'] ?? ''); // payment method

$where = "WHERE 1=1";
$params = [];
$types = "";

// date range
if ($from !== '') {
    $where .= " AND DATE(s.created_at) >= ?";
    $types .= "s";
    $params[] = $from;
}
if ($to !== '') {
    $where .= " AND DATE(s.created_at) <= ?";
    $types .= "s";
    $params[] = $to;
}

// search by sale no
if ($q !== '') {
    $where .= " AND s.sale_no LIKE ?";
    $types .= "s";
    $params[] = "%" . $q . "%";
}

// filter by payment method
$allowed_pm = ['cash', 'mobile_money', 'card', 'other'];
if ($pm !== '' && in_array($pm, $allowed_pm, true)) {
    $where .= " AND s.payment_method = ?";
    $types .= "s";
    $params[] = $pm;
}

// ---------------- Pagination ----------------
$page = (int)($_GET['page'] ?? 1);
if ($page < 1) $page = 1;

$per_page = 15;
$offset = ($page - 1) * $per_page;

// count
$sqlCount = "SELECT COUNT(*) AS c FROM sales s {$where}";
$stC = $mysqli->prepare($sqlCount);
if ($types !== '') $stC->bind_param($types, ...$params);
$stC->execute();
$rsC = $stC->get_result();
$total_rows = (int)($rsC ? ($rsC->fetch_assoc()['c'] ?? 0) : 0);
$stC->close();

$total_pages = (int)ceil($total_rows / $per_page);

// list query
$sql = "
SELECT
  s.id, s.sale_no, s.total_amount, s.payment_method, s.created_at,
  u.full_name AS cashier
FROM sales s
LEFT JOIN users u ON u.id = s.created_by
{$where}
ORDER BY s.created_at DESC
LIMIT {$per_page} OFFSET {$offset}
";
$st = $mysqli->prepare($sql);
if ($types !== '') $st->bind_param($types, ...$params);
$st->execute();
$rs = $st->get_result();

$rows = [];
$total_amount = 0.0;
if ($rs) {
    while ($r = $rs->fetch_assoc()) {
        $rows[] = $r;
        $total_amount += (float)$r['total_amount'];
    }
}
$st->close();

// ---------------- Page ----------------
$page_title = "Sales History";
require_once __DIR__ . '/../includes/header.php';
if (($_SESSION['role'] ?? '') === 'admin') {
    require_once __DIR__ . '/../includes/sidebar_admin.php';
} else {
    require_once __DIR__ . '/../includes/sidebar_reception.php';
}
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Sales History</h4>
    <small class="text-muted">All POS sales made by reception.</small>
  </div>
  <div class="d-flex gap-2">
    <a class="btn btn-primary" href="<?php echo $base; ?>/reception/pos_new_sale.php">+ New Sale</a>
  </div>
</div>

<div class="card shadow-sm mb-3">
  <div class="card-body">
    <form class="row g-2 align-items-end" method="get">
      <div class="col-12 col-md-3">
        <label class="form-label">From</label>
        <input type="date" class="form-control" name="from" value="<?php echo h($from); ?>">
      </div>
      <div class="col-12 col-md-3">
        <label class="form-label">To</label>
        <input type="date" class="form-control" name="to" value="<?php echo h($to); ?>">
      </div>
      <div class="col-12 col-md-3">
        <label class="form-label">Sale #</label>
        <input type="text" class="form-control" name="q" placeholder="SALE-..." value="<?php echo h($q); ?>">
      </div>
      <div class="col-12 col-md-3">
        <label class="form-label">Payment</label>
        <select class="form-select" name="pm">
          <option value="">All</option>
          <?php foreach (['cash'=>'Cash','mobile_money'=>'Mobile Money','card'=>'Card','other'=>'Other'] as $k=>$v): ?>
            <option value="<?php echo h($k); ?>" <?php echo ($pm===$k?'selected':''); ?>><?php echo h($v); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-12 d-grid mt-2">
        <button class="btn btn-outline-primary">Filter</button>
      </div>
    </form>
  </div>
</div>

<div class="card shadow-sm">
  <div class="table-responsive">
    <table class="table table-sm mb-0 align-middle">
      <thead class="table-light">
        <tr>
          <th>Date</th>
          <th>Sale #</th>
          <th>Cashier</th>
          <th>Payment</th>
          <th class="text-end">Amount</th>
          <th class="text-end">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr>
            <td colspan="6" class="text-muted p-3">No sales found.</td>
          </tr>
        <?php else: foreach ($rows as $r): ?>
          <tr>
            <td><?php echo h(date('Y-m-d H:i', strtotime($r['created_at']))); ?></td>
            <td class="fw-semibold"><?php echo h($r['sale_no']); ?></td>
            <td><?php echo h($r['cashier'] ?? '—'); ?></td>
            <td><span class="badge text-bg-light"><?php echo h(strtoupper($r['payment_method'])); ?></span></td>
            <td class="text-end fw-semibold"><?php echo nf($r['total_amount']); ?> <?php echo h($currency); ?></td>
            <td class="text-end">
              <a class="btn btn-sm btn-outline-primary"
                 href="<?php echo $base; ?>/reception/sale_view.php?id=<?php echo (int)$r['id']; ?>">
                View
              </a>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>

      <?php if ($rows): ?>
      <tfoot class="table-light">
        <tr>
          <th colspan="4">Page Total</th>
          <th class="text-end"><?php echo nf($total_amount); ?> <?php echo h($currency); ?></th>
          <th></th>
        </tr>
      </tfoot>
      <?php endif; ?>
    </table>
  </div>
</div>

<?php if ($total_pages > 1): ?>
  <nav class="mt-3">
    <ul class="pagination">
      <?php
        $qs = $_GET;
        for ($p=1; $p<=$total_pages; $p++):
          $qs['page'] = $p;
          $href = $base . "/reception/sales_list.php?" . http_build_query($qs);
      ?>
        <li class="page-item <?php echo ($p===$page?'active':''); ?>">
          <a class="page-link" href="<?php echo h($href); ?>"><?php echo $p; ?></a>
        </li>
      <?php endfor; ?>
    </ul>
  </nav>
<?php endif; ?>

</main>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
