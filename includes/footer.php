<?php
// includes/footer.php
?>
  </section>
</div>

<div class="dev-footnote text-center small text-muted py-2">
  Developed by: <a href="https://www.almatechconsults.com/" target="_blank" rel="noopener noreferrer">Alma Tech Labs Inc.</a>
</div>

<script src="../assets/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
  var key = 'sauna_sidebar_collapsed';
  try {
    if (localStorage.getItem(key) === '1') {
      document.body.classList.add('sidebar-collapsed');
    }
  } catch (e) {}

  var toggles = document.querySelectorAll('[data-sidebar-toggle]');
  if (!toggles.length) return;

  toggles.forEach(function (btn) {
    btn.addEventListener('click', function () {
      document.body.classList.toggle('sidebar-collapsed');
      try {
        localStorage.setItem(key, document.body.classList.contains('sidebar-collapsed') ? '1' : '0');
      } catch (e) {}
    });
  });
})();
</script>
</body>
</html>
