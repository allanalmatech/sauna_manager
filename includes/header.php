<?php
// includes/header.php
declare(strict_types=1);

$APP = $APP ?? [];
$sauna_name = $APP['sauna_name'] ?? 'Sauna System';
$page_title = $page_title ?? 'Dashboard';

if (session_status() === PHP_SESSION_NONE) {
  session_start();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$role = $_SESSION['role'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title><?php echo htmlspecialchars($page_title . ' — ' . $sauna_name, ENT_QUOTES, 'UTF-8'); ?></title>
  <meta name="viewport" content="width=device-width, initial-scale=1">

  <!-- Bootstrap -->
  <link rel="stylesheet" href="../assets/css/bootstrap.min.css">

  <!-- App CSS -->
  <link rel="stylesheet" href="../assets/css/main.css">

  <style>
    /* Mobile topbar */
    .mobile-topbar{
      position: sticky;
      top: 0;
      z-index: 1030;
      background: #fff;
      border-bottom: 1px solid rgba(0,0,0,.08);
    }

    /* Hide desktop sidebars on mobile */
    @media (max-width: 767.98px) {
      .sidebar,
      .reception-sidebar{
        display: none !important;
      }

      /* Ensure content uses full width on mobile */
      .content,
      .app-content{
        width: 100% !important;
      }
    }
    /* Compact mobile menu (doesn't cover full screen) */
.mobile-mini-menu{
  width: auto !important;              /* shrink to content */
  max-width: 85vw !important;          /* limit on small screens */
  height: auto !important;             /* shrink to items */
  max-height: 75vh !important;         /* prevent too tall */
  top: 52px !important;                /* below the mobile topbar */
  bottom: auto !important;
  border-radius: 12px !important;
  margin-left: 10px !important;
  box-shadow: 0 10px 30px rgba(0,0,0,.18) !important;
}

.mobile-mini-menu .offcanvas-body{
  overflow: auto !important;           /* scroll if many items */
  max-height: calc(75vh - 44px) !important;
}

/* Optional: make backdrop transparent-ish or remove it */
.offcanvas-backdrop.show{
  opacity: .15 !important;
}

  </style>
</head>
<body>

<!-- Mobile topbar (shows only on small screens) -->
<div class="mobile-topbar d-md-none">
  <div class="container-fluid py-2 d-flex align-items-center justify-content-between">
    <div class="d-flex align-items-center gap-2">
      <button class="btn btn-outline-secondary btn-sm"
              type="button"
              data-bs-toggle="offcanvas"
              data-bs-target="#mobileSidebar"
              aria-controls="mobileSidebar">
        ☰
      </button>
      <div class="fw-semibold"><?php echo htmlspecialchars($sauna_name, ENT_QUOTES, 'UTF-8'); ?></div>
    </div>
    <div class="text-muted small">
      <?php echo htmlspecialchars($page_title, ENT_QUOTES, 'UTF-8'); ?>
    </div>
  </div>
</div>

<!-- Mobile sidebar offcanvas (compact) -->
<div class="offcanvas offcanvas-start d-md-none mobile-mini-menu"
     tabindex="-1"
     id="mobileSidebar"
     aria-labelledby="mobileSidebarLabel">
  <div class="offcanvas-header py-2">
    <h6 class="offcanvas-title mb-0" id="mobileSidebarLabel">Menu</h6>
    <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
  </div>

  <div class="offcanvas-body p-0">
    <?php
      if ($role === 'admin') {
        require __DIR__ . '/sidebar_admin_mobile.php';
      } else {
        require __DIR__ . '/sidebar_reception_mobile.php';
      }
    ?>
  </div>
</div>

