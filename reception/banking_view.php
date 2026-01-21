<?php
// reception/banking_list.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

// OPTIONAL notifications (used when receptionist creates edit requests)
$hasNotify = file_exists(__DIR__ . '/../includes/notifications.php');
if ($hasNotify) require_once __DIR__ . '/../includes/notifications.php';

require_login();
if (!in_array($_SESSION['role'] ?? '', ['receptionist', 'admin'], true)) {
    header("Location: " . rtrim($APP['base_url'] ?? '', '/') . "/index.php");
    exit;
}

if (session_status() === PHP_SESSION_NONE) session_start();

date_default_timezone_set($APP['timezone'] ?? 'Africa/Kampala');

$base     = rtrim($APP['base_url'] ?? '', '/');
$currency = $APP['currency'] ?? 'UGX';

function h($s): string { return htmlspecialchars((string)$s); }
function nf($n): string { return number_format((float)$n, 0); }
function norm_status(string $s): string { return strtolower(trim($s)); }

// CSRF
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function status_badge(string $status): string {
    $s = norm_status($status);
    $map = [
        'approved' => 'text-bg-success',
        'pending'  => 'text-bg-warning',
        'rejected' => 'text-bg-danger',
        'locked'   => 'text-bg-dark',
    ];
    $cls = $map[$s] ?? 'text-bg-secondary';
    return '<span class="badge ' . $cls . '">' . h(strtoupper($s ?: 'unknown')) . '</span>';
}

/**
 * Decide edit mode on receptionist pages:
 * - pending  => editable
 * - approved => editable ONLY IF there is an APPROVED edit-request, else must request
 * - locked   => not editable
 * - rejected => treat like pending (editable) (you can change)
 */
function edit_mode_for_status(string $status): string {
    $s = norm_status($status);
    if ($s === 'pending') return 'editable';
    if ($s === 'approved') return 'approved';
    if ($s === 'locked') return 'locked';
    if ($s === 'rejected') return 'editable'; // change if you want
    return 'locked';
}

// ---------------- Filters ----------------
$from   = trim($_GET['from'] ?? '');
$to     = trim($_GET['to'] ?? '');
$status = trim($_GET['status'] ?? '');

$where = "WHERE 1=1";
$params = [];
$types = "";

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

$allowed_status = ['pending','approved','rejected','locked'];
if ($status !== '' && in_array(strtolower($status), $allowed_status, true)) {
    $where .= " AND LOWER(b.status) = ?";
    $types .= "s";
    $params[] = strtolower($status);
}

// ---------------- Pagination ----------------
$page = (int)($_GET['page'] ?? 1);
if ($page < 1) $page = 1;

$per_page = 15;
$offset = ($page - 1) * $per_page;

// count
$sqlCount = "SELECT COUNT(*) AS c FROM banking_declarations b {$where}";
$stC = $mysqli->prepare($sqlCount);
if ($types !== '') $stC->bind_param($types, ...$params);
$stC->execute();
$rsC = $stC->get_result();
$total_rows = (int)($rsC ? ($rsC->fetch_assoc()['c'] ?? 0) : 0);
$stC->close();

$total_pages = (int)ceil($total_rows / $per_page);

// ---------------- list (with edit-request status) ----------------
// We fetch latest APPROVED request id and latest PENDING request id per declaration.
$sql = "
SELECT
  b.id,
  b.declaration_no,
  b.declaration_date,
  b.shift,
  b.expected_cash,
  b.declared_cash,
  b.amount_banked,
  b.cash_at_hand_after,
  b.variance,
  b.bank_name,
  b.bank_account,
  b.deposit_reference,
  b.notes,
  b.status,
  b.created_at,
  u1.full_name AS declared_by_name,
  u2.full_name AS approved_by_name,

  aer.approved_req_id,
  per.pending_req_id

FROM banking_declarations b
LEFT JOIN users u1 ON u1.id = b.declared_by
LEFT JOIN users u2 ON u2.id = b.approved_by

LEFT JOIN (
    SELECT declaration_id, MAX(id) AS approved_req_id
    FROM banking_declaration_edit_requests
    WHERE LOWER(status) = 'approved'
    GROUP BY declaration_id
) aer ON aer.declaration_id = b.id

LEFT JOIN (
    SELECT declaration_id, MAX(id) AS pending_req_id
    FROM banking_declaration_edit_requests
    WHERE LOWER(status) = 'pending'
    GROUP BY declaration_id
) per ON per.declaration_id = b.id

{$where}
ORDER BY b.declaration_date DESC, b.id DESC
LIMIT {$per_page} OFFSET {$offset}
";

$st = $mysqli->prepare($sql);
if ($types !== '') $st->bind_param($types, ...$params);
$st->execute();
$rs = $st->get_result();

$rows = [];
$page_banked = 0.0;
if ($rs) {
    while ($r = $rs->fetch_assoc()) {
        $rows[] = $r;
        $page_banked += (float)$r['amount_banked'];
    }
}
$st->close();

// ---------------- Page ----------------
$page_title = "Banking Declarations";
require_once __DIR__ . '/../includes/header.php';

