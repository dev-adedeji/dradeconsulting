<?php
/**
 * Drade Consulting - admin authentication.
 *
 * Single-admin bootstrap today (admin_users holds one row). Includes per-IP
 * login rate limiting, idle/absolute session timeouts, and a one-time setup
 * route guarded by a config token that self-disables once an admin exists.
 */

declare(strict_types=1);

/**
 * Resolve the private directory used for rate-limit counters, or null.
 */
function drade_private_dir(): ?string
{
    $config = drade_config();
    $dir    = (string) ($config['private_dir'] ?? '');
    if ($dir === '' || strpos($dir, 'CHANGE_ME') !== false) {
        return null;
    }

    $dir = rtrim($dir, '/\\');
    if (!is_dir($dir) || !is_writable($dir)) {
        return null;
    }

    return $dir;
}

/**
 * Best-effort client IP address for rate-limiting (never trusted for security
 * beyond throttling).
 */
function drade_client_ip(): string
{
    $candidates = [
        $_SERVER['HTTP_CF_CONNECTING_IP'] ?? null,
        $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null,
        $_SERVER['REMOTE_ADDR'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        if (!is_string($candidate) || $candidate === '') {
            continue;
        }
        $first = trim(explode(',', $candidate)[0]);
        if ($first !== '') {
            return $first;
        }
    }

    return 'unknown';
}

/**
 * Count recent failures for an IP and, if the window is exceeded, refuse.
 *
 * Returns true when the request is within the allowed budget (and records the
 * attempt), false when it must be rejected.
 */
function drade_login_rate_limit_ok(int $max = 5, int $windowSeconds = 900): bool
{
    $dir = drade_private_dir();
    if ($dir === null) {
        // Without a writable private dir we cannot throttle; fail open for
        // availability but keep other protections (generic errors) intact.
        return true;
    }

    $ip   = preg_replace('/[^0-9A-Za-z_.:-]/', '_', drade_client_ip()) ?? 'unknown';
    $file = $dir . '/admin-login-' . $ip . '.txt';
    $now  = time();

    $fh = @fopen($file, 'c+b');
    if ($fh === false) {
        return true;
    }

    $allowed = true;
    if (flock($fh, LOCK_EX)) {
        $raw      = stream_get_contents($fh);
        $entries  = is_string($raw) && $raw !== '' ? preg_split('/\s+/', trim($raw)) : [];
        $recent   = [];
        foreach ($entries as $ts) {
            if ($ts !== '' && ctype_digit($ts) && ($now - (int) $ts) < $windowSeconds) {
                $recent[] = (int) $ts;
            }
        }

        if (count($recent) >= $max) {
            $allowed = false;
        } else {
            $recent[] = $now;
        }

        if ($allowed) {
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, implode("\n", array_map('strval', $recent)) . "\n");
            fflush($fh);
        }

        flock($fh, LOCK_UN);
    }

    fclose($fh);
    return $allowed;
}

/**
 * Drop the per-IP failure counter file (called after a successful login).
 */
function drade_login_rate_limit_clear(): void
{
    $dir = drade_private_dir();
    if ($dir === null) {
        return;
    }

    $ip   = preg_replace('/[^0-9A-Za-z_.:-]/', '_', drade_client_ip()) ?? 'unknown';
    $file = $dir . '/admin-login-' . $ip . '.txt';
    if (is_file($file)) {
        @unlink($file);
    }
}

/**
 * Attempt an admin login. Returns true on success.
 *
 * Rate limiting is checked BEFORE the credential lookup. All failures return
 * false with no detail, so callers cannot distinguish bad credentials from
 * throttling, unknown email, or disabled accounts.
 */
function drade_admin_login(string $email, string $password): bool
{
    if (!drade_login_rate_limit_ok()) {
        return false;
    }

    $email = strtolower(trim($email));
    if ($email === '' || $password === '') {
        return false;
    }

    try {
        $stmt = drade_db()->prepare(
            'SELECT `id`, `email`, `password_hash` FROM `admin_users` WHERE `email` = :e LIMIT 1'
        );
        $stmt->execute([':e' => $email]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        return false;
    }

    if ($row === false || empty($row['password_hash']) || !is_string($row['password_hash'])) {
        return false;
    }

    if (!password_verify($password, $row['password_hash'])) {
        return false;
    }

    // Rehash transparently if the work factor/algo changed.
    if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
        try {
            $newHash = password_hash($password, PASSWORD_DEFAULT);
            $upd = drade_db()->prepare('UPDATE `admin_users` SET `password_hash` = :h WHERE `id` = :id');
            $upd->execute([':h' => $newHash, ':id' => (int) $row['id']]);
        } catch (Throwable $e) {
            // Non-fatal: the old hash still verifies.
        }
    }

    drade_secure_session_start();
    session_regenerate_id(true);

    $_SESSION['admin_id']    = (int) $row['id'];
    $_SESSION['admin_email'] = (string) $row['email'];
    $_SESSION['_last']       = time();

    try {
        $stmt = drade_db()->prepare('UPDATE `admin_users` SET `last_login_at` = NOW() WHERE `id` = :id');
        $stmt->execute([':id' => (int) $row['id']]);
    } catch (Throwable $e) {
        // Non-fatal: login already succeeded.
    }

    drade_login_rate_limit_clear();
    return true;
}

