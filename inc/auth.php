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
    // Trust REMOTE_ADDR first: forwarded headers are client-spoofable and would
    // let an attacker bypass per-IP throttling/lockout. Only fall back when absent.
    $remote = $_SERVER['REMOTE_ADDR'] ?? null;
    if (is_string($remote) && trim($remote) !== '') {
        return trim($remote);
    }

    // No REMOTE_ADDR (e.g. some CLI/cron contexts): best-effort forwarded value.
    $candidates = [
        $_SERVER['HTTP_CF_CONNECTING_IP'] ?? null,
        $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null,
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
 * Count recent failed attempts in admin_login_attempts for a value, or -1 when
 * the table is unavailable (so callers know to fall back to the file counter).
 */
function drade_login_attempt_count(string $value, int $windowSeconds = 900): int
{
    try {
        // Compute the cutoff in PHP so we never bind inside an INTERVAL.
        $cutoff = date('Y-m-d H:i:s', time() - $windowSeconds);
        $stmt = drade_db()->prepare(
            'SELECT COUNT(*) FROM `admin_login_attempts`'
            . ' WHERE `email` = :v AND `attempted_at` > :cutoff'
        );
        $stmt->execute([':v' => $value, ':cutoff' => $cutoff]);
        return (int) $stmt->fetchColumn();
    } catch (Throwable $e) {
        // Table may not exist yet; signal caller to use the file counter.
        return -1;
    }
}

/**
 * Count recent failed attempts in admin_login_attempts for an IP, or -1 when
 * the table is unavailable (so callers know to fall back to the file counter).
 */
function drade_login_attempt_count_ip(string $ip, int $windowSeconds = 900): int
{
    try {
        // Compute the cutoff in PHP so we never bind inside an INTERVAL.
        $cutoff = date('Y-m-d H:i:s', time() - $windowSeconds);
        $stmt = drade_db()->prepare(
            'SELECT COUNT(*) FROM `admin_login_attempts`'
            . ' WHERE `ip` = :v AND `attempted_at` > :cutoff'
        );
        $stmt->execute([':v' => $ip, ':cutoff' => $cutoff]);
        return (int) $stmt->fetchColumn();
    } catch (Throwable $e) {
        // Table may not exist yet; signal caller to use the file counter.
        return -1;
    }
}

/**
 * Insert one failed-attempt row (email + IP + now) into admin_login_attempts.
 * Returns false when the table is missing so callers can fall back.
 */
function drade_login_attempt_record(string $email, string $ip): bool
{
    try {
        $stmt = drade_db()->prepare(
            'INSERT INTO `admin_login_attempts` (`email`, `ip`, `attempted_at`)'
            . ' VALUES (:e, :i, NOW())'
        );
        $stmt->execute([':e' => $email, ':i' => $ip]);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Delete stored attempt rows for an email and an IP (called after success).
 */
function drade_login_attempt_clear(string $email, string $ip): void
{
    try {
        $stmt = drade_db()->prepare(
            'DELETE FROM `admin_login_attempts` WHERE `email` = :e OR `ip` = :i'
        );
        $stmt->execute([':e' => $email, ':i' => $ip]);
    } catch (Throwable $e) {
        // Non-fatal: stale rows simply age out of the 15-minute window.
    }
}

/**
 * Count recent failures for an IP and, if the window is exceeded, refuse.
 *
 * Returns true when the request is within the allowed budget (and records the
 * attempt), false when it must be rejected.
 */
function drade_login_rate_limit_ok(int $max = 5, int $windowSeconds = 900): bool
{
    $ip = drade_client_ip();

    // DB is authoritative when present; consult it before the file counter.
    $dbCount = drade_login_attempt_count_ip($ip, $windowSeconds);
    if ($dbCount >= $max) {
        drade_login_attempt_record('__rate__', $ip);
        return false;
    }

    $dir = drade_private_dir();
    if ($dir === null) {
        // No DB and no writable dir: never fail fully open, just slow down.
        if ($dbCount < 0) {
            usleep(300000);
            return false;
        }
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
 * Also clears DB attempt rows for that IP.
 */
function drade_login_rate_limit_clear(): void
{
    drade_login_attempt_clear('__rate__', drade_client_ip());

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

    $ip = drade_client_ip();

    // Block before checking the password when this email or IP is over budget.
    $emailFails = drade_login_attempt_count($email);
    $ipFails    = drade_login_attempt_count_ip($ip);
    if ($emailFails >= 5 || $ipFails >= 5) {
        usleep(300000);
        drade_login_attempt_record($email, $ip);
        return false;
    }

    try {
        // Staff accounts live in staff_users; fall back to admin_users during rollout.
        $stmt = drade_db()->prepare(
            'SELECT `id`, `email`, `password_hash`, `name`, `role`, `active` '
            . 'FROM `staff_users` WHERE `email` = :e LIMIT 1'
        );
        $stmt->execute([':e' => $email]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        drade_log_error('staff_users unreadable, falling back to admin_users: ' . $e->getMessage());
        try {
            $stmt = drade_db()->prepare(
                'SELECT `id`, `email`, `password_hash` FROM `admin_users` WHERE `email` = :e LIMIT 1'
            );
            $stmt->execute([':e' => $email]);
            $row = $stmt->fetch();
            if ($row !== false) {
                $row['name']   = '';
                $row['role']   = 'admin';
                $row['active'] = 1;
            }
        } catch (Throwable $e2) {
            return false;
        }
    }

    if ($row === false || empty($row['password_hash']) || !is_string($row['password_hash'])) {
        // Unknown email is a failed attempt too; record it.
        usleep(300000);
        drade_login_attempt_record($email, $ip);
        return false;
    }

    // Deactivated staff are refused exactly like a bad credential.
    if (isset($row['active']) && (int) $row['active'] !== 1) {
        usleep(300000);
        drade_login_attempt_record($email, $ip);
        return false;
    }

    if (!password_verify($password, $row['password_hash'])) {
        // Wrong password: record the attempt before returning generically.
        usleep(300000);
        drade_login_attempt_record($email, $ip);
        return false;
    }

    // Rehash transparently if the work factor/algo changed.
    if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
        try {
            $newHash = password_hash($password, PASSWORD_DEFAULT);
            $upd = drade_db()->prepare('UPDATE `staff_users` SET `password_hash` = :h WHERE `id` = :id');
            $upd->execute([':h' => $newHash, ':id' => (int) $row['id']]);
        } catch (Throwable $e) {
            // Non-fatal: the old hash still verifies.
        }
    }

    drade_secure_session_start();
    session_regenerate_id(true);

    $_SESSION['admin_id']    = (int) $row['id'];
    $_SESSION['admin_email'] = (string) $row['email'];
    $_SESSION['admin_name']  = (string) ($row['name'] ?? '');
    $_SESSION['admin_role']  = (string) ($row['role'] ?? 'admin');
    $_SESSION['_last']       = time();
    $_SESSION['_created']    = $_SESSION['_created'] ?? time();

    try {
        $stmt = drade_db()->prepare('UPDATE `staff_users` SET `last_login_at` = NOW() WHERE `id` = :id');
        $stmt->execute([':id' => (int) $row['id']]);
    } catch (Throwable $e) {
        // Non-fatal: login already succeeded.
    }

    drade_login_attempt_clear($email, $ip);
    drade_login_rate_limit_clear();
    return true;
}

/**
 * Return the logged-in admin's identity, or null.
 *
 * @return array{id:int,email:string,name:string,role:string}|null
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
        'name'  => (string) ($_SESSION['admin_name'] ?? ''),
        // Fail closed: unset role defaults to least privilege, not admin.
        'role'  => (string) ($_SESSION['admin_role'] ?? 'staff'),
    ];
}

/**
 * Require an authenticated admin, enforcing idle and absolute session limits.
 *
 * On failure the visitor is redirected to the admin login page and the script
 * terminates. The idle clock ($_SESSION['_last']) is refreshed each request.
 *
 * @return array{id:int,email:string,name:string,role:string}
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
        'name'  => (string) ($_SESSION['admin_name'] ?? ''),
        // Fail closed: unset role defaults to least privilege, not admin.
        'role'  => (string) ($_SESSION['admin_role'] ?? 'staff'),
    ];
}

/**
 * Require an authenticated admin holding one of the given roles.
 *
 * Calls drade_require_admin() first (any authenticated staff), then enforces
 * the role. On mismatch it emits a standalone 403 page and exits. Returns the
 * admin identity array on success.
 *
 * @return array{id:int,email:string,name:string,role:string}
 */
function drade_require_admin_role(string ...$roles): array
{
    $admin = drade_require_admin();
    // Fail closed: an unset session role must never be treated as admin.
    $role  = (string) ($_SESSION['admin_role'] ?? 'staff');

    if ($roles !== [] && !in_array($role, $roles, true)) {
        drade_admin_forbidden();
    }

    return $admin;
}

/**
 * Emit a minimal branded 403 page and terminate. No admin partials required so
 * it is safe to call from any context.
 */
function drade_admin_forbidden(): void
{
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex">'
        . '<title>Not permitted</title>'
        . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
        . 'font-family:system-ui,-apple-system,Segoe UI,sans-serif;background:#0f1115;color:#e8eaed}'
        . '.box{max-width:420px;padding:2.5rem;text-align:center}'
        . 'h1{font-size:1.4rem;margin:0 0 .5rem}p{margin:0;color:#9aa0a6;line-height:1.5}</style>'
        . '</head><body><div class="box"><h1>Not permitted</h1>'
        . '<p>Your account does not have access to this action.</p></div></body></html>';
    exit;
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
        // Prefer staff_users; count admin_users only if the new table is absent.
        $count = (int) drade_db()->query('SELECT COUNT(*) FROM `staff_users`')->fetchColumn();
        return $count > 0;
    } catch (Throwable $e) {
        try {
            $count = (int) drade_db()->query('SELECT COUNT(*) FROM `admin_users`')->fetchColumn();
        } catch (Throwable $e2) {
            return false;
        }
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
    $ip = drade_client_ip();

    // Throttle setup: DB counter plus the shared file counter fallback.
    if (drade_login_attempt_count('__setup__') >= 5
        || drade_login_attempt_count_ip($ip) >= 5
        || !drade_login_rate_limit_ok()) {
        usleep(300000);
        return false;
    }

    if (drade_admin_exists()) {
        return false;
    }

    $config    = drade_config();
    $expected  = (string) ($config['admin_setup_token'] ?? '');
    // Reject placeholder or trivially short tokens outright.
    if ($expected === '' || strpos($expected, 'CHANGE_ME') !== false || strlen($expected) < 24) {
        return false;
    }

    if (!hash_equals($expected, $token)) {
        // Wrong token counts as a setup attempt against this IP.
        usleep(300000);
        drade_login_attempt_record('__setup__', $ip);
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
            "INSERT INTO `staff_users` (`email`, `password_hash`, `name`, `role`, `active`) "
            . "VALUES (:e, :h, '', 'admin', 1)"
        );
        $stmt->execute([':e' => $email, ':h' => $hash]);
    } catch (Throwable $e) {
        // staff_users may not exist yet; fall back to the legacy admin_users.
        drade_log_error('admin_setup: staff_users insert failed, trying admin_users: ' . $e->getMessage());
        try {
            $stmt = drade_db()->prepare(
                'INSERT INTO `admin_users` (`email`, `password_hash`) VALUES (:e, :h)'
            );
            $stmt->execute([':e' => $email, ':h' => $hash]);
        } catch (Throwable $e2) {
            return false;
        }
    }

    // Success: drop this IP's setup/login attempts.
    drade_login_attempt_clear('__setup__', $ip);
    drade_login_rate_limit_clear();
    return true;
}
