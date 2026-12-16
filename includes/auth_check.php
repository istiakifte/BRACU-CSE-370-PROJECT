<?php
declare(strict_types=1);

if (!function_exists('init_session')) {
    /**
     * Start the PHP session with HttpOnly and SameSite=Lax cookie settings.
     */
    function init_session(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.cookie_httponly', '1');

        $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
    }
}

if (!function_exists('is_logged_in')) {
    /**
     * Check whether the current visitor has an authenticated session.
     */
    function is_logged_in(): bool
    {
        return isset($_SESSION['user_id'], $_SESSION['role'])
            && in_array($_SESSION['role'], ['STUDENT', 'SIC_STAFF'], true);
    }
}

if (!function_exists('portal_url')) {
    /**
     * Build an application-relative URL for root portal pages such as login.php or index.php.
     */
    function portal_url(string $path): string
    {
        $cleanPath = ltrim($path, '/');
        $appRoot = str_replace('\\', '/', dirname(__DIR__));
        $docRoot = isset($_SERVER['DOCUMENT_ROOT'])
            ? str_replace('\\', '/', rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/\\'))
            : '';

        if ($docRoot !== '' && strpos($appRoot, $docRoot) === 0) {
            $baseUrl = substr($appRoot, strlen($docRoot));
            $baseUrl = '/' . trim($baseUrl, '/');
            if ($baseUrl === '/') {
                return '/' . $cleanPath;
            }
            return $baseUrl . '/' . $cleanPath;
        }

        return $cleanPath;
    }
}

if (!function_exists('require_login')) {
    /**
     * Require an authenticated user, optionally restricted to specific roles.
     *
     * @param string[] $roles Allowed roles (e.g. ['STUDENT', 'SIC_STAFF', 'ADMIN']). Empty allows any logged-in role.
     * @return array<string, mixed> The authenticated session fields.
     */
    function require_login(array $roles = []): array
    {
        init_session();

        if (!is_logged_in()) {
            header('Location: ' . portal_url('login.php'));
            exit;
        }

        $role = (string) $_SESSION['role'];
        $isAdmin = !empty($_SESSION['is_admin']);

        if ($roles !== []) {
            $normalizedAllowed = array_map('strtoupper', $roles);
            $allowed = in_array($role, $normalizedAllowed, true)
                || ($isAdmin && in_array('ADMIN', $normalizedAllowed, true));

            if (!$allowed) {
                http_response_code(403);
                header('Content-Type: text/html; charset=UTF-8');
                $safeRole = htmlspecialchars($role, ENT_QUOTES, 'UTF-8');
                echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>403 Forbidden</title></head>';
                echo '<body><h1>403 Forbidden</h1><p>Your role (' . $safeRole . ') is not permitted to access this page.</p></body></html>';
                exit;
            }
        }

        return [
            'user_id' => $_SESSION['user_id'],
            'bracu_id' => $_SESSION['bracu_id'] ?? null,
            'name' => $_SESSION['name'] ?? '',
            'role' => $role,
            'is_admin' => $isAdmin,
            'admin_id' => $_SESSION['admin_id'] ?? null,
        ];
    }
}
