<?php
// reception/banking_list.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

require_login();

// allow receptionist + admin only
if (!in_array($_SESSION['role'] ?? '', ['receptionist', 'admin'], true)) {
    header("Location: " . rtrim($APP['base_url'] ?? '', '/') . "/index.php");
    exit;
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set($APP['timezone'] ?? 'Africa/Kampala');

$base = rtrim($APP['base_url'] ?? '', '/');
$currency = $APP['currency'] ?? 'UGX';

function h($s): string { return htmlspecialchars((string)$s); }
function nf($n): string { return number_format((float)$n, 0); }
function norm_status(string $s): string { return strtolower(trim($s)); }

function status_badge(string $status): string {
    $s = strtolower(trim($status));
    $map = [
        'approved' => 'badge-approved',
        'pending'  => 'badge-pending',
        'rejected' => 'badge-rejected',
        'locked'   => 'badge-locked',
    ];
    $cls = $map[$s] ?? 'badge-locked';
    return '<span class="badge-status '.$cls.'">'.h(strtoupper($s)).'</span>';
}




/**
 * Workflow:
 * pending  => Edit
 * approved => Request Edit
 * locked   => no edit
 * rejected => treat like pending (editable). Change if you want.
 */
function edit_mode_for_status(string $status): string {
    $s = norm_status($status);
    if ($s === 'pending') return 'editable';
    if ($s === 'approved') return 'request';
    if ($s === 'locked') return 'locked';
    if ($s === 'rejected') return 'editable';
    return 'locked';
}

// ---------------- filters ----------------
$from   = trim((string)($_GET['from'] ?? ''));
$to     = trim((string)($_GET['to'] ?? ''));
$status = norm_status((string)($_GET['status'] ?? ''));

$where = "WHERE 1=1";
$params = [];
$types = "";

// ✅ correct column is declaration_date (not declared_at)
if ($from !== '') {
    $where .= " AND DATE(b.declaration_date) >= ?";
    $types .= "s";
    $params[] = $from;
}
if ($to !== '') {
    $where .= " AND DATE(b.declaration_date) <= ?";
    $types .= "s";
    $params[] = $to;
}

// optional status filter (includes locked)
$allowed_status = ['pending','approved','rejected','locked'];
if ($status !== '' && in_array($status, $allowed_status, true)) {
    $where .= " AND LOWER(b.status) = ?";
    $types .= "s";
    $params[] = $status;
}

// ---------------- Pagination ----------------
$page = (int)($_GET['page'] ?? 1);
if ($page < 1) $page = 1;

$per_page = 15;
$offset   = ($page - 1) * $per_page;

// count
$sqlCount = "SELECT COUNT(*) AS c FROM banking_declarations b {$where}";
$stC = $mysqli->prepare($sqlCount);
if ($types !== '') $stC->bind_param($types, ...$params);
$stC->execute();
$rsC = $stC->get_result();
$total_rows = (int)($rsC ? ($rsC->fetch_assoc()['c'] ?? 0) : 0);
$stC->close();

$total_pages = (int)ceil($total_rows / $per_page);

// ---------------- fetch data ----------------
// ✅ Uses your real schema columns:
// declaration_date, amount_banked, cash_at_hand_after, status, notes, declared_by
$sql = "
SELECT
  b.id,
  b.declaration_no,
  b.declaration_date,
  b.shift,
  b.opening_float,
  b.expected_cash,
  b.declared_cash,
  b.amount_banked,
  b.cash_at_hand_after,
  b.variance,
  b.notes,
  b.status,
  u.full_name AS declared_by_name,

  -- ✅ approved edit request (not applied yet)
  er.id AS approved_req_id

FROM banking_declarations b
LEFT JOIN users u ON u.id = b.declared_by

LEFT JOIN banking_declaration_edit_requests er
  ON er.declaration_id = b.id
 AND LOWER(er.status) = 'approved'
 AND er.applied_at IS NULL

{$where}
ORDER BY b.declaration_date DESC, b.id DESC
LIMIT ? OFFSET ?
";


$stmt = $mysqli->prepare($sql);

// bind filter params + limit/offset
$bindTypes = $types . "ii";
$bindValues = array_merge($params, [$per_page, $offset]);
$stmt->bind_param($bindTypes, ...$bindValues);

$stmt->execute();
$rs = $stmt->get_result();

$rows = [];
$page_banked = 0.0;
$page_cash_after = 0.0;

if ($rs) {
    while ($r = $rs->fetch_assoc()) {
        $rows[] = $r;
        $page_banked += (float)$r['amount_banked'];
        $page_cash_after += (float)$r['cash_at_hand_after'];
    }
}
$stmt->close();

$page_title = "Banking Declarations";
require_once __DIR__ . '/../includes/header.php';

if (($_SESSION['role'] ?? '') === 'admin') {
    require_once __DIR__ . '/../includes/sidebar_admin.php';
} else {
    require_once __DIR__ . '/../includes/sidebar_reception.php';
}
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <div>
    <h4 class="mb-0">Banking Declarations</h4>
    <small class="text-muted">All declared bankings and cash balances</small>
  </div>
  <div class="d-flex gap-2">
    <a class="btn btn-primary" href="<?php echo $base; ?>/reception/banking_new.php">
      + New Declaration
    </a>
  </div>
</div>

<div class="card shadow-sm mb-3">
  <div class="card-body">
    <form class="row g-2 align-items-end" method="get">
      <div class="col-12 col-md-3">
        <label class="form-label">From</label>
        <input type="date" name="from" class="form-control" value="<?php echo h($from); ?>">
      </div>
      <div class="col-12 col-md-3">
        <label class="form-label">To</label>
        <input type="date" name="to" class="form-control" value="<?php echo h($to); ?>">
      </div>
      <div class="col-12 col-md-3">
        <label class="form-label">Status</label>
        <select name="status" class="form-select">
          <option value="">All</option>
          <?php foreach (['pending'=>'Pending','approved'=>'Approved','locked'=>'Locked','rejected'=>'Rejected'] as $k=>$v): ?>
            <option value="<?php echo h($k); ?>" <?php echo ($status === $k ? 'selected' : ''); ?>>
              <?php echo h($v); ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-12 col-md-3 d-grid">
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
          <th>Decl #</th>
          <th>Shift</th>
          <th>Status</th>
          <th class="text-end">Banked</th>
          <th class="text-end">Cash After</th>
          <th class="text-end">Variance</th>
          <th>Notes</th>
          <th>Declared By</th>
          <th class="text-end">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr>
            <td colspan="10" class="text-muted p-3">No banking records found.</td>
          </tr>
        <?php else: foreach ($rows as $r): ?>
          <?php
            $st = norm_status((string)$r['status']);
            $mode = edit_mode_for_status($st);

            $var = (float)$r['variance'];
            $varClass = ($var < 0) ? 'text-danger' : 'text-success';

            $viewUrl = $base . "/reception/banking_view.php?id=" . (int)$r['id'];
            $editUrl = $base . "/reception/banking_edit.php?id=" . (int)$r['id'];
            $reqUrl  = $base . "/reception/banking_edit_request.php?id=" . (int)$r['id'];
          ?>
          <tr>
            <td><?php echo h(date('Y-m-d', strtotime((string)$r['declaration_date']))); ?></td>
            <td class="fw-semibold"><?php echo h((string)$r['declaration_no']); ?></td>
            <td><?php echo h((string)($r['shift'] ?? '—')); ?></td>
            <td><?php echo status_badge($r['status']); ?></td>


            <td class="text-end fw-semibold"><?php echo nf($r['amount_banked']); ?> <?php echo h($currency); ?></td>
            <td class="text-end"><?php echo nf($r['cash_at_hand_after']); ?> <?php echo h($currency); ?></td>
            <td class="text-end fw-semibold <?php echo $varClass; ?>"><?php echo nf($r['variance']); ?> <?php echo h($currency); ?></td>

            <td class="text-muted"><?php echo h((string)($r['notes'] ?? '')); ?></td>
            <td><?php echo h((string)($r['declared_by_name'] ?? '—')); ?></td>

            <td class="text-end">
              <a class="btn btn-sm btn-outline-primary" href="<?php echo h($viewUrl); ?>">View</a>

              <?php if ($mode === 'editable'): ?>
                <a class="btn btn-sm btn-outline-secondary" href="<?php echo h($editUrl); ?>">Edit</a>
              <?php elseif ($mode === 'request'): ?>
                <a class="btn btn-sm btn-outline-warning" href="<?php echo h($reqUrl); ?>">Request Edit</a>
              <?php else: ?>
                <button type="button" class="btn btn-sm btn-outline-dark" disabled>Locked</button>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>

      <?php if ($rows): ?>
      <tfoot class="table-light">
        <tr>
          <th colspan="4">Page Totals</th>
          <th class="text-end"><?php echo nf($page_banked); ?> <?php echo h($currency); ?></th>
          <th class="text-end"><?php echo nf($page_cash_after); ?> <?php echo h($currency); ?></th>
          <th colspan="4"></th>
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
          $href = $base . "/reception/banking_list.php?" . http_build_query($qs);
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
