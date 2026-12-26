<?php
/**
 * Drade Consulting - PDO database layer.
 *
 * Exposes a single cached PDO connection (drade_db()) built from config that
 * lives OUTSIDE the webroot. Never echo or log connection details to the user.
 */

declare(strict_types=1);

/**
 * Load the application config array.
 *
 * Order:
 *   1. If inc/bootstrap.php exists it is expected to define/require the config
 *      and expose it via the global $drade_config.
 *   2. Else use DRADE_CONFIG when explicitly configured.
 *      (db.php is at public_html/inc/db.php, so this resolves to /home/<user>/).
 *   3. Else look one level above the webroot: dirname(__DIR__, 2)/drade-config.php
 *
 * @return array<string,mixed>
 */
function drade_load_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $bootstrap = __DIR__ . '/bootstrap.php';
    if (is_file($bootstrap)) {
        require_once $bootstrap;
        if (!empty($GLOBALS['drade_config']) && is_array($GLOBALS['drade_config'])) {
            $config = $GLOBALS['drade_config'];
            return $config;
        }
    }

    // One level above the webroot (e.g. /home/vcrjuuhd/drade-config.php).
    $candidatePaths = [];

    $envPath = getenv('DRADE_CONFIG');
    if (is_string($envPath) && $envPath !== '') {
        $candidatePaths[] = $envPath;
    }
    $candidatePaths[] = dirname(__DIR__, 2) . '/drade-config.php';

    foreach ($candidatePaths as $path) {
        if (is_file($path)) {
            $loaded = require $path;
            if (is_array($loaded)) {
                $config = $loaded;
                return $config;
            }
        }
    }

    // Generic failure: never reveal paths or environment details to the visitor.
    error_log('[drade] Database configuration not found.');
    http_response_code(500);
    echo 'Service temporarily unavailable.';
    exit;
}

/**
 * Return a cached PDO connection to the booking database.
 */
function drade_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = drade_load_config();

    $host    = (string) ($config['db_host'] ?? '');
    $name    = (string) ($config['db_name'] ?? '');
    $user    = (string) ($config['db_user'] ?? '');
    $pass    = (string) ($config['db_pass'] ?? '');
    $charset = (string) ($config['db_charset'] ?? 'utf8mb4');
    if ($charset === '') {
        $charset = 'utf8mb4';
    }

    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', $host, $name, $charset);

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_STRINGIFY_FETCHES  => false,
    ];

    try {
        $pdo = new PDO($dsn, $user, $pass, $options);
        // Keep PHP and MySQL agreed on the application time zone.
        $pdo->exec("SET time_zone = '+01:00'");
    } catch (PDOException $e) {
        drade_log_error('Database connection failed: ' . $e->getMessage(), $config);
        http_response_code(500);
        echo 'Service temporarily unavailable.';
        exit;
    }

    return $pdo;
}

/**
 * Append a line to the private error log (outside the webroot) when configured.
 * Falls back to the PHP error log if no private directory is available.
 *
 * @param array<string,mixed> $config
 */
function drade_log_error(string $message, array $config = []): void
{
    $line = '[' . date('c') . '] ' . $message . PHP_EOL;

    $dir = (string) ($config['private_dir'] ?? '');
    if ($dir !== '' && is_dir($dir) && is_writable($dir)) {
        @file_put_contents(rtrim($dir, '/\\') . '/drade-error.log', $line, FILE_APPEND | LOCK_EX);
        return;
    }

    error_log('[drade] ' . $message);
}
