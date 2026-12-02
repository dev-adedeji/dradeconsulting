<?php
/**
 * Drade Consulting - CSRF protection.
 *
 * Per-session synchroniser token. The token is generated once per session and
 * compared with hash_equals() on every state-changing request (form body or
 * X-CSRF-Token header).
 */

declare(strict_types=1);

/**
 * Return the current session's CSRF token, generating it on first use.
 */
function drade_csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        drade_secure_session_start();
    }

    if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf'];
}

/**
 * Render a hidden CSRF input field for embedding in a form.
 */
function drade_csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . drade_h(drade_csrf_token()) . '">';
}

/**
 * Validate a submitted CSRF token against the session token.
 *
 * Accepts an explicit argument, then $_POST['csrf'], then the X-CSRF-Token
 * request header. Fails closed when no session token exists.
 *
 * @param string|null $token Token from the caller, if already extracted.
 */
function drade_csrf_check(?string $token = null): bool
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        drade_secure_session_start();
    }

    $expected = $_SESSION['csrf'] ?? '';
    if (!is_string($expected) || $expected === '') {
        return false;
    }

    $provided = $token;
    if ($provided === null && isset($_POST['csrf']) && is_string($_POST['csrf'])) {
        $provided = $_POST['csrf'];
    }
    if ($provided === null && isset($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $provided = $_SERVER['HTTP_X_CSRF_TOKEN'];
    }

    if (!is_string($provided) || $provided === '') {
        return false;
    }

    return hash_equals($expected, $provided);
}