/**
 * Return the logged-in admin's identity, or null.
 *
 * @return array{id:int,email:string}|null
 */
function drade_admin_user(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return null;
    }

    if (empty($_SESSION['admin_id'])) {
        return null;
    }

    return [
        'id'    => (int) $_SESSION['admin_id'],
        'email' => (string) ($_SESSION['admin_email'] ?? ''),
    ];
}

/**
 * Require an authenticated admin, enforcing idle and absolute session limits.
 *
 * On failure the visitor is redirected to the admin login page and the script
 * terminates. The idle clock ($_SESSION['_last']) is refreshed each request.
 *
 * @return array{id:int,email:string}
 */
function drade_require_admin(): array
{
    drade_secure_session_start();

    $idleLimit     = 1800;    // 30 minutes
    $absoluteLimit = 28800;   // 8 hours

    $now     = time();
    $created = (int) ($_SESSION['_created'] ?? 0);
    $last    = (int) ($_SESSION['_last'] ?? 0);

    $expired = false;
    if ($created === 0 || ($now - $created) > $absoluteLimit) {
        $expired = true;
    }
    if ($last === 0 || ($now - $last) > $idleLimit) {
        $expired = true;
    }

    if ($expired) {
        drade_admin_logout();
        drade_admin_redirect();
    }

    if (empty($_SESSION['admin_id'])) {
        drade_admin_redirect();
    }

    $_SESSION['_last'] = $now;

    return [
        'id'    => (int) $_SESSION['admin_id'],
        'email' => (string) ($_SESSION['admin_email'] ?? ''),
    ];
}

/**
 * Redirect to the admin login page and terminate. Centralised so admin paths
 * stay in one place.
 */
function drade_admin_redirect(): void
{
    // Absolute path so it resolves from any admin subpage.
    $target = rtrim(drade_base_url(), '/') . '/admin/index.php';
    if (!headers_sent()) {
        header('Location: ' . $target);
    }
    exit;
}

/**
 * Destroy the admin session completely.
 */
function drade_admin_logout(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    $_SESSION = [];

    if (ini_get('session.use_cookies') && !headers_sent()) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            [
                'expires'  => time() - 42000,
                'path'     => $params['path'] ?? '/',
                'domain'   => $params['domain'] ?? '',
                'secure'   => (bool) ($params['secure'] ?? false),
                'httponly' => (bool) ($params['httponly'] ?? true),
                'samesite' => $params['samesite'] ?? 'Lax',
            ]
        );
    }

    session_destroy();
}

/**
 * Whether at least one admin account exists.
 */
function drade_admin_exists(): bool
{
    try {
        $count = (int) drade_db()->query('SELECT COUNT(*) FROM `admin_users`')->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }

    return $count > 0;
}

/**
 * One-time admin bootstrap.
 *
 * Only succeeds when no admin exists AND the supplied token matches the
 * configured admin_setup_token. Inserts a bcrypt hash. Self-disabling: once an
 * admin exists it always returns false.
 */
function drade_admin_setup(string $email, string $password, string $token): bool
{
    if (drade_admin_exists()) {
        return false;
    }

    $config    = drade_config();
    $expected  = (string) ($config['admin_setup_token'] ?? '');
    if ($expected === '' || strpos($expected, 'CHANGE_ME') !== false) {
        return false;
    }

    if (!hash_equals($expected, $token)) {
        return false;
    }

    $email    = strtolower(trim($email));
    $password = (string) $password;

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
        return false;
    }

    try {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = drade_db()->prepare(
            'INSERT INTO `admin_users` (`email`, `password_hash`) VALUES (:e, :h)'
        );
        $stmt->execute([':e' => $email, ':h' => $hash]);
    } catch (Throwable $e) {
        return false;
    }

    return true;
}
