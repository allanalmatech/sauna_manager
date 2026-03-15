<?php
declare(strict_types=1);

if (!function_exists('audit_log')) {
    function audit_log(mysqli $db, int $userId, string $action, array $details = []): void
    {
        $json = json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $json = '{}';
        }

        $st = $db->prepare("INSERT INTO audit_logs (user_id, action, details, created_at) VALUES (?, ?, ?, NOW())");
        if (!$st) return;
        $st->bind_param('iss', $userId, $action, $json);
        $st->execute();
        $st->close();
    }
}

if (!function_exists('audit_capture_request')) {
    function audit_capture_request(mysqli $db): void
    {
        static $captured = false;
        if ($captured) return;
        $captured = true;

        if (session_status() !== PHP_SESSION_ACTIVE) return;
        $uid = (int)($_SESSION['user_id'] ?? 0);
        if ($uid <= 0) return;

        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) return;

        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $route = parse_url($uri, PHP_URL_PATH) ?: $uri;

        $post = $_POST;
        $masked = ['password', 'password_hash', 'csrf_token', 'approval_pin', 'admin_password', 'pin'];
        foreach ($masked as $k) {
            if (array_key_exists($k, $post)) {
                $post[$k] = '[masked]';
            }
        }

        $details = [
            'method' => $method,
            'route' => $route,
            'query' => $_GET ?? [],
            'post' => $post,
            'ip' => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            'ua' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        ];

        audit_log($db, $uid, 'request:' . $method, $details);
    }
}
