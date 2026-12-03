<?php
/**
 * Drade Consulting - GET api/pricing.php
 *
 * Read-only availability + quote endpoint for the enquiry-first flow.
 * Never charges anything: it reports the venue, its stored price (may be 0 =
 * "on request"), whether a requested slot is free, and any conflicting blocks/
 * overlapping bookings. Nicknamed "pricing" but there is no published price.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';

/**
 * Simple file-based rate limit stored OUTSIDE the webroot, keyed per bucket+IP.
 * Returns true when the request is allowed, false when the limit is exceeded.
 * Fail-open when the counter store is unavailable so real users are not blocked.
 *
 * @param string $bucket Logical bucket name (e.g. "rate-pricing").
 */
if (!function_exists('drade_rate_limit')) {
    function drade_rate_limit(string $bucket, int $max, int $windowSeconds): bool
    {
        $config = drade_config();
        $dir    = (is_array($config) && isset($config['private_dir']) && is_string($config['private_dir']))
            ? $config['private_dir'] : '';
        if ($dir === '' || strpos($dir, 'CHANGE_ME') !== false) {
            return false; // Not configured: fail closed to block abuse.
        }
        $dir = rtrim($dir, '/\\');
        if (!is_dir($dir) || !is_writable($dir)) {
            return false; // Store unavailable: fail closed.
        }

        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        if ($ip === '') {
            $ip = 'unknown';
        }
        $ip = preg_replace('/[^0-9A-Za-z_.:-]/', '_', $ip) ?? 'unknown';

        $key  = preg_replace('/[^A-Za-z0-9._-]/', '_', $bucket) . '-' . $ip;
        $file = $dir . '/' . $key . '.txt';
        $now  = time();

        $fh = @fopen($file, 'c+b');
        if ($fh === false) {
            return false; // Cannot open store: fail closed.
        }

        $allowed = false;
        if (flock($fh, LOCK_EX)) {
            $raw   = stream_get_contents($fh);
            $hits  = [];
            if (is_string($raw) && $raw !== '') {
                foreach (preg_split('/\s+/', trim($raw)) ?: [] as $ts) {
                    if ($ts !== '' && ctype_digit($ts) && (int) $ts > ($now - $windowSeconds)) {
                        $hits[] = (int) $ts;
                    }
                }
            }

            if (count($hits) < $max) {
                $allowed = true;
                $hits[]  = $now;
            }

            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, implode("\n", array_map('strval', $hits)) . "\n");
            fflush($fh);
            flock($fh, LOCK_UN);
        }

        fclose($fh);
        return $allowed;
    }
}

drade_require_method('GET');

if (!drade_rate_limit('rate-pricing', 60, 600)) {
    drade_json(['ok' => false, 'error' => 'Too many requests. Please try again shortly.'], 429);
}

// ---- Input ------------------------------------------------------------------
$venues = drade_available_venues();

$venueKey = isset($_GET['venue']) ? strtolower(trim((string) $_GET['venue'])) : '';
if ($venueKey === '') {
    drade_json([
        'ok'     => true,
        'venues' => $venues,
    ]);
}

$venue = drade_venue_by_key($venueKey);
if ($venue === null) {
    drade_json(['ok' => false, 'error' => 'Unknown venue.'], 404);
}

$date = isset($_GET['date']) ? trim((string) $_GET['date']) : '';
if ($date !== '' && !drade_valid_date($date)) {
    drade_json(['ok' => false, 'error' => 'Invalid date.'], 422);
}

$start = isset($_GET['start']) ? trim((string) $_GET['start']) : '';
$end   = isset($_GET['end']) ? trim((string) $_GET['end']) : '';

$hasSlot = ($date !== '' && drade_valid_time($start) && drade_valid_time($end) && drade_time_lt($start, $end));

$overlapping = false;
$blocked     = false;
$state       = null;
if ($hasSlot) {
    $overlapping = drade_overlapping_booking((int) $venue['id'], $date, $start, $end) !== null;
    $blocked     = drade_blocked_slot((int) $venue['id'], $date, $start, $end) !== null;
    // Derive five-state label; 'requested' is soft and never blocks.
    $state       = drade_slot_state((int) $venue['id'], $date, $start, $end);
}

drade_json([
    'ok'    => true,
    'venue' => [
        'key'        => (string) $venue['key'],
        'name'       => (string) $venue['name'],
        'price_kobo' => (int) ($venue['price_kobo'] ?? 0),
        'price_unit' => (string) ($venue['price_unit'] ?? 'flat'),
    ],
    'available'     => $hasSlot ? (!$overlapping && !$blocked) : true,
    // Requested enquiry stays available; held/booked/blocked do not.
    'state'         => $state,
    'blocked'       => $blocked ? [['date' => $date, 'start' => $start, 'end' => $end]] : [],
    'overlapping'   => $overlapping,
]);
