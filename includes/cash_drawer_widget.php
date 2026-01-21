<?php
// includes/cash_drawer_widget.php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$base = rtrim($APP['base_url'] ?? '', '/');

// Optional: customize label/style per page
$drawer_btn_text  = $drawer_btn_text  ?? '💵 Open Cash Drawer';
$drawer_btn_class = $drawer_btn_class ?? 'btn btn-warning';

// Always build absolute URL from base_url (works everywhere)
$drawer_api_url   = $drawer_api_url   ?? ($base . '/pos/open_drawer_secure.php');

// Unique IDs so you can include it multiple times safely
$drawer_uid = 'drawer_' . bin2hex(random_bytes(4));
?>

<button type="button"
        class="<?php echo htmlspecialchars($drawer_btn_class, ENT_QUOTES, 'UTF-8'); ?>"
        data-bs-toggle="modal"
        data-bs-target="#<?php echo $drawer_uid; ?>_modal">
  <?php echo htmlspecialchars($drawer_btn_text, ENT_QUOTES, 'UTF-8'); ?>
</button>

<div class="modal fade" id="<?php echo $drawer_uid; ?>_modal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" style="max-width:420px;">
    <div class="modal-content" style="border-radius:14px;">
      <div class="modal-header">
        <h5 class="modal-title">Confirm to Open Cash Drawer</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body">
        <div class="alert alert-warning mb-3">
          For security, enter your password to open the cash drawer.
        </div>

        <label class="form-label">Password</label>
        <form autocomplete="off">
       <input
  type="password"
  id="<?php echo $drawer_uid; ?>_pass"
  class="form-control"
  placeholder="Enter password"
  autocomplete="new-password"
  autocapitalize="off"
  spellcheck="false"
  inputmode="text"
/>
</form>
<!-- hidden decoy fields to confuse autofill -->
<input type="text" name="username" autocomplete="username" style="position:absolute; left:-9999px; width:1px; height:1px; opacity:0;">
<input type="password" name="password" autocomplete="current-password" style="position:absolute; left:-9999px; width:1px; height:1px; opacity:0;">

        <div id="<?php echo $drawer_uid; ?>_msg" class="small mt-2"></div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" id="<?php echo $drawer_uid; ?>_btn" class="btn btn-warning">
          Open Drawer
        </button>
      </div>
    </div>
  </div>
</div>

<script>
(function(){
  const modalEl = document.getElementById('<?php echo $drawer_uid; ?>_modal');
  const pwdEl   = document.getElementById('<?php echo $drawer_uid; ?>_pass');
  const msgEl   = document.getElementById('<?php echo $drawer_uid; ?>_msg');
  const btnEl   = document.getElementById('<?php echo $drawer_uid; ?>_btn');

  function setMsg(text, ok=false){
    if (!msgEl) return;
    msgEl.textContent = text || '';
    msgEl.className = ok ? 'small mt-2 text-success' : 'small mt-2 text-danger';
  }

  modalEl?.addEventListener('shown.bs.modal', () => {
    if (pwdEl) {
      pwdEl.value = '';
      setMsg('');
      pwdEl.focus();
    }
  });

  async function openDrawer(){
    const pass = (pwdEl?.value || '').trim();
    if (!pass){
      setMsg('Password is required.');
      return;
    }

    btnEl.disabled = true;
    const oldTxt = btnEl.textContent;
    btnEl.textContent = 'Opening...';
    setMsg('');

    try{
      // ✅ Send as normal POST (FormData) so PHP reads $_POST['password']
      const fd = new FormData();
      fd.append('password', pass);

      const res = await fetch('<?php echo htmlspecialchars($drawer_api_url, ENT_QUOTES, "UTF-8"); ?>', {
        method: 'POST',
        body: fd,
        credentials: 'same-origin'
      });

      const data = await res.json();

      if (data.success){
        setMsg('Drawer opened.', true);
        setTimeout(() => {
          const modal = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);
          modal.hide();
        }, 500);
      } else {
        setMsg(data.message || 'Failed.');
      }
    } catch(e){
      setMsg('Network error.');
    } finally {
      btnEl.disabled = false;
      btnEl.textContent = oldTxt;
    }
  }

  btnEl?.addEventListener('click', openDrawer);
  pwdEl?.addEventListener('keydown', (e) => { if (e.key === 'Enter') openDrawer(); });
})();
</script>
