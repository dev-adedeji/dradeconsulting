<?php
/**
 * Drade Consulting - GET api/pricing.php
 *
 * Read-only availability + authoritative quote endpoint.
 *
 * Query parameters (all optional except venue for a quote):
 *   venue   venue key (training|workspace|outdoor)
 *   date    legacy single day (used as start_date when start_date absent)
 *   start_date / end_date   inclusive ISO dates for a range
 *   rate_id rate id or package_key (opens a package; end is derived)
 *   guests  seats / headcount
 *   start / end  legacy slot times (kept for older callers)
 *
 * The server computes every amount. The response never echoes a client total
 * and contains no personal data. When no date is supplied, only the venue and
 * its selectable rates are returned (legacy behaviour).
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/auth.php';

require_once __DIR__ . '/../inc/rate-limit.php';

drade_require_method('GET');

// Authenticated staff/admin quoting is not part of the anonymous public
// rate-limit surface: the admin create-booking dialog calls this endpoint
// directly and must keep working if the private counter store is temporarily
// unavailable. Only start a session when the browser already presents one so
// anonymous pricing requests do not create sessions.
$pricingAdmin = null;
if (isset($_COOKIE['DRADESESSID'])) {
    drade_secure_session_start();
    $pricingAdmin = drade_admin_user();
}
$pricingAdminRole = is_array($pricingAdmin) ? (string) ($pricingAdmin['role'] ?? '') : '';
if (!in_array($pricingAdminRole, ['admin', 'staff'], true)) {
    drade_require_rate_limit('rate-pricing', 60, 600);
}

// ---- Venue ------------------------------------------------------------------
$venues = drade_available_venues();

$venueKey = isset($_GET['venue']) ? strtolower(trim((string) $_GET['venue'])) : '';
if ($venueKey === '') {
    drade_json([
        'ok'     => true,
        'venues' => $venues,
    ]);
}

$venue = drade_venue_by_key($venueKey);
if ($venue === null || (int) ($venue['active'] ?? 0) !== 1) {
    drade_json(['ok' => false, 'error' => 'Unknown venue.'], 404);
}

// ---- Dates ------------------------------------------------------------------
$date = isset($_GET['date']) ? trim((string) $_GET['date']) : '';
$startDate = isset($_GET['start_date']) ? trim((string) $_GET['start_date']) : '';
$endDate   = isset($_GET['end_date']) ? trim((string) $_GET['end_date']) : '';

$startDate = $startDate !== '' ? $startDate : $date;
$endDate   = $endDate !== '' ? $endDate : ($startDate !== '' ? $startDate : '');

if ($startDate !== '' && !drade_valid_date($startDate)) {
    drade_json(['ok' => false, 'error' => 'Invalid date.'], 422);
}
if ($endDate !== '' && !drade_valid_date($endDate)) {
    drade_json(['ok' => false, 'error' => 'Invalid date.'], 422);
}

// ---- Slot times (legacy) ----------------------------------------------------
$slotStart = isset($_GET['start']) ? trim((string) $_GET['start']) : '';
$slotEnd   = isset($_GET['end']) ? trim((string) $_GET['end']) : '';
$slotStart = $slotStart !== '' && drade_valid_time($slotStart) ? $slotStart . ':00' : DRADE_FULL_DAY_START;
$slotEnd   = $slotEnd !== '' && drade_valid_time($slotEnd) ? $slotEnd . ':00' : DRADE_FULL_DAY_END;

// ---- Guests / rate ----------------------------------------------------------
$guests = isset($_GET['guests']) ? (int) $_GET['guests'] : 1;
$guests = max(1, min(500, $guests));

$rateId = null;
if (isset($_GET['rate_id']) && is_string($_GET['rate_id']) && trim($_GET['rate_id']) !== '') {
    $rateId = trim($_GET['rate_id']);
} elseif (isset($_GET['package']) && is_string($_GET['package']) && trim($_GET['package']) !== '') {
    $rateId = trim($_GET['package']);
} elseif (isset($_GET['rate_key']) && is_string($_GET['rate_key']) && trim($_GET['rate_key']) !== '') {
    $rateId = trim($_GET['rate_key']);
}

// Selectable rates (active, bookable, complete) - also used for the legacy list.
$selectable = [];
try {
    $selectable = drade_bookable_rates((int) $venue['id']);
} catch (Throwable $e) {
    drade_log_error('pricing rates failed: ' . $e->getMessage());
    $selectable = [];
}

// Legacy "rates" list: active rows only (kept shaped as before, with extras).
$rates = [];
try {
    foreach (drade_venue_rates((int) $venue['id']) as $row) {
        if ((int) ($row['active'] ?? 0) !== 1) {
            continue;
        }
        $rates[] = [
            'label'         => (string) ($row['label'] ?? ''),
            'price_kobo'    => (int) ($row['price_kobo'] ?? 0),
            'unit'          => (string) ($row['unit'] ?? 'flat'),
            'id'            => (int) ($row['id'] ?? 0),
            'package_key'   => $row['package_key'] ?? null,
            'duration_days' => isset($row['duration_days']) ? (int) $row['duration_days'] : null,
            'billing_basis' => $row['billing_basis'] ?? null,
            'bookable'      => ((int) ($row['bookable'] ?? 0) === 1),
        ];
    }
} catch (Throwable $e) {
    drade_log_error('pricing rates list failed: ' . $e->getMessage());
    $rates = [];
}

// No date given: venue + rates only (legacy shape preserved).
if ($startDate === '') {
    drade_json([
        'ok'    => true,
        'venue' => [
            'key'        => (string) $venue['key'],
            'name'       => (string) $venue['name'],
            'price_kobo' => (int) ($venue['price_kobo'] ?? 0),
            'price_unit' => (string) ($venue['price_unit'] ?? 'flat'),
        ],
        'rates'       => $rates,
        'packages'    => $selectable,
        'available'   => true,
        'state'       => null,
        'seats_total' => null,
        'seats_left'  => null,
        'capacity'    => $venue['capacity'] === null ? null : (int) $venue['capacity'],
        'blocked'     => [],
        'overlapping' => false,
    ]);
}

// ---- Authoritative quote ----------------------------------------------------
try {
    $quote = drade_quote(
        $venue,
        $startDate,
        $endDate !== '' ? $endDate : null,
        $guests,
        $rateId,
        $slotStart,
        $slotEnd
    );
} catch (Throwable $e) {
    drade_log_error('pricing quote failed: ' . $e->getMessage());
    drade_json(['ok' => false, 'error' => 'Availability could not be checked. Please try again shortly.'], 503);
}

if (empty($quote['ok'])) {
    $code = (string) ($quote['code'] ?? 'error');
    $status = in_array($code, ['invalid_range', 'range_too_long', 'guests', 'rate'], true) ? 422 : 503;
    drade_json([
        'ok'    => false,
        'error' => (string) ($quote['error'] ?? 'Quote unavailable.'),
        'code'  => $code,
    ], $status);
}

$seatBased = (string) $quote['venue_key'] === 'workspace';
$state     = (string) $quote['state'];

// Legacy day fields (single-day callers or the first day of a range).
$seatsLeft = $quote['seats_left'];
drade_json([
    'ok'    => true,
    'venue' => [
        'key'        => (string) $venue['key'],
        'name'       => (string) $venue['name'],
        'price_kobo' => (int) ($venue['price_kobo'] ?? 0),
        'price_unit' => (string) ($venue['price_unit'] ?? 'flat'),
    ],
    'rates'    => $rates,
    'packages' => $selectable,

    // Legacy fields.
    'available'   => (bool) $quote['available'],
    'state'       => $quote['available'] ? 'open' : $state,
    'seats_total' => $seatBased ? $quote['seats_total'] : null,
    'seats_left'  => $seatBased ? $seatsLeft : null,
    'capacity'    => $venue['capacity'] === null ? null : (int) $venue['capacity'],
    'blocked'     => $quote['available']
        ? []
        : [['date' => (string) $quote['conflict_date'], 'start' => (string) $startDate, 'end' => (string) $endDate]],
    'overlapping' => !$quote['available'],

    // Structured quote (server-authoritative).
    'quote' => [
        'start_date'     => $quote['start_date'],
        'end_date'       => $quote['end_date'],
        'days'           => $quote['days'],
        'dates'          => $quote['dates'],
        'guests'         => $quote['guests'],
        'seats'          => $quote['seats'],
        'seats_total'    => $quote['seats_total'],
        'rate_id'        => $quote['rate_id'],
        'rate_key'       => $quote['rate_key'],
        'rate_label'     => $quote['rate_label'],
        'duration_days'  => $quote['duration_days'],
        'billing_basis'  => $quote['billing_basis'],
        'package_key'    => $quote['package_key'],
        'package_label'  => $quote['package_label'],
        'package_days'   => $quote['package_days'],
        'package_price_kobo' => $quote['package_price_kobo'],
        'daily_price_kobo'   => $quote['daily_price_kobo'],
        'nightly_total_kobo' => $quote['nightly_total_kobo'],
        'total_kobo'     => $quote['total_kobo'],
        'savings_kobo'   => $quote['savings_kobo'],
        'currency'       => $quote['currency'],
        'full_day'       => $quote['full_day'],
        'start_time'     => $quote['start_time'],
        'end_time'       => $quote['end_time'],
    ],
    'availability' => [
        'available'     => (bool) $quote['available'],
        'reason'        => $quote['reason'],
        'state'         => $state,
        'conflict_date' => $quote['conflict_date'],
        'seats_left'    => $quote['seats_left'],
        'seats_min_left' => $quote['seats_min_left'],
    ],
]);
