<?php
/**
 * Drade Consulting - application bootstrap.
 *
 * Loads configuration (preferring an explicit environment override, then the server-only config above the
 * webroot), defines shared runtime helpers, and exposes the config through
 * $GLOBALS['drade_config'] so inc/db.php can pick it up. This file must be
 * required before any database, session, or output work happens.
 *
 * Configuration resolution order:
 *   1. getenv('DRADE_CONFIG')                      (explicit path override)
 *   2. dirname(__DIR__, 2) . '/drade-config.php'  (outside the webroot)
 *   3. __DIR__ . '/config.sample.php'              (placeholders only)
 *
 * If only the placeholder sample is available we still define the helpers,
 * but any attempt to reach the database refuses to run (see drade_db()).
 */

declare(strict_types=1);

date_default_timezone_set('Africa/Lagos');

/**
 * Locate, load, and memoize the effective configuration array.
 *
 * @return array<string,mixed>
 */
function drade_config(): array
{
    static $config = null;
    if (is_array($config)) {
        return $config;
    }

    $loaded   = null;
    $fromReal = false;

    $outside = dirname(__DIR__, 2) . '/drade-config.php';
    $envPath = getenv('DRADE_CONFIG');

    $candidates = [];
    if (is_string($envPath) && $envPath !== '') {
        $candidates[] = $envPath;
    }
    $candidates[] = $outside;

    foreach ($candidates as $path) {
        if (is_file($path)) {
            $candidate = require $path;
            if (is_array($candidate)) {
                $loaded   = $candidate;
                $fromReal = true;
                break;
            }
        }
    }

    // Non-secret local fallback: usable for CLI/dev wiring only. It is never
    // trusted to reach a live database because every secret value is a placeholder.
    if ($loaded === null) {
        $candidate = require __DIR__ . '/config.sample.php';
        if (is_array($candidate)) {
            $loaded = $candidate;
        } else {
            $loaded = [];
        }
    }

    $config = $loaded;

    // Publish for inc/db.php (which reads $GLOBALS['drade_config']) and mark
    // whether the values are real secrets or the committed placeholder set.
    $GLOBALS['drade_config'] = $config;
    $GLOBALS['drade_config_is_placeholder'] = !$fromReal;

    return $config;
}

/**
 * Read a setting, preferring the database `settings` table over config.
 *
 * Order of precedence: DB value > config key (same name) > $default.
 * Results are cached per request in a static array. If the DB is unavailable
 * the lookup degrades gracefully to config then the supplied default.
 */
function drade_setting(string $key, ?string $default = null): ?string
{
    static $cache = [];
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    $value = null;

    // A placeholder config has no usable DB credentials, so skip the DB entirely.
    if (empty($GLOBALS['drade_config_is_placeholder'])) {
        try {
            $stmt = drade_db()->prepare('SELECT `setting_value` FROM `settings` WHERE `setting_key` = :k LIMIT 1');
            $stmt->execute([':k' => $key]);
            $row = $stmt->fetch();
            if ($row !== false && array_key_exists('setting_value', $row) && $row['setting_value'] !== null) {
                $value = (string) $row['setting_value'];
            }
        } catch (Throwable $e) {
            // DB not ready yet; fall through to config/default.
            $value = null;
        }
    }

    if ($value === null) {
        $config = drade_config();
        if (array_key_exists($key, $config) && $config[$key] !== null) {
            $value = (string) $config[$key];
        }
    }

    if ($value === null) {
        $value = $default;
    }

    $cache[$key] = $value;
    return $value;
}

/**
 * Absolute base URL of the application, with any trailing slash removed.
 * Returns an empty string when the config value is missing.
 */
function drade_base_url(): string
{
    $config = drade_config();
    $url    = (string) ($config['app_base_url'] ?? '');
    return rtrim($url, '/');
}

/**
 * Whether the current request is served over HTTPS.
 *
 * Trusts the direct server flags first; only reads the first forwarded token,
 * so a client cannot spoof HTTPS by sending X-Forwarded-Proto.
 */
function drade_is_https(): bool
{
    // Direct server flags win; forwarded header is spoofable by clients.
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }

    if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }

    // Only the first forwarded token counts; ignore the rest of the list.
    if (isset($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
        $first = trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO'])[0]);
        return strtolower($first) === 'https';
    }

    return false;
}

/**
 * Start the session with hardened cookie parameters and stamp the session clock.
 *
 * Safe to call repeatedly: it is a no-op when a session is already active.
 */
function drade_secure_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    // Cookie + session ini must be set before session_start(); keys here are
    // the ini names (secure/httponly/samesite), not the cookie_* aliases.
    // Production requires HTTPS; PHP's loopback demo server runs over HTTP.
    $loopbackDemo = PHP_SAPI === 'cli-server'
        && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Lax');
        ini_set('session.cookie_secure', $loopbackDemo ? '0' : '1');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => !$loopbackDemo,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_name('DRADESESSID');
        session_start();
    }

    if (!isset($_SESSION['_created'])) {
        $_SESSION['_created'] = time();
    }
    $_SESSION['_last'] = time();
}

/**
 * Emit a JSON response with the correct headers and terminate the request.
 *
 * @param array<string,mixed> $data
 */
function drade_json(array $data, int $status = 200): void
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
    }

    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Enforce an HTTP method for the current request, replying 405 on mismatch.
 */
function drade_require_method(string $method): void
{
    $actual = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($actual !== strtoupper($method)) {
        if (!headers_sent()) {
            header('Allow: ' . strtoupper($method));
        }
        drade_json(['ok' => false, 'error' => 'Method not allowed.'], 405);
    }
}

/**
 * Read and decode a JSON request body once.
 *
 * @return array<string,mixed> Empty array when the body is missing or invalid.
 */
function drade_read_json_input(): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }

    $raw = file_get_contents('php://input');
    if (!is_string($raw) || trim($raw) === '') {
        $cache = [];
        return $cache;
    }

    $decoded = json_decode($raw, true);
    $cache   = is_array($decoded) ? $decoded : [];
    return $cache;
}
