<?php
// admin/banking.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

// OPTIONAL (recommended) if you created it
$hasNotify = file_exists(__DIR__ . '/../includes/notifications.php');
if ($hasNotify) require_once __DIR__ . '/../includes/notifications.php';

require_login();
require_role('admin');

if (session_status() === PHP_SESSION_NONE) session_start();

date_default_timezone_set($APP['timezone'] ?? 'Africa/Kampala');
$base = rtrim($APP['base_url'] ?? '', '/');
$currency = $APP['currency'] ?? 'UGX';

function h($s): string { return htmlspecialchars((string)$s); }
function nf($n): string { return number_format((float)$n, 0); }

// -------------------- Flash helpers --------------------
function flash_set(string $type, string $msg): void {
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}
function flash_get(): ?array {
    if (empty($_SESSION['flash'])) return null;
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

// -------------------- CSRF --------------------
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// -------------------- Status helpers --------------------
function norm_status(string $s): string {
    return strtolower(trim($s));
}
function status_badge(string $status): string {
    $s = norm_status($status);
    $map = [
        'approved' => 'text-bg-success', // green
        'pending'  => 'text-bg-warning', // orange
        'rejected' => 'text-bg-danger',  // red
        'locked'   => 'text-bg-dark',    // black
    ];
    $cls = $map[$s] ?? 'text-bg-secondary';
    return '<span class="badge ' . $cls . '">' . h(strtoupper($s ?: 'unknown')) . '</span>';
}

// -------------------- Handle Approve/Lock/Unlock/Bulk/Delete --------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrf)) {
        flash_set('danger', 'Invalid session (CSRF). Refresh and try again.');
        header("Location: {$base}/admin/banking.php");
        exit;
    }

    $admin_id = (int)($_SESSION['user_id'] ?? 0);

    // -------------------- BULK ACTIONS --------------------
    if (!empty($_POST['bulk']) && $_POST['bulk'] === '1') {
        $bulk_action = $_POST['bulk_action'] ?? '';
        $ids = $_POST['ids'] ?? [];

        if (!is_array($ids) || empty($ids)) {
            flash_set('warning', 'Select at least one declaration.');
            header("Location: {$base}/admin/banking.php");
            exit;
        }

        $allowed_bulk = ['approve', 'reject', 'lock', 'unlock', 'delete'];
        if (!in_array($bulk_action, $allowed_bulk, true)) {
            flash_set('danger', 'Invalid bulk action.');
            header("Location: {$base}/admin/banking.php");
            exit;
        }

        // sanitize ids
        $ids = array_values(array_filter(array_map('intval', $ids), fn($v) => $v > 0));
        if (!$ids) {
            flash_set('danger', 'Invalid selection.');
            header("Location: {$base}/admin/banking.php");
            exit;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $types_ids = str_repeat('i', count($ids));

        // helper for dynamic bind_param
        $bindParams = function(mysqli_stmt $stmt, string $types, array $values) {
            $refs = [];
            $refs[] = $types;
            foreach ($values as $k => $v) $refs[] = &$values[$k];
            $stmt->bind_param(...$refs);
        };

        $affected = 0;

        if ($bulk_action === 'approve') {
            // BULK APPROVE (only Pending -> Approved)
$sql = "
  UPDATE banking_declarations
  SET status='Approved', approved_by=?
  WHERE status='Pending' OR status='Rejected' AND id IN ($placeholders)
";
$stmt = $mysqli->prepare($sql);
$values = array_merge([$admin_id], $ids);
$bindParams($stmt, 'i' . $types_ids, $values);
$stmt->execute();
$affected = $stmt->affected_rows;
$stmt->close();

flash_set(
  $affected > 0 ? 'success' : 'warning',
  $affected > 0 ? "Approved {$affected} declaration(s)." : "No Pending declarations were approved (selected may not be Pending)."
);

        } elseif ($bulk_action === 'reject') {
            $sql = "
                UPDATE banking_declarations
                SET status='rejected', approved_by=COALESCE(approved_by, ?)
                WHERE LOWER(status)='pending' AND id IN ($placeholders)
            ";
            $stmt = $mysqli->prepare($sql);
            $values = array_merge([$admin_id], $ids);
            $bindParams($stmt, 'i' . $types_ids, $values);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();

            flash_set($affected > 0 ? 'success' : 'warning', $affected > 0 ? "Rejected {$affected} declaration(s)." : "No pending declarations were rejected.");

        } elseif ($bulk_action === 'lock') {
            $sql = "
                UPDATE banking_declarations
                SET status='locked', approved_by=COALESCE(approved_by, ?)
                WHERE LOWER(status)='approved' AND id IN ($placeholders)
            ";
            $stmt = $mysqli->prepare($sql);
            $values = array_merge([$admin_id], $ids);
            $bindParams($stmt, 'i' . $types_ids, $values);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();

            flash_set($affected > 0 ? 'success' : 'warning', $affected > 0 ? "Locked {$affected} declaration(s)." : "No approved declarations were locked.");

        } elseif ($bulk_action === 'unlock') {
            $sql = "
                UPDATE banking_declarations
                SET status='approved', approved_by=COALESCE(approved_by, ?)
                WHERE LOWER(status)='locked' AND id IN ($placeholders)
            ";
            $stmt = $mysqli->prepare($sql);
            $values = array_merge([$admin_id], $ids);
            $bindParams($stmt, 'i' . $types_ids, $values);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();

            flash_set($affected > 0 ? 'success' : 'warning', $affected > 0 ? "Unlocked {$affected} declaration(s)." : "No locked declarations were unlocked.");

        } elseif ($bulk_action === 'delete') {
            // Optional safety: only allow deleting pending/rejected (change if you want)
            $sql = "
                DELETE FROM banking_declarations
                WHERE LOWER(status) IN ('pending','rejected') AND id IN ($placeholders)
            ";
            $stmt = $mysqli->prepare($sql);
            $values = $ids;
            $bindParams($stmt, $types_ids, $values);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();

            flash_set($affected > 0 ? 'success' : 'warning', $affected > 0 ? "Deleted {$affected} declaration(s)." : "No deletable declarations were removed (only PENDING/REJECTED are deletable).");
        }

        header("Location: {$base}/admin/banking.php");
        exit;
    }

    // -------------------- SINGLE ROW ACTIONS --------------------
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    if ($id <= 0 || !in_array($action, ['approve', 'lock', 'unlock'], true)) {
        flash_set('danger', 'Invalid request.');
        header("Location: {$base}/admin/banking.php");
        exit;
    }

    // get current declaration info (for messages)
    $stG = $mysqli->prepare("SELECT declaration_no, status FROM banking_declarations WHERE id=? LIMIT 1");
    $stG->bind_param("i", $id);
    $stG->execute();
    $cur = $stG->get_result()->fetch_assoc();
    $stG->close();
    if (!$cur) {
        flash_set('danger', 'Declaration not found.');
        header("Location: {$base}/admin/banking.php");
        exit;
    }
    $curStatus = norm_status((string)$cur['status']);
    $declNo = (string)$cur['declaration_no'];

    // Always store LOWERCASE statuses in DB
    if ($action === 'approve') {
        // approve only if pending or rejected
       $stmt = $mysqli->prepare("
  UPDATE banking_declarations
  SET status='Approved', approved_by=?
  WHERE id=? AND status='Pending' OR status='Rejected'
");
$stmt->bind_param('ii', $admin_id, $id);
$stmt->execute();
$affected = $stmt->affected_rows;
$stmt->close();


        if ($affected > 0) {
            flash_set('success', 'Declaration approved.');
            if (function_exists('notify_role')) {
                notify_role($mysqli, 'receptionist', 'Declaration approved', "Declaration {$declNo} was approved.", "{$base}/reception/banking_view.php?id={$id}");
            }
        } else {
            flash_set('warning', "Nothing changed (current status: {$curStatus}).");
        }
    }

    if ($action === 'lock') {
        // lock only if approved
        $stmt = $mysqli->prepare("
            UPDATE banking_declarations
            SET status='locked', approved_by=COALESCE(approved_by, ?)
            WHERE id=? AND LOWER(status)='approved'
        ");
        $stmt->bind_param('ii', $admin_id, $id);
        $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();

        if ($affected > 0) {
            flash_set('success', 'Declaration locked.');
            if (function_exists('notify_role')) {
                notify_role($mysqli, 'receptionist', 'Declaration locked', "Declaration {$declNo} was locked (no edits allowed).", "{$base}/reception/banking_view.php?id={$id}");
            }
        } else {
            flash_set('warning', "Nothing changed (must be APPROVED first, current: {$curStatus}).");
        }
    }

    if ($action === 'unlock') {
        // unlock only if locked (back to approved)
        $stmt = $mysqli->prepare("
            UPDATE banking_declarations
            SET status='approved', approved_by=COALESCE(approved_by, ?)
            WHERE id=? AND LOWER(status)='locked'
        ");
        $stmt->bind_param('ii', $admin_id, $id);
        $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();

        if ($affected > 0) {
            flash_set('success', 'Declaration unlocked (back to APPROVED).');
            if (function_exists('notify_role')) {
                notify_role($mysqli, 'receptionist', 'Declaration unlocked', "Declaration {$declNo} was unlocked (editable via edit requests).", "{$base}/reception/banking_view.php?id={$id}");
            }
        } else {
            flash_set('warning', "Nothing changed (current status: {$curStatus}).");
        }
    }

    header("Location: {$base}/admin/banking.php");
    exit;
}

// -------------------- Filters --------------------
$status = norm_status($_GET['status'] ?? 'all');
$from   = $_GET['from'] ?? date('Y-m-01');
$to     = $_GET['to'] ?? date('Y-m-d');

$allowed_status = ['all', 'pending', 'approved', 'rejected', 'locked'];
if (!in_array($status, $allowed_status, true)) $status = 'all';

$where = "WHERE declaration_date BETWEEN ? AND ?";
$params = [$from, $to];
$types  = "ss";

if ($status !== 'all') {
    $where .= " AND LOWER(status) = ?";
    $params[] = $status;
    $types .= "s";
}

// Fetch declarations
$sql = "
SELECT d.*,
       u1.full_name AS declared_name,
       u2.full_name AS approved_name
FROM banking_declarations d
LEFT JOIN users u1 ON u1.id = d.declared_by
LEFT JOIN users u2 ON u2.id = d.approved_by
{$where}
ORDER BY d.declaration_date DESC, d.id DESC
";
$stmt = $mysqli->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$res = $stmt->get_result();
$rows = [];
if ($res) while ($r = $res->fetch_assoc()) $rows[] = $r;
$stmt->close();

// Totals in current filter
$tot_stmt = $mysqli->prepare("
    SELECT
      COALESCE(SUM(amount_banked),0) AS banked_total,
      COALESCE(SUM(cash_at_hand_after),0) AS cash_after_total,
      COALESCE(SUM(variance),0) AS variance_total
    FROM banking_declarations
    {$where}
");
$tot_stmt->bind_param($types, ...$params);
$tot_stmt->execute();
$tot_res = $tot_stmt->get_result();
$tot = $tot_res ? $tot_res->fetch_assoc() : ['banked_total'=>0,'cash_after_total'=>0,'variance_total'=>0];
$tot_stmt->close();

// Page
$page_title = "Banking Declarations";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_admin.php';
$flash = flash_get();
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
  <div>
    <h4 class="mb-0">Banking Declarations</h4>
    <small class="text-muted">Track banked cash + cash after (transparent finance).</small>
  </div>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo h($flash['type']); ?>">
    <?php echo h($flash['msg']); ?>
  </div>
<?php endif; ?>

<div class="card shadow-sm mb-3">
  <div class="card-body">
    <form class="row g-2 align-items-end" method="get" action="">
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
          <?php foreach ($allowed_status as $st): ?>
            <option value="<?php echo h($st); ?>" <?php echo $status === $st ? 'selected' : ''; ?>>
              <?php echo h(ucfirst($st)); ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-12 col-md-3 d-grid">
        <button class="btn btn-primary">Filter</button>
      </div>
    </form>

    <hr>

    <div class="row g-2">
      <div class="col-12 col-md-4">
        <div class="border rounded p-2">
          <div class="text-muted small">Total Banked (filtered)</div>
          <div class="fw-bold"><?php echo nf($tot['banked_total']); ?> <?php echo h($currency); ?></div>
        </div>
      </div>
      <div class="col-12 col-md-4">
        <div class="border rounded p-2">
          <div class="text-muted small">Sum Cash After (filtered)</div>
          <div class="fw-bold"><?php echo nf($tot['cash_after_total']); ?> <?php echo h($currency); ?></div>
        </div>
      </div>
      <div class="col-12 col-md-4">
        <div class="border rounded p-2">
          <div class="text-muted small">Sum Variance (filtered)</div>
          <div class="fw-bold"><?php echo nf($tot['variance_total']); ?> <?php echo h($currency); ?></div>
        </div>
      </div>
    </div>
  </div>
</div>

<div class="card shadow-sm">
  <!-- ✅ UPDATED HEADER (your block) -->
  <div class="card-header d-flex flex-wrap gap-2 align-items-center justify-content-between">
    <span class="fw-semibold">Declarations</span>

    <div class="d-flex gap-2 align-items-center">
      <!-- Bulk actions -->
      <form method="post" class="d-flex gap-2 align-items-center" id="bulkForm">
        <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
        <input type="hidden" name="bulk" value="1">

        <select name="bulk_action" class="form-select form-select-sm" style="min-width: 180px;" required>
          <option value="" selected>Actions</option>
          <optgroup label="Approve / Reject">
            <option value="approve">Approve</option>
            <option value="reject">Reject</option>
          </optgroup>
          <optgroup label="Lock / Unlock">
            <option value="lock">Lock</option>
            <option value="unlock">Unlock</option>
          </optgroup>
          <optgroup label="Danger">
            <option value="delete">Delete</option>
          </optgroup>
        </select>

        <button class="btn btn-sm btn-primary" onclick="return confirmBulk();">Apply</button>
      </form>

      <!-- Edit button (works when exactly 1 checkbox selected) -->
      <button type="button" class="btn btn-sm btn-outline-secondary" id="btnEditSelected">
        Edit ✎
      </button>
    </div>
  </div>

  <div class="table-responsive">
    <table class="table table-sm mb-0 align-middle">
      <thead class="table-light">
        <tr>
          <th style="width:40px;" class="text-center">
            <input type="checkbox" id="checkAll">
          </th>
          <th>Date</th>
          <th>Decl #</th>
          <th>Status</th>
          <th class="text-end">Expected</th>
          <th class="text-end">Declared</th>
          <th class="text-end">Banked</th>
          <th class="text-end">Cash After</th>
          <th class="text-end">Variance</th>
          <th>Declared By</th>
          <th>Approved By</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>

      <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="12" class="text-muted p-3">No declarations found for the selected filter.</td></tr>
        <?php else: foreach ($rows as $d): ?>
          <?php $st = norm_status((string)$d['status']); ?>
          <tr>
            <td class="text-center">
              <input type="checkbox" class="rowCheck" value="<?php echo (int)$d['id']; ?>">
            </td>

            <td><?php echo h((string)$d['declaration_date']); ?></td>
            <td class="fw-semibold"><?php echo h((string)$d['declaration_no']); ?></td>
            <td><?php echo status_badge($st); ?></td>

            <td class="text-end"><?php echo nf($d['expected_cash']); ?></td>
            <td class="text-end"><?php echo nf($d['declared_cash']); ?></td>
            <td class="text-end"><?php echo nf($d['amount_banked']); ?></td>
            <td class="text-end"><?php echo nf($d['cash_at_hand_after']); ?></td>
            <td class="text-end"><?php echo nf($d['variance']); ?></td>

            <td><?php echo h($d['declared_name'] ?? '-'); ?></td>
            <td><?php echo h($d['approved_name'] ?? '-'); ?></td>

            <td class="text-end">
              <a class="btn btn-sm btn-outline-secondary"
                 href="<?php echo $base; ?>/reception/banking_view.php?id=<?php echo (int)$d['id']; ?>">
                 View
              </a>

              <?php if ($st === 'pending'): ?>
                <form method="post" class="d-inline">
                  <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                  <input type="hidden" name="id" value="<?php echo (int)$d['id']; ?>">
                  <input type="hidden" name="action" value="approve">
                  <button class="btn btn-sm btn-success" onclick="return confirm('Approve this declaration?')">Approve</button>
                </form>
              <?php endif; ?>

              <?php if ($st === 'approved'): ?>
                <form method="post" class="d-inline">
                  <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                  <input type="hidden" name="id" value="<?php echo (int)$d['id']; ?>">
                  <input type="hidden" name="action" value="lock">
                  <button class="btn btn-sm btn-dark" onclick="return confirm('Lock this declaration (no edits)?')">Lock</button>
                </form>
              <?php endif; ?>

              <?php if ($st === 'locked'): ?>
                <form method="post" class="d-inline">
                  <input type="hidden" name="csrf_token" value="<?php echo h($_SESSION['csrf_token']); ?>">
                  <input type="hidden" name="id" value="<?php echo (int)$d['id']; ?>">
                  <input type="hidden" name="action" value="unlock">
                  <button class="btn btn-sm btn-outline-dark" onclick="return confirm('Unlock this declaration?')">Unlock</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
(function () {
  const bulkForm = document.getElementById('bulkForm');
  const checkAll = document.getElementById('checkAll');
  const rowChecks = () => Array.from(document.querySelectorAll('.rowCheck'));

  // Select All
  if (checkAll) {
    checkAll.addEventListener('change', () => {
      rowChecks().forEach(cb => cb.checked = checkAll.checked);
    });
  }

  // Keep "checkAll" in sync
  document.addEventListener('change', (e) => {
    if (!e.target.classList.contains('rowCheck')) return;
    const all = rowChecks();
    const checked = all.filter(x => x.checked).length;
    checkAll.checked = (checked === all.length);
    checkAll.indeterminate = (checked > 0 && checked < all.length);
  });

  // Append selected IDs as hidden inputs into bulk form before submit
  window.confirmBulk = function () {
    const selected = rowChecks().filter(cb => cb.checked).map(cb => cb.value);
    if (selected.length === 0) {
      alert('Select at least one declaration.');
      return false;
    }

    // if deleting, confirm strongly
    const action = bulkForm.querySelector('[name="bulk_action"]').value;
    if (!action) {
      alert('Choose an action.');
      return false;
    }

    if (action === 'delete') {
      if (!confirm('Delete selected declarations? (Only PENDING/REJECTED will be deleted)')) return false;
    } else {
      if (!confirm(`Apply "${action}" to ${selected.length} declaration(s)?`)) return false;
    }

    // Remove old hidden inputs
    bulkForm.querySelectorAll('input[name="ids[]"]').forEach(x => x.remove());

    // Add new
    selected.forEach(id => {
      const inp = document.createElement('input');
      inp.type = 'hidden';
      inp.name = 'ids[]';
      inp.value = id;
      bulkForm.appendChild(inp);
    });

    return true;
  };

  // Edit Selected -> must be exactly 1
  const btnEdit = document.getElementById('btnEditSelected');
  if (btnEdit) {
    btnEdit.addEventListener('click', () => {
      const selected = rowChecks().filter(cb => cb.checked).map(cb => cb.value);
      if (selected.length !== 1) {
        alert('Select exactly 1 declaration to edit.');
        return;
      }
      // 🔁 CHANGE THIS URL if your edit page is different
      window.location.href = "<?php echo $base; ?>/reception/banking_edit.php?id=" + encodeURIComponent(selected[0]);
    });
  }
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
