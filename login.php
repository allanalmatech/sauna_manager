<?php
// login.php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';     // expects $mysqli (mysqli)
require_once __DIR__ . '/config/app.php';    // optional $APP
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/audit.php';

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

                    audit_log(
                        $mysqli,
                        (int)$user['id'],
                        'auth:login',
                        ['username' => (string)$user['username'], 'role' => (string)$user['role']]
                    );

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

    <style>
        :root {
            --login-ink: #12263a;
            --login-muted: #5f7388;
            --login-accent: #1565c0;
            --login-accent-2: #2e7d32;
            --login-surface: rgba(255,255,255,.9);
            --login-border: rgba(16, 45, 78, .14);
        }

        body.login-page {
            min-height: 100vh;
            margin: 0;
            font-family: "Trebuchet MS", "Gill Sans", "Segoe UI", sans-serif;
            color: var(--login-ink);
            background:
                radial-gradient(900px 460px at 10% 8%, rgba(21, 101, 192, .2), transparent 60%),
                radial-gradient(760px 420px at 90% 88%, rgba(46, 125, 50, .18), transparent 60%),
                linear-gradient(140deg, #f6fbff 0%, #edf6ff 45%, #f7fff8 100%);
        }

        .login-shell {
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 22px;
        }

        .login-panel {
            width: min(980px, 100%);
            border-radius: 22px;
            overflow: hidden;
            box-shadow: 0 26px 50px rgba(16, 36, 64, .17);
            border: 1px solid var(--login-border);
            background: var(--login-surface);
            backdrop-filter: blur(8px);
        }

        .login-brand {
            background: linear-gradient(155deg, #0d47a1 0%, #1565c0 55%, #2e7d32 100%);
            color: #fff;
            padding: 32px 28px;
            min-height: 100%;
        }

        .login-brand h2 {
            margin: 0;
            font-size: 1.8rem;
            letter-spacing: .02em;
            font-family: "Palatino Linotype", "Book Antiqua", serif;
        }

        .login-brand p {
            margin: 10px 0 0;
            opacity: .92;
            line-height: 1.45;
        }

        .login-chip {
            display: inline-block;
            margin-top: 18px;
            font-size: .78rem;
            letter-spacing: .08em;
            text-transform: uppercase;
            padding: 7px 10px;
            border-radius: 999px;
            background: rgba(255,255,255,.17);
            border: 1px solid rgba(255,255,255,.22);
        }

        .login-form-wrap {
            padding: 30px 28px;
            background: rgba(255,255,255,.78);
        }

        .login-form-wrap h4 {
            margin-bottom: 4px;
            font-family: "Palatino Linotype", "Book Antiqua", serif;
        }

        .login-form-wrap .text-muted {
            color: var(--login-muted) !important;
        }

        .login-form-wrap .form-control {
            border-radius: 12px;
            padding: .65rem .78rem;
            border-color: #c7d6e5;
        }

        .login-form-wrap .form-control:focus {
            border-color: #6ea4da;
            box-shadow: 0 0 0 .2rem rgba(21, 101, 192, .14);
        }

        .btn-login {
            border: none;
            border-radius: 12px;
            padding: .7rem .8rem;
            font-weight: 700;
            letter-spacing: .02em;
            background: linear-gradient(120deg, var(--login-accent) 0%, #1e88e5 55%, var(--login-accent-2) 100%);
            color: #fff;
        }

        .btn-login:hover {
            filter: brightness(1.04);
        }

        @media (max-width: 767.98px) {
            .login-brand {
                padding: 24px 20px;
            }
            .login-form-wrap {
                padding: 22px 20px;
            }
        }
    </style>
</head>
<body class="login-page">

<div class="login-shell">
    <div class="login-panel">
        <div class="row g-0">
            <div class="col-12 col-md-5">
                <div class="login-brand h-100 d-flex flex-column justify-content-between">
                    <div>
                        <h2><?php echo htmlspecialchars($sauna_name); ?></h2>
                        <p>Manage sauna operations, product flows, and daily financial checks from one place.</p>
                    </div>
                    <div class="login-chip">Secure Staff Access</div>
                </div>
            </div>

            <div class="col-12 col-md-7">
                <div class="login-form-wrap">
                    <h4 class="mb-1">Welcome Back</h4>
                    <p class="text-muted mb-4">Sign in to continue</p>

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
                            <button type="submit" class="btn btn-login">Login</button>
                        </div>
                    </form>

                    <div class="text-muted mt-3 small">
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