if (($_SESSION['role'] ?? '') === 'admin') {
    require_once __DIR__ . '/../includes/sidebar_admin.php';
} else {
    require_once __DIR__ . '/../includes/sidebar_reception.php';
}
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Banking Declarations</h4>
    <small class="text-muted">Track expected vs declared cash and banked deposits.</small>
  </div>

  <div class="d-flex gap-2">
    <a class="btn btn-primary" href="<?php echo $base; ?>/reception/banking_new.php">+ New Declaration</a>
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
        <label class="form-label">Status</label>
        <select class="form-select" name="status">
          <option value="">All</option>
          <?php foreach (['pending'=>'Pending','approved'=>'Approved','locked'=>'Locked','rejected'=>'Rejected'] as $k=>$v): ?>
            <option value="<?php echo h($k); ?>" <?php echo (strtolower($status)===$k?'selected':''); ?>>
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
          <th class="text-end">Expected</th>
          <th class="text-end">Declared</th>
          <th class="text-end">Banked</th>
          <th class="text-end">Cash After</th>
          <th class="text-end">Variance</th>
          <th class="text-end">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="10" class="text-muted p-3">No declarations found.</td></tr>
        <?php else: foreach ($rows as $r): ?>
          <?php
            $st = norm_status((string)$r['status']);
            $mode = edit_mode_for_status($st);

            $var = (float)$r['variance'];
            $varClass = ($var < 0) ? 'text-danger' : 'text-success';

            $viewUrl = $base . "/reception/view_declaration.php?id=" . (int)$r['id'];
            $editUrl = $base . "/reception/banking_edit.php?id=" . (int)$r['id'];
            $requestUrl = $base . "/reception/banking_edit_request.php?id=" . (int)$r['id'];

            $approvedReqId = (int)($r['approved_req_id'] ?? 0);
            $pendingReqId  = (int)($r['pending_req_id'] ?? 0);
          ?>
          <tr>
            <td><?php echo h(date('Y-m-d', strtotime((string)$r['declaration_date']))); ?></td>
            <td class="fw-semibold"><?php echo h((string)$r['declaration_no']); ?></td>
            <td><?php echo h((string)($r['shift'] ?? '—')); ?></td>
            <td><?php echo status_badge($st); ?></td>

            <td class="text-end"><?php echo nf($r['expected_cash']); ?> <?php echo h($currency); ?></td>
            <td class="text-end"><?php echo nf($r['declared_cash']); ?> <?php echo h($currency); ?></td>
            <td class="text-end fw-semibold"><?php echo nf($r['amount_banked']); ?> <?php echo h($currency); ?></td>
            <td class="text-end"><?php echo nf($r['cash_at_hand_after']); ?> <?php echo h($currency); ?></td>

            <td class="text-end fw-semibold <?php echo $varClass; ?>">
              <?php echo nf($r['variance']); ?> <?php echo h($currency); ?>
            </td>

            <td class="text-end">
              <a class="btn btn-sm btn-outline-primary" href="<?php echo h($viewUrl); ?>">View</a>

              <?php if ($mode === 'editable'): ?>
                <a class="btn btn-sm btn-outline-secondary" href="<?php echo h($editUrl); ?>">Edit</a>

              <?php elseif ($mode === 'approved'): ?>

                <?php if ($approvedReqId > 0): ?>
                  <!-- ✅ Approved request exists -> allow modal edit -->
                  <button
                    type="button"
                    class="btn btn-sm btn-outline-success btnEditApproved"
                    data-id="<?php echo (int)$r['id']; ?>"
                    data-req="<?php echo $approvedReqId; ?>"
                    data-expected="<?php echo (float)$r['expected_cash']; ?>"
                    data-declared="<?php echo (float)$r['declared_cash']; ?>"
                    data-banked="<?php echo (float)$r['amount_banked']; ?>"
                    data-cashafter="<?php echo (float)$r['cash_at_hand_after']; ?>"
                    data-bankname="<?php echo h((string)($r['bank_name'] ?? '')); ?>"
                    data-bankaccount="<?php echo h((string)($r['bank_account'] ?? '')); ?>"
                    data-depositref="<?php echo h((string)($r['deposit_reference'] ?? '')); ?>"
                    data-notes="<?php echo h((string)($r['notes'] ?? '')); ?>"
                  >
                    Edit
                  </button>

                <?php elseif ($pendingReqId > 0): ?>
                  <!-- pending request exists -->
                  <button type="button" class="btn btn-sm btn-outline-secondary" disabled title="Edit request already sent to admin">
                    Request Sent
                  </button>

                <?php else: ?>
                  <a class="btn btn-sm btn-outline-warning" href="<?php echo h($requestUrl); ?>">Request Edit</a>
                <?php endif; ?>

              <?php elseif ($mode === 'locked'): ?>
                <button type="button" class="btn btn-sm btn-outline-dark" disabled title="Locked by admin">
                  Locked
                </button>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>

      <?php if ($rows): ?>
      <tfoot class="table-light">
        <tr>
          <th colspan="6">Page Total Banked</th>
          <th class="text-end"><?php echo nf($page_banked); ?> <?php echo h($currency); ?></th>
          <th colspan="3"></th>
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

