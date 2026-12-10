<?php
declare(strict_types=1);

/**
 * Returns null when the counter store cannot be used, false for a full bucket.
 * The caller must reject both outcomes, with distinct HTTP statuses.
 */
function drade_rate_limit(string $bucket, int $max, int $windowSeconds): ?bool
{
    $config = drade_config();
    $dir = (string) ($config['private_dir'] ?? '');
    if ($dir === '' || strpos($dir, 'CHANGE_ME') !== false || !is_dir($dir) || !is_writable($dir)) {
        return null;
    }
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $key = preg_replace('/[^A-Za-z0-9._-]/', '_', $bucket . '-' . $ip);
    $file = rtrim($dir, '/\\') . '/' . $key . '.txt';
    $handle = @fopen($file, 'c+b');
    if ($handle === false) {
        return null;
    }
    try {
        if (!flock($handle, LOCK_EX)) {
            return null;
        }
        $raw = stream_get_contents($handle);
        if ($raw === false) {
            return null;
        }
        $now = time();
        $hits = [];
        foreach (preg_split('/\s+/', trim($raw)) ?: [] as $timestamp) {
            if (ctype_digit($timestamp) && (int) $timestamp > $now - $windowSeconds) {
                $hits[] = (int) $timestamp;
            }
        }
        $allowed = count($hits) < $max;
        if ($allowed) {
            $hits[] = $now;
        }
        $data = implode("\n", $hits) . "\n";
        if (!ftruncate($handle, 0) || !rewind($handle)
            || fwrite($handle, $data) !== strlen($data) || !fflush($handle)) {
            return null;
        }
        return $allowed;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function drade_require_rate_limit(string $bucket, int $max, int $windowSeconds): void
{
    $allowed = drade_rate_limit($bucket, $max, $windowSeconds);
    if ($allowed === null) {
        drade_log_error('Rate-limit storage unavailable for ' . $bucket);
        drade_json(['ok' => false, 'error' => 'This service is temporarily unavailable. Please contact us or try again later.'], 503);
    }
    if ($allowed === false) {
        header('Retry-After: ' . $windowSeconds);
        drade_json(['ok' => false, 'error' => 'Too many requests. Please try again shortly.'], 429);
    }
}
