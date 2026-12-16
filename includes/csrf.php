<?php
declare(strict_types=1);

require_once __DIR__ . '/auth_check.php';

if (!function_exists('csrf_token')) {
    /**
     * Return the current session's CSRF token, generating one if needed.
     */
    function csrf_token(): string
    {
        init_session();

        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['csrf_token'];
    }
}

if (!function_exists('csrf_field')) {
    /**
     * Render a hidden HTML input containing the CSRF token.
     */
    function csrf_field(): string
    {
        $escaped = htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8');
        return '<input type="hidden" name="csrf_token" value="' . $escaped . '">';
    }
}

if (!function_exists('verify_csrf_token')) {
    /**
     * Validate a submitted CSRF token against the token stored in the session.
     */
    function verify_csrf_token(?string $token): bool
    {
        init_session();

        if (!is_string($token) || $token === '') {
            return false;
        }

        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            return false;
        }

        return hash_equals($_SESSION['csrf_token'], $token);
    }
}

if (!function_exists('rotate_csrf_token')) {
    /**
     * Replace the session CSRF token with a newly generated value.
     */
    function rotate_csrf_token(): string
    {
        init_session();
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        return $_SESSION['csrf_token'];
    }
}
