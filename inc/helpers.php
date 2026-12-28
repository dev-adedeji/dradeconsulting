<?php
/**
 * Drade Consulting - shared helpers (pure functions + small DB reads).
 *
 * Everything here is intentionally dependency-light: the only external
 * dependency is drade_db() from inc/db.php. All output is escaped by callers,
 * all input is treated as untrusted.
 */

declare(strict_types=1);

/**
 * Escape a string for safe insertion into HTML.
 */
function drade_h(?string $s): string
{
    return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * Generate a human-friendly booking reference.
 *
 * Format: DRD-yyMM-XXXX where XXXX is 4 characters from a Crockford-style
 * base32 alphabet (no I, L, O, U). Uniqueness is not guaranteed here; callers
 * rely on the bookings.reference UNIQUE key and retry on collision.
 */
function drade_ref(): string
{
    $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    $max      = strlen($alphabet) - 1;

    $suffix = '';
    for ($i = 0; $i < 4; $i++) {
        $suffix .= $alphabet[random_int(0, $max)];
    }

    return 'DRD-' . date('ym') . '-' . $suffix;
}

/**
 * Generate an unguessable per-booking payment token (48 hex chars).
 *
 * Random (not derived from the reference) so guessing a reference cannot
 * grant access to a public payment or confirmation page. Fits VARCHAR(64).
 */
function drade_payment_token(): string
{
    // 24 random bytes -> 48 hex chars; fixed width fits VARCHAR(64) exactly.
    return bin2hex(random_bytes(24));
}

/**
 * Format a kobo amount as major units with a currency prefix.
 *
 * @param int    $kobo     Amount in the minor unit (kobo for NGN, cents for USD).
 * @param string $currency ISO currency code shown as a prefix.
 */
function drade_money(int $kobo, string $currency = 'NGN'): string
{
    $major = number_format($kobo / 100, 2, '.', ',');
    return trim($currency) . ' ' . $major;
}

/**
 * Format a kobo amount for admin display.
 *
 * NGN uses the naira sign with no space: 0-decimals when the amount is whole,
 * otherwise 2 (honouring payments_display_decimals when set to "0"/"1").
 * Other currencies keep the "CODE amount" shape.
 */
function drade_money_display(int $kobo, string $currency = 'NGN'): string
{
    $currency = strtoupper(trim($currency));

    $decimals = ($kobo % 100 === 0) ? 0 : 2;

    if ($currency === 'NGN') {
        return "\u{20A6}" . number_format($kobo / 100, $decimals, '.', ',');
    }

    return $currency . ' ' . number_format($kobo / 100, $decimals, '.', ',');
}

/**
 * Append one row to the booking activity log. Never throws.
 */
function drade_log_activity(int $bookingId, ?int $staffId, string $action, ?string $detail = null): void
{
    try {
        $stmt = drade_db()->prepare(
            'INSERT INTO `booking_activity` (`booking_id`, `staff_id`, `action`, `detail`)'
            . ' VALUES (:b, :s, :a, :d)'
        );
        $stmt->execute([
            ':b' => $bookingId,
            ':s' => $staffId,
            ':a' => $action,
            ':d' => $detail,
        ]);
    } catch (Throwable $e) {
        drade_log_error('log_activity failed: ' . $e->getMessage());
    }
}

/**
 * Insert one admin notification. Never throws (the table may not exist yet).
 */
function drade_notify(string $type, string $title, ?string $body, ?int $bookingId): void
{
    try {
        $stmt = drade_db()->prepare(
            'INSERT INTO `notifications` (`type`, `title`, `body`, `booking_id`)'
            . ' VALUES (:t, :ti, :b, :bid)'
        );
        $stmt->execute([
            ':t'   => $type,
            ':ti'  => $title,
            ':b'   => $body,
            ':bid' => $bookingId,
        ]);
    } catch (Throwable $e) {
        drade_log_error('notify failed: ' . $e->getMessage());
    }
}

/**
 * Return an inline stroke SVG for an admin icon. The single home for SVG paths.
 */
function drade_icon(string $name, int $size = 20): string
{
    // Normalised path set: 24x24 viewBox, stroke-based, currentColor.
    $paths = [
        'dashboard'   => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
        'bookings'    => '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 9h18M8 2v4M16 2v4"/>',
        'availability'=> '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 9h18M8 2v4M16 2v4"/><path d="M9 14l2 2 4-4"/>',
        'settings'    => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M19 5l-2 2M7 17l-2 2"/>',
        'staff'       => '<circle cx="9" cy="8" r="3"/><path d="M3 20a6 6 0 0112 0"/><path d="M16 8a3 3 0 010 6M21 20a5 5 0 00-4-4.9"/>',
        'logout'      => '<path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><path d="M16 17l5-5-5-5M21 12H9"/>',
        'bell'        => '<path d="M18 8a6 6 0 10-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 01-3.4 0"/>',
        'search'      => '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/>',
        'calendar'    => '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 9h18M8 2v4M16 2v4"/>',
        'person'      => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0116 0"/>',
        'money'       => '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 12h.01M18 12h.01"/>',
        'chevron-left'=> '<path d="M15 6l-6 6 6 6"/>',
        'chevron-right'=> '<path d="M9 6l6 6-6 6"/>',
        'plus'        => '<path d="M12 5v14M5 12h14"/>',
        'check'       => '<path d="M20 6L9 17l-5-5"/>',
        'x'           => '<path d="M18 6L6 18M6 6l12 12"/>',
        'shield'      => '<path d="M12 3l7 3v5c0 4.5-3 8-7 10-4-2-7-5.5-7-10V6z"/>',
        'chart'       => '<path d="M4 20V10M10 20V4M16 20v-6M22 20H2"/>',
    ];

    if (!array_key_exists($name, $paths)) {
        $paths['__dot__'] = '<circle cx="12" cy="12" r="2.5"/>';
        $name = '__dot__';
    }

    $size = $size > 0 ? $size : 20;

    return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size
        . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . $paths[$name] . '</svg>';
}

/**
 * List venues, optionally only active ones.
 *
 * @return array<int,array<string,mixed>>
 */
function drade_available_venues(bool $activeOnly = true): array
{
    $sql = 'SELECT `id`, `key`, `name`, `price_kobo`, `price_unit`, `capacity`, `active` FROM `venues`';
    if ($activeOnly) {
        $sql .= ' WHERE `active` = 1';
    }
    $sql .= ' ORDER BY `name` ASC';

    $stmt = drade_db()->query($sql);
    return $stmt->fetchAll();
}

/**
 * Fetch a single venue by its stable string key.
 *
 * @return array<string,mixed>|null
 */
function drade_venue_by_key(string $key): ?array
{
    $stmt = drade_db()->prepare(
        'SELECT `id`, `key`, `name`, `price_kobo`, `price_unit`, `capacity`, `active` '
        . 'FROM `venues` WHERE `key` = :k LIMIT 1'
    );
    $stmt->execute([':k' => $key]);
    $row = $stmt->fetch();

    return $row === false ? null : $row;
}

/**
 * Blocking predicate shared by every range/day/seat check.
 *
 * Consuming = paid, or confirmed with a live hold (hold_expires_at NULL means a
 * legacy indefinite hold, which still consumes). new/reviewing/cancelled/
 * declined/refunded never consume. Single source of truth (fail closed: callers
 * must not diverge from this).
 */
function drade_consuming_sql(): string
{
    return " AND ( `status` = 'paid' "
        . "OR (`status` = 'confirmed' AND (`hold_expires_at` IS NULL OR `hold_expires_at` > NOW())) )";
}

/** Inclusive range of calendar days is capped here (weekends included). */
const DRADE_MAX_RANGE_DAYS = 180;

/** Full-day start/end times used by exclusive (non-workstation) bookings. */
const DRADE_FULL_DAY_START = '00:00:00';
const DRADE_FULL_DAY_END   = '23:59:59';

/** Default seat count when a workspace venue has no capacity set. */
const DRADE_DEFAULT_WORKSPACE_SEATS = 20;

/**
 * Normalise a date-ish value (string, DateTimeImmutable, or null) to 'Y-m-d'.
 *
 * Returns null for anything that is not a real calendar date. Bootstrap pins
 * PHP to Africa/Lagos and db.php pins MySQL to +01:00, so day math is exact.
 */
function drade_date_normalize($value): ?string
{
    if ($value instanceof DateTimeImmutable) {
        return $value->format('Y-m-d');
    }

    if (!is_string($value)) {
        return null;
    }

    $value = trim($value);
    if ($value === '') {
        return null;
    }

    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if ($dt === false || $dt->format('Y-m-d') !== $value) {
        return null;
    }

    return $value;
}

/**
 * Inclusive calendar-day span of a range.
 *
 * An inclusive range counts both endpoints as booked days. A legacy NULL
 * end date means a single day. Returns null for an invalid or reversed range.
 *
 * @param string      $start ISO 'Y-m-d' first day (inclusive).
 * @param string|null $end   ISO 'Y-m-d' last day (inclusive); null = one day.
 * @return array{start:string,end:string,days:int}|null
 */
function drade_inclusive_range(string $start, ?string $end = null): ?array
{
    $s = drade_date_normalize($start);
    if ($s === null) {
        return null;
    }

    $e = ($end === null || trim($end) === '') ? $s : drade_date_normalize($end);
    if ($e === null) {
        return null;
    }

    $sd = new DateTimeImmutable($s);
    $ed = new DateTimeImmutable($e);
    if ($ed < $sd) {
        return null;
    }

    $days = (int) $sd->diff($ed)->days + 1;

    return ['start' => $s, 'end' => $e, 'days' => $days];
}

/**
 * Enumerable inclusive days of a range (endpoints included).
 *
 * @return array<int,string>|null List of 'Y-m-d', or null for an invalid range.
 */
function drade_range_days(string $start, ?string $end = null): ?array
{
    $range = drade_inclusive_range($start, $end);
    if ($range === null) {
        return null;
    }

    $days = [];
    $cursor = new DateTimeImmutable($range['start']);
    $last   = $range['end'];
    while ($cursor->format('Y-m-d') <= $last) {
        $days[] = $cursor->format('Y-m-d');
        $cursor = $cursor->modify('+1 day');
    }

    return $days;
}

/**
 * Whether a range obeys the inclusive cap (and thus is allowed).
 *
 * Enforced before any query so a client cannot request a million days.
 */
function drade_range_within_limit(string $start, ?string $end = null, int $maxDays = DRADE_MAX_RANGE_DAYS): bool
{
    $range = drade_inclusive_range($start, $end);
    if ($range === null) {
        return false;
    }

    return $range['days'] >= 1 && $range['days'] <= max(1, $maxDays);
}

/**
 * Range-availability result skeleton.
 *
 * @return array{
 *   available:bool,
 *   reason:?string,
 *   state:string,
 *   conflict_date:?string,
 *   seats_total:?int,
 *   seats_requested:?int,
 *   seats_left:?int,
 *   seats_min_left:?int,
 *   days_checked:int
 * }
 */
function drade_range_result(): array
{
    return [
        'available'       => false,
        'reason'          => null,
        'state'           => 'unknown',
        'conflict_date'   => null,
        'seats_total'     => null,
        'seats_requested' => null,
        'seats_left'      => null,
        'seats_min_left'  => null,
        'days_checked'    => 0,
    ];
}

/**
 * Fail-closed range-availability check with ONE bounded booking query + ONE
 * bounded staff-block query.
 *
 * Rules:
 *   - workstation (venue key 'workspace') is seat-based: every consuming
 *       booking on each inclusive day tallies guests against capacity; the
 *       requested guests must fit on EVERY day.
 *   - every other venue (training/outdoor/other) is full-day exclusive: ANY
 *       consuming booking or ANY availability block overlapping any requested
 *       day rejects the whole range.
 *   - staff availability_blocks: a whole-day row, or a timed row within the
 *       requested window. For daily/pass calculations $checkTimes=false, so
 *       ANY block on a requested day rejects (fail closed); for old timed
 *       bookings on a workstation we still pass the legacy slot window so an
 *       unrelated partial block does not falsely reject a seat.
 *   - legacy rows have booking_end_date NULL: treated as their single day and,
 *       for exclusive venues, always block (a timed legacy booking takes the
 *       whole day).
 *
 * @param array{id:int,key:string,capacity:int|mixed} $venue
 * @param string      $start  First requested day (inclusive).
 * @param string|null $end    Last requested day (inclusive); null = one day.
 * @param int         $guests Seats requested (workspace) or headcount.
 * @param string      $startTime Slot start 'HH:MM:SS' for legacy timed rows.
 * @param string      $endTime   Slot end 'HH:MM:SS' for legacy timed rows.
 * @param string|null $excludeRef Booking reference to ignore (own re-check).
 * @param bool        $checkTimes Restrict workspace blocks to the slot window.
 * @return array string-keyed result (see drade_range_result()).
 */
function drade_range_availability(
    array $venue,
    string $start,
    ?string $end,
    int $guests,
    string $startTime = DRADE_FULL_DAY_START,
    string $endTime = DRADE_FULL_DAY_END,
    ?string $excludeRef = null,
    bool $checkTimes = true
): array {
    $result = drade_range_result();
    $result['state'] = 'error';

    $range = drade_inclusive_range($start, $end);
    if ($range === null) {
        $result['reason'] = 'invalid_range';
        return $result;
    }
    if ($range['days'] > DRADE_MAX_RANGE_DAYS) {
        $result['reason'] = 'range_too_long';
        $result['days_checked'] = $range['days'];
        return $result;
    }

    $result['days_checked'] = $range['days'];
    $rangeStart = $range['start'];
    $rangeEnd   = $range['end'];

    $venueId  = (int) ($venue['id'] ?? 0);
    $venueKey = strtolower((string) ($venue['key'] ?? ''));
    if ($venueId <= 0 || $venueKey === '') {
        $result['reason'] = 'invalid_venue';
        return $result;
    }

    $seatBased = $venueKey === 'workspace';
    $guests    = max(0, $guests);

    $capacity = isset($venue['capacity']) && $venue['capacity'] !== null
        ? (int) $venue['capacity']
        : 0;
    $seats = $capacity > 0 ? $capacity : DRADE_DEFAULT_WORKSPACE_SEATS;
    if ($seatBased) {
        $result['seats_total']     = $seats;
        $result['seats_requested'] = $guests;
    }

    // Whole-day staff blocks win outright, regardless of venue type.
    $blocking = drade_consuming_sql();

    try {
        $pdo = drade_db();
    } catch (Throwable $e) {
        drade_log_error('range_availability db failed: ' . $e->getMessage());
        $result['reason'] = 'availability_unavailable';
        return $result;
    }

    // ---- Query 1 (bounded): consuming bookings overlapping the range --------
    // One bounded query. A multi-day row always overlaps its whole span; a
    // single-day row (legacy NULL end or same-day) overlaps the slot window.
    $bookingsParams = [
        ':vid'        => $venueId,
        ':start'      => $rangeStart,
        ':end'        => $rangeEnd,
        ':start_time' => $startTime,
        ':end_time'   => $endTime,
    ];
    $bookingsSql = 'SELECT `id`, `reference`, `status`, `booking_date`, `booking_end_date`,'
        . ' `start_time`, `end_time`, `guests` FROM `bookings`'
        . ' WHERE `venue_id` = :vid'
        . ' AND `booking_date` <= :end'
        . ' AND COALESCE(`booking_end_date`, `booking_date`) >= :start'
        . $blocking
        . ' AND ( COALESCE(`booking_end_date`, `booking_date`) > `booking_date`'
        . '       OR (`start_time` <= :end_time AND `end_time` >= :start_time) )';

    if ($excludeRef !== null && $excludeRef !== '') {
        $bookingsSql .= ' AND `reference` <> :ref';
        $bookingsParams[':ref'] = $excludeRef;
    }

    try {
        $stmt = $pdo->prepare($bookingsSql);
        $stmt->execute($bookingsParams);
        $rows = $stmt->fetchAll();
    } catch (Throwable $e) {
        // Pre-008 shape without booking_end_date (or hold column): fail closed.
        drade_log_error('range_availability booking query failed: ' . $e->getMessage());
        $result['reason'] = 'availability_unavailable';
        return $result;
    }

    // ---- Query 2 (bounded): staff blocks overlapping the range --------------
    $blockSql = 'SELECT `id`, `venue_id`, `block_date`, `start_time`, `end_time`, `reason`'
        . ' FROM `availability_blocks`'
        . ' WHERE `venue_id` = :vid AND `block_date` BETWEEN :start AND :end'
        . ' ORDER BY `block_date` ASC';
    $blockParams = [':vid' => $venueId, ':start' => $rangeStart, ':end' => $rangeEnd];
    try {
        $stmt = $pdo->prepare($blockSql);
        $stmt->execute($blockParams);
        $blocks = $stmt->fetchAll();
    } catch (Throwable $e) {
        drade_log_error('range_availability block query failed: ' . $e->getMessage());
        $result['reason'] = 'availability_unavailable';
        return $result;
    }

    if ($rows === [] && $blocks === []) {
        $result['available'] = true;
        $result['state']     = 'open';
        if ($seatBased) {
            $result['seats_left']     = $seats - $guests;
            $result['seats_min_left'] = $seats - $guests;
        }
        return $result;
    }

    // ---- Evaluate staff blocks ----------------------------------------------
    $blocked = null;
    foreach ($blocks as $block) {
        $blockFullDay = ($block['start_time'] === null || $block['end_time'] === null);
        if (!$blockFullDay && $seatBased && $checkTimes) {
            // Timed block only matters if it overlaps the requested slot.
            $bs = (string) $block['start_time'];
            $be = (string) $block['end_time'];
            if (!($bs <= $endTime && $be >= $startTime)) {
                continue;
            }
        }
        // Any remaining block covers a requested day (exclusive venues and
        // daily/pass windows reject on any block day).
        $blocked = $block;
        break;
    }

    if ($blocked !== null) {
        $result['available']     = false;
        $result['reason']        = 'blocked';
        $result['state']         = 'blocked';
        $result['conflict_date'] = (string) $blocked['block_date'];
        if ($seatBased) {
            $result['seats_left'] = max(0, $seats - $guests);
        }
        return $result;
    }

    // ---- Exclusive venues: any consuming booking closes the whole range ----
    if (!$seatBased) {
        if ($rows === []) {
            $result['available'] = true;
            $result['state']     = 'open';
            return $result;
        }

        // Prefer a paid/held booking row for the reason.
        foreach ($rows as $row) {
            $result['available']     = false;
            $result['reason']        = 'booked';
            $result['state']         = ((string) $row['status'] === 'paid') ? 'booked' : 'held';
            $result['conflict_date'] = (string) $row['booking_date'];
            return $result;
        }
    }

    // ---- Seat-based (workspace): tally guests per requested day -------------
    $days = drade_range_days($rangeStart, $rangeEnd) ?? [];
    $tallies = [];
    foreach ($days as $d) {
        $tallies[$d] = 0;
    }

    foreach ($rows as $row) {
        $rowStart = (string) $row['booking_date'];
        $rowEnd   = $row['booking_end_date'] !== null ? (string) $row['booking_end_date'] : $rowStart;
        if ($rowEnd < $rangeStart || $rowStart > $rangeEnd) {
            continue;
        }
        $g = max(0, (int) $row['guests']);
        if ($rowStart === $rowEnd) {
            if (isset($tallies[$rowStart])) {
                $tallies[$rowStart] += $g;
            }
            continue;
        }
        foreach ($days as $d) {
            if ($d >= $rowStart && $d <= $rowEnd) {
                $tallies[$d] += $g;
            }
        }
    }

    $minLeft = PHP_INT_MAX;
    $worst   = null;
    foreach ($tallies as $d => $used) {
        $left = $seats - (int) $used - $guests;
        if ($left < $minLeft) {
            $minLeft = $left;
            $worst   = $d;
        }
    }

    $result['seats_min_left'] = max(0, $minLeft);
    $result['seats_left']     = max(0, $minLeft);

    if ($minLeft < 0) {
        $result['available']     = false;
        $result['reason']        = 'seats';
        $result['state']         = 'booked';
        $result['conflict_date'] = $worst;
        return $result;
    }

    $result['available'] = true;
    $result['state']     = 'open';

    return $result;
}

/**
 * Append one admin_audit row. Fail-safe: never throws (table may not exist).
 *
 * Actor is taken from the session when $staffId is null. Never log secrets.
 */
function drade_audit(
    string $action,
    ?string $entity = null,
    ?int $entityId = null,
    ?string $detail = null,
    ?int $staffId = null
): void {
    try {
        $sessionEmail = isset($_SESSION['admin_email']) && is_string($_SESSION['admin_email'])
            ? $_SESSION['admin_email']
            : '';

        $sessionId = isset($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : 0;

        $actorId    = $staffId ?? ($sessionId > 0 ? $sessionId : null);
        $actorEmail = $sessionEmail;

        $ip = '';
        if (function_exists('drade_client_ip')) {
            $ip = substr(drade_client_ip(), 0, 45);
        }

        $stmt = drade_db()->prepare(
            'INSERT INTO `admin_audit` '
            . '(`staff_id`, `staff_email_snapshot`, `action`, `entity`, `entity_id`, `detail`, `ip`) '
            . 'VALUES (:sid, :email, :action, :entity, :eid, :detail, :ip)'
        );
        $stmt->execute([
            ':sid'    => $actorId,
            ':email'  => mb_substr($actorEmail, 0, 150, 'UTF-8'),
            ':action' => mb_substr($action, 0, 60, 'UTF-8'),
            ':entity' => $entity !== null ? mb_substr($entity, 0, 40, 'UTF-8') : null,
            ':eid'    => $entityId,
            ':detail' => $detail,
            ':ip'     => $ip !== '' ? $ip : null,
        ]);
    } catch (Throwable $e) {
        drade_log_error('audit failed: ' . $e->getMessage());
    }
}

/**
 * Find a ws_blocking slot row for a venue/day/slot (delegates, kept stable).
 *
 * Returns null when nothing covers the slot, otherwise a small row array. A
 * NULL start/end means whole-day. Fail-safe: null on any error (callers doing
 * pre-checks treat that as "no slot conflict", the authoritative range helper
 * is still the gate).
 *
 * @return array<string,mixed>|null
 */
function drade_blocked_slot(int $venue_id, string $date, string $start, string $end): ?array
{
    try {
        $sql = 'SELECT `id`, `venue_id`, `block_date`, `start_time`, `end_time`, `reason` '
            . 'FROM `availability_blocks` '
            . 'WHERE `venue_id` = :vid '
            . 'AND `block_date` = :d '
            . 'AND ('
            . '  (`start_time` IS NULL OR `end_time` IS NULL) '
            . '  OR (`start_time` <= :end AND `end_time` >= :start)'
            . ') '
            . 'LIMIT 1';

        $stmt = drade_db()->prepare($sql);
        $stmt->execute([
            ':vid'   => $venue_id,
            ':d'     => $date,
            ':end'   => $end,
            ':start' => $start,
        ]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    } catch (Throwable $e) {
        drade_log_error('blocked_slot failed: ' . $e->getMessage());
        return null;
    }
}

/**
 * Find an availability block covering a venue date/slot (range-aware legacy).
 *
 * Delegate kept for compatibility with older callers; implementations route to
 * drade_blocked_slot() (slot granularity).
 *
 * @return array<string,mixed>|null
 */
function drade_venue_block_on_date(int $venue_id, string $date): ?array
{
    try {
        $stmt = drade_db()->prepare(
            'SELECT `id`, `venue_id`, `block_date`, `start_time`, `end_time`, `reason`'
            . ' FROM `availability_blocks` WHERE `venue_id` = :vid AND `block_date` = :d LIMIT 1'
        );
        $stmt->execute([':vid' => $venue_id, ':d' => $date]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    } catch (Throwable $e) {
        drade_log_error('venue_block_on_date failed: ' . $e->getMessage());
        return null;
    }
}

/**
 * Derive a slot state: 'blocked'|'booked'|'held'|'requested'|'available'.
 *
 * Read-only; delegates day semantics to the range engine for correctness.
 */
function drade_slot_state(int $venue_id, string $date, string $start, string $end): string
{
    try {
        if (drade_blocked_slot($venue_id, $date, $start, $end) !== null) {
            return 'blocked';
        }
    } catch (Throwable $e) {
        drade_log_error('slot_state blocked check: ' . $e->getMessage());
    }

    try {
        $baseParams = [
            ':vid'   => $venue_id,
            ':d'     => $date,
            ':end'   => $end,
            ':start' => $start,
        ];
        if (drade_run_overlap_query(" AND `status` = 'paid'", $baseParams, null) !== null) {
            return 'booked';
        }
        $held = " AND `status` = 'confirmed'"
            . " AND (`hold_expires_at` IS NULL OR `hold_expires_at` > NOW())";
        if (drade_run_overlap_query($held, $baseParams, null) !== null) {
            return 'held';
        }
        $requested = " AND `status` IN ('new','reviewing')";
        if (drade_run_overlap_query($requested, $baseParams, null) !== null) {
            return 'requested';
        }
    } catch (Throwable $e) {
        drade_log_error('slot_state failed: ' . $e->getMessage());
    }

    return 'available';
}

/**
 * Legacy: find a consuming booking for "$venue on $date" (day granularity).
 *
 * Preserved for pay-return.php. Excludes bookings by reference. Returns [] on
 * no conflict or on error (legacy contract; the range engine in the webhook
 * is the authoritative gate, so this legacy helper must not throw).
 *
 * @return array<string,mixed>
 */
function drade_day_consuming_conflict(int $venueId, string $date, int $guests, string $excludeRef): array
{
    $venue = null;
    try {
        $stmt = drade_db()->prepare(
            'SELECT `id`, `key`, `capacity` FROM `venues` WHERE `id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $venueId]);
        $venue = $stmt->fetch();
    } catch (Throwable $e) {
        drade_log_error('day_consuming_conflict venue lookup failed: ' . $e->getMessage());
        return [];
    }

    if ($venue === false || !is_array($venue)) {
        return [];
    }

    $result = drade_range_availability(
        [
            'id'       => $venueId,
            'key'      => (string) ($venue['key'] ?? ''),
            'capacity' => $venue['capacity'] ?? null,
        ],
        $date,
        $date,
        $guests,
        DRADE_FULL_DAY_START,
        DRADE_FULL_DAY_END,
        $excludeRef,
        false
    );

    if ($result['available']) {
        return [];
    }
    if ($result['reason'] === 'availability_unavailable') {
        return ['error' => 'availability query failed'];
    }
    if ($result['reason'] === 'seats') {
        return ['reference' => 'seat-conflict', 'conflict_date' => $result['conflict_date']];
    }
    if ($result['reason'] === 'blocked') {
        // A staff block on a paid-flip recheck is not a "conflict" for the
        // legacy contract (blocks are not bookings); treat as no conflict.
        return [];
    }

    return ['reference' => (string) ($result['conflict_date'] ?? ''), 'conflict_date' => $result['conflict_date']];
}

/**
 * Payment-time range conflict check, excluding THIS booking's own id.
 *
 * Re-checks every inclusive date the booking spans against all OTHER consuming
 * bookings and blocks. Used by the webhook under FOR UPDATE so a late or
 * conflicting payment is never forced to paid.
 *
 * @return array{
 *   ok:bool,
 *   conflict:array<string,mixed>|null,
 *   reason:?string,
 *   error:?string
 * }
 */
function drade_range_payment_conflict(int $venueId, string $start, ?string $end, int $guests, int $bookingId): array
{
    $venue = null;
    try {
        $stmt = drade_db()->prepare(
            'SELECT `id`, `key`, `capacity` FROM `venues` WHERE `id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $venueId]);
        $venue = $stmt->fetch();
    } catch (Throwable $e) {
        drade_log_error('payment_conflict venue lookup failed: ' . $e->getMessage());
        return ['ok' => false, 'conflict' => null, 'reason' => null, 'error' => 'venue lookup failed'];
    }

    if ($venue === false || !is_array($venue)) {
        return ['ok' => false, 'conflict' => null, 'reason' => null, 'error' => 'venue missing'];
    }

    $venueArr = [
        'id'       => $venueId,
        'key'      => (string) ($venue['key'] ?? ''),
        'capacity' => $venue['capacity'] ?? null,
    ];

    $excludeRef = '';
    try {
        $r = drade_db()->prepare('SELECT `reference` FROM `bookings` WHERE `id` = :id LIMIT 1');
        $r->execute([':id' => $bookingId]);
        $ref = $r->fetchColumn();
        if (is_string($ref)) {
            $excludeRef = $ref;
        }
    } catch (Throwable $e) {
        drade_log_error('payment_conflict ref lookup failed: ' . $e->getMessage());
    }

    $result = drade_range_availability(
        $venueArr,
        $start,
        $end,
        $guests,
        DRADE_FULL_DAY_START,
        DRADE_FULL_DAY_END,
        $excludeRef !== '' ? $excludeRef : null,
        false
    );

    if ($result['reason'] === 'availability_unavailable' || $result['reason'] === 'invalid_range') {
        return ['ok' => false, 'conflict' => null, 'reason' => $result['reason'], 'error' => 'availability check failed'];
    }

    if ($result['available']) {
        return ['ok' => true, 'conflict' => null, 'reason' => null, 'error' => null];
    }

    return [
        'ok'       => false,
        'conflict' => [
            'reason'        => $result['reason'],
            'conflict_date' => $result['conflict_date'],
            'state'         => $result['state'],
        ],
        'reason'   => $result['reason'],
        'error'    => null,
    ];
}

/**
 * Statuses a verified payment may transition FROM to become paid.
 *
 * Cancelled/refunded/declined (and any unknown state) are intentionally absent:
 * they must never be resurrected to paid. A late success on one of those is a
 * reconciliation event, not a paid flip.
 *
 * @return array<int,string>
 */
function drade_paid_from_statuses(): array
{
    return ['new', 'reviewing', 'confirmed'];
}

/**
 * Authoritative paid transition shared by the webhook and pay-return.
 *
 * Runs the whole protected flip in ONE transaction so both callers behave
 * identically:
 *   beginTransaction -> SELECT booking FOR UPDATE -> SELECT venue FOR UPDATE ->
 *   verified reference/amount/currency must match -> re-run the inclusive-range
 *   payment conflict check -> flip only from an allowed pre-paid state -> commit.
 *
 * The amount/currency come from the caller's VERIFIED gateway data, never from
 * the booking row or the request. Mismatches, conflicts and late success on a
 * cancelled/refunded/declined row are audited + staff-notified and never flips
 * to paid. Callers own the surrounding UX (activity/email) and act on outcome.
 *
 * @param string $reference Booking reference.
 * @param array{amount:int|string,currency:string,reference:string} $verified Verified gateway data.
 * @param string $gateway
 * @return array{
 *   outcome:string,
 *   booking:array<string,mixed>|null,
 *   detail:?string,
 *   expected_amount:?int,
 *   expected_currency:?string,
 *   received_amount:?int,
 *   received_currency:?string,
 *   conflict:array<string,mixed>|null
 * }
 */
function drade_mark_booking_paid(string $reference, array $verified, string $gateway = 'paystack'): array
{
    $receivedAmount   = (int) ($verified['amount'] ?? 0);
    $receivedCurrency = strtoupper((string) ($verified['currency'] ?? ''));
    $verifiedRef      = (string) ($verified['reference'] ?? '');

    $out = [
        'outcome'           => 'error',
        'booking'           => null,
        'detail'            => null,
        'expected_amount'   => null,
        'expected_currency' => null,
        'received_amount'   => $receivedAmount,
        'received_currency' => $receivedCurrency,
        'conflict'          => null,
    ];

    $pdo = drade_db();
    $pdo->beginTransaction();

    try {
        // Lock the booking row (authoritative paid flip is serialised with
        // create-booking and the other payment path).
        $stmt = $pdo->prepare(
            'SELECT id, reference, status, amount_kobo, currency, customer_email,
                    customer_name, venue_id, booking_date, booking_end_date,
                    start_time, end_time, guests, package_label, customer_phone, purpose, notes,
                    payment_verified_at, hold_expires_at
             FROM bookings WHERE reference = :reference LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([':reference' => $reference]);
        $booking = $stmt->fetch();

        if (!$booking) {
            $pdo->rollBack();
            $out['outcome'] = 'not_found';
            return $out;
        }
        $out['booking'] = $booking;

        $venueLock = $pdo->prepare('SELECT name, `key` FROM venues WHERE id = :id FOR UPDATE');
        $venueLock->execute([':id' => (int) $booking['venue_id']]);
        $venue = $venueLock->fetch();

        $expectedAmount   = (int) $booking['amount_kobo'];
        $expectedCurrency = strtoupper((string) $booking['currency']);
        $out['expected_amount']   = $expectedAmount;
        $out['expected_currency'] = $expectedCurrency;

        // Authoritative check: verified reference/amount/currency must match the
        // booking exactly. Both amounts are integer kobo; currency is NGN only.
        if ($verifiedRef !== $reference
            || $receivedCurrency !== 'NGN'
            || $expectedCurrency !== 'NGN'
            || $receivedAmount !== $expectedAmount
        ) {
            $pdo->rollBack();
            $detail = 'reference=' . $reference
                . ' booking=' . (int) $booking['id']
                . ' expected=' . drade_money_display($expectedAmount, $expectedCurrency)
                . ' ' . $expectedCurrency
                . ' received=' . drade_money_display($receivedAmount, $receivedCurrency)
                . ' ' . $receivedCurrency;
            $out['outcome'] = 'mismatch';
            $out['detail']  = $detail;
            drade_log_error('payment amount/currency mismatch (' . $detail . ')');
            drade_audit('payment_mismatch', 'booking', (int) $booking['id'], $detail);
            drade_notify(
                'payment_mismatch',
                'Payment amount mismatch needs reconciliation',
                $detail,
                (int) $booking['id']
            );
            return $out;
        }

        // Re-check the WHOLE inclusive range excluding this booking, under the
        // venue + booking lock. A late/conflicting payment must not auto-flip.
        $rangeEnd = isset($booking['booking_end_date'])
            && $booking['booking_end_date'] !== null
            && $booking['booking_end_date'] !== ''
            ? (string) $booking['booking_end_date']
            : null;

        $conflict = drade_range_payment_conflict(
            (int) $booking['venue_id'],
            (string) $booking['booking_date'],
            $rangeEnd,
            (int) $booking['guests'],
            (int) $booking['id']
        );
        $out['conflict'] = $conflict;

        if (empty($conflict['ok'])) {
            $pdo->rollBack();
            $detail = !empty($conflict['error'])
                ? 'range-state check failed: ' . (string) $conflict['error']
                : 'range conflict on ' . (string) ($conflict['conflict']['conflict_date'] ?? '?')
                    . ' (' . (string) ($conflict['reason'] ?? 'seats') . ')';
            $out['outcome'] = 'conflict';
            $out['detail']  = $detail;
            drade_log_error('paid-flip blocked for ' . $reference . ' (' . $detail . ')');
            drade_audit('payment_verified', 'booking', (int) $booking['id'], 'NOT flipped: ' . $detail);
            drade_notify(
                'payment_conflict',
                'Payment could not be applied (range conflict)',
                $reference . ': ' . $detail,
                (int) $booking['id']
            );
            return $out;
        }

        $status = (string) $booking['status'];

        // Idempotent replay: the flip already happened (often via the webhook).
        if ($status === 'paid' && $booking['payment_verified_at'] !== null) {
            $pdo->commit();
            $out['outcome'] = 'already_paid';
            return $out;
        }

        // Only legitimate pre-paid states may flip. Never resurrect
        // cancelled/refunded/declined: audit + notify as a reconciliation event.
        if (!in_array($status, drade_paid_from_statuses(), true)) {
            $pdo->rollBack();
            $detail = 'late success for status ' . $status
                . ' (booking=' . (int) $booking['id'] . ' reference=' . $reference . ')';
            $out['outcome'] = 'invalid_state';
            $out['detail']  = $detail;
            drade_log_error('paid-flip refused for ' . $reference . ': ' . $detail);
            drade_audit('payment_reconciliation', 'booking', (int) $booking['id'], $detail);
            drade_notify(
                'payment_reconciliation',
                'Late payment needs reconciliation',
                $detail,
                (int) $booking['id']
            );
            return $out;
        }

        $upd = $pdo->prepare(
            "UPDATE bookings
             SET status = :status,
                 gateway = :gateway,
                 gateway_ref = :gateway_ref,
                 payment_verified_at = NOW(),
                 hold_expires_at = NULL
             WHERE id = :id
               AND payment_verified_at IS NULL
               AND status IN ('new','reviewing','confirmed')"
        );
        $upd->execute([
            ':status'      => 'paid',
            ':gateway'     => $gateway,
            ':gateway_ref' => $reference,
            ':id'          => (int) $booking['id'],
        ]);

        if ($upd->rowCount() !== 1) {
            $pdo->rollBack();
            $out['outcome'] = 'error';
            $out['detail']  = 'guarded update affected no row';
            return $out;
        }

        $pdo->commit();

        $booking['venue_name'] = (string) ($venue['name'] ?? '');
        $booking['venue_key'] = (string) ($venue['key'] ?? '');
        $out['outcome'] = 'paid';
        $out['booking'] = $booking;
        return $out;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        drade_log_error('mark_booking_paid failed for ' . $reference . ': ' . $e->getMessage());
        $out['outcome'] = 'error';
        $out['detail']  = 'processing error';
        return $out;
    }
}

/**
 * Day-level bookability for a venue (kept stable; delegates to the range engine
 * for a single day, so legacy callers get identical seat/exclusive semantics).
 *
 * @return array{state:string,seats_total:?int,seats_left:?int,hold_expires_at:?string}
 */
function drade_venue_day_state(int $venueId, string $date): array
{
    $result = [
        'state'           => 'open',
        'seats_total'     => null,
        'seats_left'      => null,
        'hold_expires_at' => null,
    ];

    $venue = null;
    try {
        $stmt = drade_db()->prepare(
            'SELECT `id`, `key`, `capacity` FROM `venues` WHERE `id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $venueId]);
        $venue = $stmt->fetch();
    } catch (Throwable $e) {
        drade_log_error('venue_day_state venue lookup failed: ' . $e->getMessage());
        return $result;
    }

    if ($venue === false || !is_array($venue)) {
        return $result;
    }

    $venueArr = [
        'id'       => $venueId,
        'key'      => (string) ($venue['key'] ?? ''),
        'capacity' => $venue['capacity'] ?? null,
    ];
    $seatBased = strtolower($venueArr['key']) === 'workspace';

    try {
        // Full-day slots: seat-based counts guests ignoring times; exclusive
        // preempts on any block or booking.
        $res = drade_range_availability(
            $venueArr,
            $date,
            $date,
            0,
            DRADE_FULL_DAY_START,
            DRADE_FULL_DAY_END,
            null,
            false
        );
    } catch (Throwable $e) {
        drade_log_error('venue_day_state failed: ' . $e->getMessage());
        return $result;
    }

    if ($res['reason'] === 'availability_unavailable') {
        return $result;
    }

    if ($seatBased) {
        $result['seats_total'] = $res['seats_total'] !== null ? $res['seats_total'] : DRADE_DEFAULT_WORKSPACE_SEATS;
        // guests=0 was requested, so seats_left already equals seats_total
        // minus the seats consumed that day (never below 0).
        $result['seats_left'] = max(0, (int) ($res['seats_left'] ?? $result['seats_total']));
        if ($res['reason'] === 'blocked') {
            $result['state'] = 'blocked';
        } elseif ($result['seats_left'] <= 0) {
            $result['state'] = 'booked';
        } else {
            $result['state'] = 'open';
        }
        return $result;
    }

    if ($res['reason'] === 'blocked') {
        $result['state'] = 'blocked';
    } elseif ($res['reason'] === 'booked') {
        $result['state'] = ($res['state'] === 'held') ? 'held' : 'booked';
    } else {
        $result['state'] = 'open';
    }

    return $result;
}

/**
 * Server-side price for the venue's daily rate (kept stable).
 *
 * Legacy single-day amount: workspace is per-seat, every other key is flat.
 * Range/package pricing must go through drade_quote() instead.
 */
function drade_venue_amount_kobo(array $venue, int $guests): int
{
    try {
        $price = (int) ($venue['price_kobo'] ?? 0);
        if ($price <= 0) {
            return 0;
        }

        if (strtolower((string) ($venue['key'] ?? '')) === 'workspace') {
            return $price * max(0, $guests);
        }

        return $price;
    } catch (Throwable $e) {
        drade_log_error('venue_amount_kobo failed: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Load every rate for a venue (all states), keyed for lookups.
 *
 * @return array<int,array<string,mixed>>
 */
function drade_venue_rates(int $venueId): array
{
    $stmt = drade_db()->prepare(
        'SELECT `id`, `venue_id`, `label`, `price_kobo`, `unit`, `package_key`,'
        . ' `duration_days`, `billing_basis`, `bookable`, `active`'
        . ' FROM `rates` WHERE `venue_id` = :id ORDER BY `price_kobo` ASC, `id` ASC'
    );
    $stmt->execute([':id' => $venueId]);
    $rows = $stmt->fetchAll();

    return is_array($rows) ? $rows : [];
}

/**
 * A rate is "complete" (bookable package) when every field needed to price and
 * render it is present:
 *   - belongs to this venue, active, bookable
 *   - package_key set, duration_days 1..180, billing_basis in
 *       ('per_seat','flat'), price_kobo > 0, non-empty label
 */
function drade_rate_is_complete(?array $rate, int $venueId): bool
{
    if (!is_array($rate) || $rate === []) {
        return false;
    }
    if ((int) ($rate['venue_id'] ?? 0) !== $venueId) {
        return false;
    }
    if ((int) ($rate['bookable'] ?? 0) !== 1 || (int) ($rate['active'] ?? 0) !== 1) {
        return false;
    }

    $key   = trim((string) ($rate['package_key'] ?? ''));
    $days  = isset($rate['duration_days']) && $rate['duration_days'] !== null ? (int) $rate['duration_days'] : 0;
    $basis = (string) ($rate['billing_basis'] ?? '');
    $price = (int) ($rate['price_kobo'] ?? 0);
    $label = trim((string) ($rate['label'] ?? ''));

    if ($key === '' || $label === '') {
        return false;
    }
    if ($days < 1 || $days > DRADE_MAX_RANGE_DAYS) {
        return false;
    }
    if (!in_array($basis, ['per_seat', 'flat'], true)) {
        return false;
    }
    if ($price <= 0) {
        return false;
    }

    return true;
}

/**
 * Find one active, bookable, complete rate by id or package_key for a venue.
 *
 * @param int|string|null $rateId Rate id (int) or package_key (string).
 * @return array<string,mixed>|null
 */
function drade_find_bookable_rate(int $venueId, $rateId): ?array
{
    if ($rateId === null) {
        return null;
    }

    $rates = drade_venue_rates($venueId);
    foreach ($rates as $rate) {
        if (!drade_rate_is_complete($rate, $venueId)) {
            continue;
        }
        if (is_int($rateId) || ctype_digit((string) $rateId)) {
            if ((int) $rate['id'] === (int) $rateId) {
                return $rate;
            }
        } else {
            if ((string) $rate['package_key'] === (string) $rateId) {
                return $rate;
            }
        }
    }

    return null;
}

/**
 * List the selectable (active, bookable, complete) rates for a venue.
 *
 * @return array<int,array<string,mixed>>
 */
function drade_bookable_rates(int $venueId): array
{
    $out = [];
    foreach (drade_venue_rates($venueId) as $rate) {
        if (drade_rate_is_complete($rate, $venueId)) {
            $out[] = $rate;
        }
    }

    return $out;
}

/**
 * Authoritative quote for a venue range (or package).
 *
 * Server-authoritative: the client supplies only venue, dates, rate id/key and
 * guests. Detail (duration, basis, per-unit price, end date) comes from the
 * rate row or the requested range. Never trusts client totals.
 *
 * @param array<string,mixed> $venue
 * @param string      $startDate First day (inclusive).
 * @param string|null $endDate   Last day (inclusive); null with a rate derives
 *                               from the package duration.
 * @param int         $guests    Seats/headcount.
 * @param int|string|null $rateId  Rate id, or package_key, or null for daily.
 * @param string      $startTime Slot start (legacy). Ignored for full-day.
 * @param string      $endTime   Slot end (legacy).
 * @param string|null $excludeRef Booking to exclude when availability-checking.
 * @return array<string,mixed> Quote payload or ['ok'=>false,'error'=>..., 'code'=>...].
 */
function drade_quote(
    array $venue,
    string $startDate,
    ?string $endDate = null,
    int $guests = 1,
    $rateId = null,
    string $startTime = DRADE_FULL_DAY_START,
    string $endTime = DRADE_FULL_DAY_END,
    ?string $excludeRef = null
): array {
    $venueId  = (int) ($venue['id'] ?? 0);
    $venueKey = strtolower((string) ($venue['key'] ?? ''));
    if ($venueId <= 0 || $venueKey === '') {
        return ['ok' => false, 'code' => 'invalid_venue', 'error' => 'Unknown venue.'];
    }

    $guests = max(0, $guests);

    $range = drade_inclusive_range($startDate, $endDate);
    if ($range === null) {
        return ['ok' => false, 'code' => 'invalid_range', 'error' => 'Choose a valid start and end date.'];
    }
    if ($range['days'] > DRADE_MAX_RANGE_DAYS) {
        return ['ok' => false, 'code' => 'range_too_long', 'error' => 'A booking can span at most ' . DRADE_MAX_RANGE_DAYS . ' days.'];
    }

    $seatBased = $venueKey === 'workspace';
    $capacity  = isset($venue['capacity']) && $venue['capacity'] !== null ? (int) $venue['capacity'] : 0;
    $seats     = $capacity > 0 ? $capacity : DRADE_DEFAULT_WORKSPACE_SEATS;

    if ($seatBased && ($guests < 1 || $guests > $seats)) {
        return ['ok' => false, 'code' => 'guests', 'error' => 'Seats must be between 1 and ' . $seats . '.'];
    }
    if (!$seatBased && $guests < 1) {
        return ['ok' => false, 'code' => 'guests', 'error' => 'Number of guests must be at least 1.'];
    }

    // ---- Resolve rate (package) vs daily -----------------------------------
    $rate      = null;
    $rateGiven = ($rateId !== null && !(is_string($rateId) && trim($rateId) === ''));
    if ($rateGiven) {
        $rate = drade_find_bookable_rate($venueId, is_string($rateId) ? trim($rateId) : (int) $rateId);
        if ($rate === null) {
            return ['ok' => false, 'code' => 'rate', 'error' => 'That package is not available for this space.'];
        }
    }

    $startFromRate = $range['start'];
    $endFromRate   = $range['end'];
    $days          = $range['days'];

    if ($rate !== null) {
        $pkgDays = (int) $rate['duration_days'];
        $expectedEnd = (new DateTimeImmutable($range['start']))->modify('+' . ($pkgDays - 1) . ' day')->format('Y-m-d');
        // End date is derived from the package duration; a mismatched supplied
        // end date is overridden so the snapshot is consistent.
        $endFromRate = $expectedEnd;
        $days        = $pkgDays;
        if ($days > DRADE_MAX_RANGE_DAYS) {
            return ['ok' => false, 'code' => 'range_too_long', 'error' => 'A booking can span at most ' . DRADE_MAX_RANGE_DAYS . ' days.'];
        }
    }

    // ---- Server price ------------------------------------------------------
    $dailyPrice = (int) ($venue['price_kobo'] ?? 0);
    $packagePrice = 0;
    $packageTotal = 0;
    $seatsUnit    = $seatBased ? $guests : 1;

    if ($rate !== null) {
        $packagePrice = (int) $rate['price_kobo'];
        $packageTotal = ((string) $rate['billing_basis'] === 'per_seat') ? $packagePrice * $guests : $packagePrice;
        $nightlyTotal = $dailyPrice * $days * ($seatBased ? $guests : 1);
        $basis        = (string) $rate['billing_basis'];
        $packageKey   = (string) $rate['package_key'];
        $packageLabel = (string) $rate['label'];
    } else {
        $nightlyTotal = $dailyPrice * $days * ($seatBased ? $guests : 1);
        $packageTotal = $nightlyTotal;
        $basis        = $seatBased ? 'per_seat_day' : 'flat_day';
        $packageKey   = null;
        $packageLabel = null;
    }

    if ($nightlyTotal <= 0 || $packageTotal <= 0) {
        return ['ok' => false, 'code' => 'pricing', 'error' => 'Pricing for this space is not set yet.'];
    }

    // ---- Availability ------------------------------------------------------
    $availability = drade_range_availability(
        $venue,
        $startFromRate,
        $endFromRate,
        $guests,
        $startTime,
        $endTime,
        $excludeRef,
        false
    );
    if ($availability['reason'] === 'availability_unavailable') {
        return ['ok' => false, 'code' => 'unavailable', 'error' => 'Availability could not be checked. Please try again shortly.'];
    }
    if ($availability['reason'] === 'invalid_range' || $availability['reason'] === 'range_too_long') {
        return ['ok' => false, 'code' => $availability['reason'], 'error' => 'That date range is not valid.'];
    }

    $dates = drade_range_days($startFromRate, $endFromRate) ?? [];

    // Full-day times are always returned for exclusive venues; packages are
    // full-day spans regardless of venue.
    $fullDay = ($rate !== null) || !$seatBased;

    return [
        'ok'                 => true,
        'venue_id'           => $venueId,
        'venue_key'          => $venueKey,
        'start_date'         => $startFromRate,
        'end_date'           => $endFromRate,
        'days'               => $days,
        'dates'              => $dates,
        'guests'             => $guests,
        'seats'              => $seatBased ? $guests : 1,
        'seats_total'        => $seatBased ? $seats : null,
        'rate_id'            => $rate !== null ? (int) $rate['id'] : null,
        'rate_key'           => $packageKey,
        'rate_label'         => $packageLabel,
        'duration_days'      => $days,
        'billing_basis'      => $basis,
        'package_key'        => $packageKey,
        'package_label'      => $packageLabel,
        'package_days'       => $rate !== null ? $days : null,
        'package_price_kobo' => $rate !== null ? $packagePrice : null,
        'daily_price_kobo'   => $dailyPrice,
        'nightly_total_kobo' => $nightlyTotal,
        'total_kobo'         => $packageTotal,
        'currency'           => 'NGN',
        'savings_kobo'       => $rate !== null ? max(0, $nightlyTotal - $packageTotal) : 0,
        'full_day'           => $fullDay,
        'start_time'         => $fullDay ? DRADE_FULL_DAY_START : $startTime,
        'end_time'           => $fullDay ? DRADE_FULL_DAY_END : $endTime,
        'available'          => $availability['available'],
        'reason'             => $availability['reason'],
        'state'              => $availability['state'],
        'conflict_date'      => $availability['conflict_date'],
        'seats_left'         => $availability['seats_left'],
        'seats_min_left'     => $availability['seats_min_left'],
    ];
}

function drade_valid_date(string $date): bool
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if ($dt === false || $dt->format('Y-m-d') !== $date) {
        return false;
    }

    $today = new DateTimeImmutable('today');
    return $dt >= $today;
}

/**
 * Validate a 24-hour HH:MM time string.
 */
function drade_valid_time(string $time): bool
{
    $dt = DateTimeImmutable::createFromFormat('!H:i', $time);
    if ($dt === false) {
        return false;
    }

    return $dt->format('H:i') === $time;
}

/**
 * Compare two HH:MM times; true when $a is strictly earlier than $b.
 */
function drade_time_lt(string $a, string $b): bool
{
    $ta = DateTimeImmutable::createFromFormat('!H:i', $a);
    $tb = DateTimeImmutable::createFromFormat('!H:i', $b);
    if ($ta === false || $tb === false) {
        return false;
    }

    return $ta < $tb;
}

/**
 * Trim, strip control characters, and truncate user-supplied text.
 */
function drade_sanitize_text(?string $s, int $max): string
{
    if ($s === null) {
        return '';
    }

    // Drop C0/C1 control characters except tab/newline/carriage return.
    $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
    if (!is_string($clean)) {
        $clean = $s;
    }

    $clean = trim($clean);

    if ($max > 0 && mb_strlen($clean, 'UTF-8') > $max) {
        $clean = mb_substr($clean, 0, $max, 'UTF-8');
    }

    return $clean;
}
