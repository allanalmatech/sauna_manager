<?php
// login.php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';     // expects $mysqli (mysqli)
require_once __DIR__ . '/config/app.php';    // optional $APP
require_once __DIR__ . '/includes/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// If already logged in, redirect by role
if (!empty($_SESSION['user_id'])) {
    $role = $_SESSION['role'] ?? '';
    if ($role === 'admin') {
        header('Location: admin/dashboard.php');
        exit;
    }
    if ($role === 'receptionist') {
        header('Location: reception/dashboard.php');
        exit;
    }
}

// CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF check
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        $error = 'Invalid session. Please refresh and try again.';
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($username === '' || $password === '') {
            $error = 'Username and password are required.';
        } else {
            $stmt = $mysqli->prepare(
                "SELECT id, full_name, username, password_hash, role, status
                 FROM users
                 WHERE username = ?
                 LIMIT 1"
            );
            if ($stmt) {
                $stmt->bind_param('s', $username);
                $stmt->execute();
                $res = $stmt->get_result();
                $user = $res ? $res->fetch_assoc() : null;
                $stmt->close();

                if ($user && $user['status'] === 'active' && password_verify($password, $user['password_hash'])) {
                    // Login success
                    session_regenerate_id(true);

                    $_SESSION['user_id']   = (int)$user['id'];
                    $_SESSION['full_name'] = $user['full_name'];
                    $_SESSION['username']  = $user['username'];
                    $_SESSION['role']      = $user['role'];
                    $_SESSION['logged_in'] = true;
                    $_SESSION['login_at']  = time();

                    // Redirect by role
                    if ($user['role'] === 'admin') {
                        header('Location: admin/dashboard.php');
                        exit;
                    }
                    if ($user['role'] === 'receptionist') {
                        header('Location: reception/dashboard.php');
                        exit;
                    }

                    // Unknown role
                    session_destroy();
                    $error = 'Account role not permitted.';
                } else {
                    $error = 'Invalid credentials or account disabled.';
                }
            } else {
                $error = 'System error. Please try again.';
            }
        }
    }
}

$sauna_name = $APP['sauna_name'] ?? 'Sauna System';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Login — <?php echo htmlspecialchars($sauna_name); ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/css/main.css" rel="stylesheet">
</head>
<body class="bg-light">

<div class="container">
    <div class="row justify-content-center align-items-center min-vh-100">
        <div class="col-12 col-sm-10 col-md-6 col-lg-4">
            <div class="card shadow-sm">
                <div class="card-body p-4">
                    <h4 class="text-center mb-1"><?php echo htmlspecialchars($sauna_name); ?></h4>
                    <p class="text-center text-muted mb-4">Sign in to continue</p>

                    <?php if ($error): ?>
                        <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
                    <?php endif; ?>

                    <?php if (isset($_GET['err']) && $_GET['err'] === 'role'): ?>
                        <div class="alert alert-warning">Your account role is not authorized.</div>
                    <?php endif; ?>

                    <form method="post" autocomplete="off" novalidate>
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">

                        <div class="mb-3">
                            <label class="form-label">Username</label>
                            <input
                                type="text"
                                name="username"
                                class="form-control"
                                value="<?php echo htmlspecialchars($username); ?>"
                                required
                                autofocus
                            >
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Password</label>
                            <input
                                type="password"
                                name="password"
                                class="form-control"
                                required
                            >
                        </div>

                        <div class="d-grid">
                            <button type="submit" class="btn btn-primary">
                                Login
                            </button>
                        </div>
                    </form>

                    <div class="text-center text-muted mt-3 small">
                        © <?php echo date('Y'); ?> <?php echo htmlspecialchars($sauna_name); ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="assets/js/bootstrap.bundle.min.js"></script>
</body>
</html>
