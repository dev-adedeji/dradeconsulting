<?php
/**
 * Drade Consulting - GET api/pricing.php
 *
 * Read-only availability + quote endpoint for the enquiry-first flow.
 * Never charges anything: it reports the venue, its stored daily price,
 * whether a requested slot is free, any conflicting blocks/overlapping
 * bookings, and the venue's active published rates (e.g. workspace packages).
 * Pricing is informational only; the booking amount is set by staff later.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';

require_once __DIR__ . '/../inc/rate-limit.php';

drade_require_method('GET');

drade_require_rate_limit('rate-pricing', 60, 600);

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

// Day-granular availability: hall/outdoor close the whole day, workspace seats.
$dayState    = ['state' => 'open', 'seats_total' => null, 'seats_left' => null];
$overlapping = false;
$blocked     = false;
$state       = null;
if ($date !== '') {
    try {
        $dayState = drade_venue_day_state((int) $venue['id'], $date);
    } catch (Throwable $e) {
        drade_log_error('pricing day_state failed: ' . $e->getMessage());
        drade_json(['ok' => false, 'error' => 'Availability could not be checked. Please try again shortly.'], 503);
    }
    $state       = (string) ($dayState['state'] ?? 'open');
    $overlapping = $state === 'booked' || $state === 'held';
    $blocked     = $state === 'blocked';
}

// Any open day (or seats remaining for the workspace) can take the request.
$available = $state === null || $state === 'open';

// Active published rates for this venue (e.g. workspace package totals).
// Wrapped so a missing/absent `rates` table never breaks the quote.
$rates = [];
try {
    $rateStmt = drade_db()->prepare(
        'SELECT `label`, `price_kobo`, `unit` FROM `rates`'
        . ' WHERE `venue_id` = :id AND `active` = 1 ORDER BY `price_kobo` ASC'
    );
    $rateStmt->execute([':id' => (int) $venue['id']]);
    foreach ($rateStmt->fetchAll() as $row) {
        $rates[] = [
            'label'      => (string) ($row['label'] ?? ''),
            'price_kobo' => (int) ($row['price_kobo'] ?? 0),
            'unit'       => (string) ($row['unit'] ?? 'flat'),
        ];
    }
} catch (Throwable $e) {
    drade_log_error('pricing rates failed: ' . $e->getMessage());
    $rates = [];
}

drade_json([
    'ok'    => true,
    'venue' => [
        'key'        => (string) $venue['key'],
        'name'       => (string) $venue['name'],
        'price_kobo' => (int) ($venue['price_kobo'] ?? 0),
        'price_unit' => (string) ($venue['price_unit'] ?? 'flat'),
    ],
    // Active published rates for this venue (empty when none / table absent).
    'rates'     => $rates,
    'available' => $available,
    // 'blocked' | 'booked' | 'held' | 'open' (null when no date is supplied).
    'state'     => $state,
    // Workspace seat figures; null for whole-day spaces.
    'seats_total' => $dayState['seats_total'] ?? null,
    'seats_left'  => $dayState['seats_left'] ?? null,
    'capacity' => $venue['capacity'] === null ? null : (int) $venue['capacity'],
    // Legacy fields kept for older callers: a busy day reports overlapping.
    'blocked'     => $blocked ? [['date' => $date, 'start' => $start, 'end' => $end]] : [],
    'overlapping' => $overlapping,
]);