<!-- ✅ Modal: Edit Approved Declaration (only when approved request exists) -->
<div class="modal fade" id="editApprovedModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg">
    <form class="modal-content" method="post" action="<?php echo $base; ?>/reception/banking_update_from_request.php" id="editApprovedForm">
      <div class="modal-header">
        <h5 class="modal-title">Edit Approved Banking Declaration</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body">
        <div class="alert alert-info mb-3">
          Admin approved an edit request. You can now edit this declaration.
        </div>

        <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
        <input type="hidden" name="id" id="m_decl_id">
        <input type="hidden" name="req_id" id="m_req_id">

        <div class="row g-2">
          <div class="col-12 col-md-4">
            <label class="form-label">Expected Cash</label>
            <input type="number" class="form-control" name="expected_cash" id="m_expected_cash" required>
          </div>

          <div class="col-12 col-md-4">
            <label class="form-label">Declared Cash</label>
            <input type="number" class="form-control" name="declared_cash" id="m_declared_cash" required>
          </div>

          <div class="col-12 col-md-4">
            <label class="form-label">Amount Banked</label>
            <input type="number" class="form-control" name="amount_banked" id="m_amount_banked" required>
          </div>

         <div class="col-12 col-md-4">
  <label class="form-label">Cash At Hand After</label>
  <input type="number" class="form-control" id="m_cash_after" readonly>
  <div class="form-text">Auto: Declared Cash − Amount Banked</div>
</div>

<div class="col-12">
  <div class="alert alert-danger d-none mt-2" id="m_err_banked">
    Amount Banked cannot exceed Declared Cash.
  </div>
</div>

          <div class="col-12 col-md-4">
            <label class="form-label">Bank Name</label>
            <input type="text" class="form-control" name="bank_name" id="m_bank_name" maxlength="120">
          </div>

          <div class="col-12 col-md-4">
            <label class="form-label">Bank Account</label>
            <input type="text" class="form-control" name="bank_account" id="m_bank_account" maxlength="120">
          </div>

          <div class="col-12 col-md-6">
            <label class="form-label">Deposit Reference</label>
            <input type="text" class="form-control" name="deposit_reference" id="m_deposit_ref" maxlength="120">
          </div>

          <div class="col-12 col-md-6">
            <label class="form-label">Notes</label>
            <input type="text" class="form-control" name="notes" id="m_notes" maxlength="255">
          </div>
        </div>

        <div class="form-text mt-2">
          Variance will be recalculated on save.
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="m_btn_save"
        onclick="return confirm('Save changes?')">
  Save Changes
</button>

      </div>
    </form>
  </div>
</div>

<script>
(function(){
  const modalEl = document.getElementById('editApprovedModal');

  const elDeclId   = document.getElementById('m_decl_id');
  const elReqId    = document.getElementById('m_req_id');

  const elExpected = document.getElementById('m_expected_cash');
  const elDeclared = document.getElementById('m_declared_cash');
  const elBanked   = document.getElementById('m_amount_banked');
  const elCashAfter= document.getElementById('m_cash_after');

  const elBankName = document.getElementById('m_bank_name');
  const elBankAcc  = document.getElementById('m_bank_account');
  const elDepRef   = document.getElementById('m_deposit_ref');
  const elNotes    = document.getElementById('m_notes');

  const elErrBanked = document.getElementById('m_err_banked');
  const btnSave = document.getElementById('m_btn_save');

  function num(v){
    const n = parseFloat(v);
    return isNaN(n) ? 0 : n;
  }

  function recalc(){
    const declared = num(elDeclared.value);
    const banked   = num(elBanked.value);

    const after = declared - banked;
    elCashAfter.value = after.toFixed(2);

    // validation: banked cannot exceed declared
    const bad = banked > declared;
    if (bad){
      elErrBanked.classList.remove('d-none');
      btnSave.disabled = true;
    } else {
      elErrBanked.classList.add('d-none');
      btnSave.disabled = false;
    }
  }

  // open modal on button click
  document.addEventListener('click', function(e){
    const btn = e.target.closest('.btnEditApproved');
    if (!btn) return;

    elDeclId.value = btn.dataset.id;
    elReqId.value  = btn.dataset.req;

    elExpected.value = btn.dataset.expected || 0;
    elDeclared.value = btn.dataset.declared || 0;
    elBanked.value   = btn.dataset.banked || 0;

    elBankName.value = btn.dataset.bankname || '';
    elBankAcc.value  = btn.dataset.bankaccount || '';
    elDepRef.value   = btn.dataset.depositref || '';
    elNotes.value    = btn.dataset.notes || '';

    recalc();

    const modal = new bootstrap.Modal(modalEl);
    modal.show();
  });

  // live auto-calc
  elDeclared.addEventListener('input', recalc);
  elBanked.addEventListener('input', recalc);

})();
</script>


</main>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
