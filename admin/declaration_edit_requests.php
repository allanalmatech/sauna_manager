<?php
// admin/declaration_edit_requests.php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notifications.php';

require_login();
require_role('admin');

if (session_status() === PHP_SESSION_NONE) session_start();

$base = rtrim($APP['base_url'] ?? '', '/');
function h($s): string { return htmlspecialchars((string)$s); }

function flash_set(string $type, string $msg): void {
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}
function flash_get(): ?array {
    if (empty($_SESSION['flash'])) return null;
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

$flash = flash_get();

// Approve/Reject actions
$action = $_POST['action'] ?? '';
$rid = (int)($_POST['rid'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $rid > 0 && in_array($action, ['approve','reject'], true)) {

    // Load request
    $st = $mysqli->prepare("
      SELECT r.*, b.declaration_no
      FROM declaration_edit_requests r
      JOIN banking_declarations b ON b.id=r.declaration_id
      WHERE r.id=? LIMIT 1
    ");
    $st->bind_param("i", $rid);
    $st->execute();
    $req = $st->get_result()->fetch_assoc();
    $st->close();

    if ($req && strtolower($req['status']) === 'pending') {

        $admin_id = (int)($_SESSION['user_id'] ?? 0);
        $decl_id = (int)$req['declaration_id'];
        $requested_by = (int)$req['requested_by'];

        if ($action === 'approve') {
            $payload = json_decode((string)$req['payload_json'], true) ?: [];

            // Apply to declaration
            $up = $mysqli->prepare("
              UPDATE banking_declarations
              SET opening_float=?, expected_cash=?, declared_cash=?,
                  amount_banked=?, cash_at_hand_after=?, variance=?,
                  bank_name=?, bank_account=?, deposit_reference=?, notes=?,
                  approved_by=?
              WHERE id=?
            ");
            $up->bind_param(
                "ddddddssssii",
                (float)($payload['opening_float'] ?? 0),
                (float)($payload['expected_cash'] ?? 0),
                (float)($payload['declared_cash'] ?? 0),
                (float)($payload['amount_banked'] ?? 0),
                (float)($payload['cash_at_hand_after'] ?? 0),
                (float)($payload['variance'] ?? 0),
                (string)($payload['bank_name'] ?? ''),
                (string)($payload['bank_account'] ?? ''),
                (string)($payload['deposit_reference'] ?? ''),
                (string)($payload['notes'] ?? ''),
                $admin_id,
                $decl_id
            );
            $up->execute();
            $up->close();

            // Mark request approved
            $upR = $mysqli->prepare("
              UPDATE declaration_edit_requests
              SET status='approved', reviewed_by=?, reviewed_at=NOW()
              WHERE id=?
            ");
            $upR->bind_param("ii", $admin_id, $rid);
            $upR->execute();
            $upR->close();

            notify_user($mysqli, $requested_by, 'Edit approved', "Your edit for {$req['declaration_no']} was approved.", "{$base}/reception/banking_view.php?id={$decl_id}");
            flash_set('success', 'Edit request approved and applied.');

        } else {
            // Reject
            $upR = $mysqli->prepare("
              UPDATE declaration_edit_requests
              SET status='rejected', reviewed_by=?, reviewed_at=NOW()
              WHERE id=?
            ");
            $upR->bind_param("ii", $admin_id, $rid);
            $upR->execute();
            $upR->close();

            notify_user($mysqli, $requested_by, 'Edit rejected', "Your edit for {$req['declaration_no']} was rejected.", "{$base}/reception/banking_view.php?id={$decl_id}");
            flash_set('warning', 'Edit request rejected.');
        }
    }

    header("Location: {$base}/admin/declaration_edit_requests.php");
    exit;
}

// List pending requests
$rs = $mysqli->query("
  SELECT r.id, r.declaration_id, r.requested_by, r.status, r.created_at,
         b.declaration_no, b.status AS decl_status,
         u.full_name AS requested_by_name
  FROM declaration_edit_requests r
  JOIN banking_declarations b ON b.id=r.declaration_id
  LEFT JOIN users u ON u.id=r.requested_by
  WHERE r.status='pending'
  ORDER BY r.created_at DESC
");

$rows = [];
if ($rs) while ($r = $rs->fetch_assoc()) $rows[] = $r;

$page_title = "Declaration Edit Requests";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar_admin.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
  <div>
    <h4 class="mb-0">Declaration Edit Requests</h4>
    <small class="text-muted">Approved declarations edited by receptionist require admin approval.</small>
  </div>
</div>

<?php if ($flash): ?>
  <div class="alert alert-<?php echo h($flash['type']); ?>"><?php echo h($flash['msg']); ?></div>
<?php endif; ?>

<div class="card shadow-sm">
  <div class="table-responsive">
    <table class="table table-sm mb-0 align-middle">
      <thead class="table-light">
        <tr>
          <th>Requested At</th>
          <th>Declaration</th>
          <th>Requested By</th>
          <th>Declaration Status</th>
          <th class="text-end">Action</th>
        </tr>
      </thead>
      <tbody>
      <?php if (!$rows): ?>
        <tr><td colspan="5" class="text-muted p-3">No pending edit requests.</td></tr>
      <?php else: foreach ($rows as $r): ?>
        <tr>
          <td><?php echo h($r['created_at']); ?></td>
          <td class="fw-semibold">
            <a href="<?php echo $base; ?>/reception/banking_view.php?id=<?php echo (int)$r['declaration_id']; ?>">
              <?php echo h($r['declaration_no']); ?>
            </a>
          </td>
          <td><?php echo h($r['requested_by_name'] ?? '—'); ?></td>
          <td><?php echo h(strtoupper((string)$r['decl_status'])); ?></td>
          <td class="text-end">
            <form method="post" class="d-inline">
              <input type="hidden" name="rid" value="<?php echo (int)$r['id']; ?>">
              <input type="hidden" name="action" value="approve">
              <button class="btn btn-sm btn-success" onclick="return confirm('Approve and apply changes?')">Approve</button>
            </form>
            <form method="post" class="d-inline">
              <input type="hidden" name="rid" value="<?php echo (int)$r['id']; ?>">
              <input type="hidden" name="action" value="reject">
              <button class="btn btn-sm btn-danger" onclick="return confirm('Reject this request?')">Reject</button>
            </form>
          </td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

</main></div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
