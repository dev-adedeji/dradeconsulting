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
 * Find a booking that currently blocks the requested slot (paid, or held).
 *
 * Overlap is inclusive of boundaries: a slot ending exactly when another starts
 * still counts as a conflict, matching the half-open-vs-closed decision to keep
 * the venue free at touching edges conservative. Optionally excludes a booking
 * by its reference (used when re-checking an existing request).
 *
 * Blocking predicate (spec §1.2): paid is permanent; confirmed blocks only
 * while its hold window has not expired (NULL hold = legacy row, still held).
 *
 * @return array<string,mixed>|null The conflicting booking row, if any.
 */
function drade_overlapping_booking(
    int $venue_id,
    string $date,
    string $start,
    string $end,
    ?string $excludeRef = null
): ?array {
    $params = [
        ':vid'   => $venue_id,
        ':d'     => $date,
        ':end'   => $end,
        ':start' => $start,
    ];

    // New hold-aware predicate; column may be absent before migration 003.
    $blocking = " AND ( `status` = 'paid' "
        . "OR (`status` = 'confirmed' AND (`hold_expires_at` IS NULL OR `hold_expires_at` > NOW())) )";

    try {
        $row = drade_run_overlap_query($blocking, $params, $excludeRef);
    } catch (Throwable $e) {
        // Missing hold_expires_at column yet: fall back to legacy blocking.
        drade_log_error('overlap query fallback: ' . $e->getMessage());
        $legacy = " AND `status` IN ('confirmed','paid')";
        $row = drade_run_overlap_query($legacy, $params, $excludeRef);
    }

    return $row;
}

/**
 * Internal: run the overlap SELECT with a caller-supplied blocking predicate.
 *
 * Kept private to helpers.php by convention (drade_ prefix, docblock note).
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>|null
 */
function drade_run_overlap_query(string $blocking, array $params, ?string $excludeRef): ?array
{
    $sql = 'SELECT `id`, `reference`, `venue_id`, `booking_date`, `start_time`, `end_time`, `status` '
        . 'FROM `bookings` '
        . 'WHERE `venue_id` = :vid '
        . "AND `booking_date` = :d "
        . $blocking
        . ' AND `start_time` <= :end '
        . 'AND `end_time` >= :start';

    if ($excludeRef !== null && $excludeRef !== '') {
        $sql .= ' AND `reference` <> :ref';
        $params[':ref'] = $excludeRef;
    }

    $sql .= ' LIMIT 1';

    $stmt = drade_db()->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch();

    return $row === false ? null : $row;
}

/**
 * Find another consuming booking for a venue day, ignoring times, excluding $excludeRef.
 *
 * Used at payment verification to catch a second payment for the same day. A
 * workspace booking is only a conflict when the other seats leave not enough
 * for this many guests; whole-day venues conflict on any other booking. A query
 * failure returns the error so callers can fail safe (not flip to paid).
 *
 * @return array<string,mixed> The conflicting booking, [] when none, or an array
 *                             with an 'error' key if the query failed.
 */
function drade_day_consuming_conflict(int $venueId, string $date, int $guests, string $excludeRef): array
{
    try {
        // Seat tally is the only workspace special case; hall/outdoor are whole-day.
        $vStmt = drade_db()->prepare('SELECT `key`, `capacity` FROM `venues` WHERE `id` = :id LIMIT 1');
        $vStmt->execute([':id' => $venueId]);
        $vRow     = $vStmt->fetch();
        $venueKey = ($vRow === false) ? '' : (string) ($vRow['key'] ?? '');
        $capacity = ($vRow === false || $vRow['capacity'] === null) ? null : (int) $vRow['capacity'];
        $seatBased = $venueKey === 'workspace';

        // Same blocking rule as drade_venue_day_state: paid, or confirmed with live hold.
        $blocking = " AND ( `status` = 'paid' "
            . "OR (`status` = 'confirmed' AND (`hold_expires_at` IS NULL OR `hold_expires_at` > NOW())) )";

        if ($seatBased) {
            $sql = 'SELECT SUM(`guests`) AS `other_guests` FROM `bookings`'
                . ' WHERE `venue_id` = :vid AND `booking_date` = :d' . $blocking
                . ' AND `reference` <> :ref';
            $stmt = drade_db()->prepare($sql);
            $stmt->execute([':vid' => $venueId, ':d' => $date, ':ref' => $excludeRef]);
            $other = (int) $stmt->fetchColumn();

            $seats = ($capacity !== null && $capacity > 0) ? $capacity : 20;
            if ($other + max(0, $guests) > $seats) {
                return ['reference' => 'seat-conflict', 'other_guests' => $other, 'seats_total' => $seats];
            }
            return [];
        }

        // Whole-day exclusive: any other paid/held booking takes the whole day.
        $sql = 'SELECT `id`, `reference`, `status` FROM `bookings`'
            . ' WHERE `venue_id` = :vid AND `booking_date` = :d' . $blocking
            . ' AND `reference` <> :ref LIMIT 1';
        $stmt = drade_db()->prepare($sql);
        $stmt->execute([':vid' => $venueId, ':d' => $date, ':ref' => $excludeRef]);
        $row = $stmt->fetch();

        return $row === false ? [] : $row;
    } catch (Throwable $e) {
        // Fail safe: callers must treat a query error as "cannot verify yet".
        drade_log_error('day_consuming_conflict query failed: ' . $e->getMessage());
        return ['error' => $e->getMessage()];
    }
}

/**
 * Derive the slot state: 'blocked'|'booked'|'held'|'requested'|'available'.
 *
 * Precedence (spec §1.1): blocked > booked > held > requested > available.
 * Reads only; degrades gracefully when migration 003 has not been applied yet
 * (missing hold_expires_at column or admin tables treated as no-match).
 */
function drade_slot_state(int $venue_id, string $date, string $start, string $end): string
{
    // Blocked wins outright: a staff availability block covers the slot.
    try {
        if (drade_blocked_slot($venue_id, $date, $start, $end) !== null) {
            return 'blocked';
        }
    } catch (Throwable $e) {
        drade_log_error('slot_state blocked check: ' . $e->getMessage());
    }

    $baseParams = [
        ':vid'   => $venue_id,
        ':d'     => $date,
        ':end'   => $end,
        ':start' => $start,
    ];

    // Booked: any overlapping paid booking (permanent).
    try {
        $paid = " AND `status` = 'paid'";
        if (drade_run_overlap_query($paid, $baseParams, null) !== null) {
            return 'booked';
        }
    } catch (Throwable $e) {
        drade_log_error('slot_state booked check: ' . $e->getMessage());
    }

    // Held: an overlapping confirmed booking whose hold has not expired.
    try {
        $held = " AND `status` = 'confirmed'"
            . " AND (`hold_expires_at` IS NULL OR `hold_expires_at` > NOW())";
        if (drade_run_overlap_query($held, $baseParams, null) !== null) {
            return 'held';
        }
    } catch (Throwable $e) {
        // Column absent before 003: fall back to legacy confirmed blocking.
        drade_log_error('slot_state held fallback: ' . $e->getMessage());
        try {
            $legacy = " AND `status` IN ('confirmed','paid')";
            if (drade_run_overlap_query($legacy, $baseParams, null) !== null) {
                return 'held';
            }
        } catch (Throwable $e2) {
            drade_log_error('slot_state held legacy: ' . $e2->getMessage());
        }
    }

    // Requested: a soft enquiry (new/reviewing) covers the slot; never blocks.
    try {
        $requested = " AND `status` IN ('new','reviewing')";
        if (drade_run_overlap_query($requested, $baseParams, null) !== null) {
            return 'requested';
        }
    } catch (Throwable $e) {
        drade_log_error('slot_state requested check: ' . $e->getMessage());
    }

    return 'available';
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
 * Find an availability block covering the requested slot for a venue/date.
 *
 * A block with NULL start_time OR NULL end_time covers the whole day. A block
 * with both times set conflicts only when its range overlaps the request
 * (inclusive boundaries).
 *
 * @return array<string,mixed>|null The matching block row, if any.
 */
function drade_blocked_slot(int $venue_id, string $date, string $start, string $end): ?array
{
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
}

/**
 * Day-level bookability for a venue, keyed off the stable venue `key`.
 *
 * The workspace is seat-based: seats_total = capacity (default 20), seats_left
 * = capacity minus consumed, and state is 'booked' only when seats run out.
 * Hall and outdoor are exclusive whole-day: any consuming booking closes the
 * whole day, and capacity is never treated as seats.
 *
 * Consuming = paid, or confirmed with a live hold (hold_expires_at NULL or in
 * the future). new/reviewing consume nothing. Precedence is
 * blocked > booked > held > open, where 'held' means the day is only taken by
 * confirmed bookings with live holds and no paid one. A whole-day
 * availability_blocks row (NULL start/end) makes the day 'blocked'.
 *
 * Defensive: any database error is logged and the day falls back to 'open'.
 *
 * @return array{state:string,seats_total:?int,seats_left:?int,hold_expires_at:?string}
 *   state: 'blocked' | 'booked' | 'held' | 'open'
 *   seats_total/left: only for the seat-based workspace, else null
 *   hold_expires_at: earliest live hold limit (whole-day held days only)
 */
function drade_venue_day_state(int $venueId, string $date): array
{
    $result = [
        'state'           => 'open',
        'seats_total'     => null,
        'seats_left'      => null,
        'hold_expires_at' => null,
    ];

    try {
        $pdo = drade_db();

        // Seat-based is decided by the venue key, not by capacity being set.
        $vStmt = $pdo->prepare('SELECT `key`, `capacity` FROM `venues` WHERE `id` = :id LIMIT 1');
        $vStmt->execute([':id' => $venueId]);
        $vRow     = $vStmt->fetch();
        $venueKey = ($vRow === false) ? '' : (string) ($vRow['key'] ?? '');
        $capacity = ($vRow === false || $vRow['capacity'] === null)
            ? null : (int) $vRow['capacity'];
        $seatBased = $venueKey === 'workspace';

        // Whole-day staff block wins outright, even when seats remain.
        $bStmt = $pdo->prepare(
            'SELECT 1 FROM `availability_blocks`'
            . ' WHERE `venue_id` = :vid AND `block_date` = :d'
            . ' AND (`start_time` IS NULL OR `end_time` IS NULL) LIMIT 1'
        );
        $bStmt->execute([':vid' => $venueId, ':d' => $date]);
        if ($bStmt->fetchColumn() !== false) {
            $result['state'] = 'blocked';
            return $result;
        }

        // Whole-day spaces need paid/held breakdown; seats only need totals.
        $blocking = " AND ( `status` = 'paid' "
            . "OR (`status` = 'confirmed' AND (`hold_expires_at` IS NULL OR `hold_expires_at` > NOW())) )";

        if ($seatBased) {
            // Seat tally for the day, ignoring times (day granularity).
            try {
                $sStmt = $pdo->prepare(
                    'SELECT COALESCE(SUM(`guests`), 0) FROM `bookings`'
                    . ' WHERE `venue_id` = :vid AND `booking_date` = :d' . $blocking
                );
                $sStmt->execute([':vid' => $venueId, ':d' => $date]);
                $consumed = (int) $sStmt->fetchColumn();
            } catch (Throwable $e) {
                // hold_expires_at absent before migration 003: legacy blocking.
                drade_log_error('venue_day_state fallback: ' . $e->getMessage());
                $sStmt = $pdo->prepare(
                    'SELECT COALESCE(SUM(`guests`), 0) FROM `bookings`'
                    . " WHERE `venue_id` = :vid AND `booking_date` = :d"
                    . " AND `status` IN ('confirmed','paid')"
                );
                $sStmt->execute([':vid' => $venueId, ':d' => $date]);
                $consumed = (int) $sStmt->fetchColumn();
            }

            // A missing/zero capacity falls back to the documented 20 seats.
            $seats = ($capacity !== null && $capacity > 0) ? $capacity : 20;
            $left  = $seats - $consumed;
            if ($left < 0) {
                $left = 0;
            }
            $result['seats_total'] = $seats;
            $result['seats_left']  = $left;
            $result['state']       = $left <= 0 ? 'booked' : 'open';
            return $result;
        }

        // Whole-day exclusive: paid dominates, then live holds, then open.
        try {
            $wStmt = $pdo->prepare(
                'SELECT SUM(`status` = \'paid\') AS `paid_count`,'
                . ' SUM(`status` = \'confirmed\') AS `held_count`,'
                . ' MIN(`hold_expires_at`) AS `first_hold` FROM `bookings`'
                . ' WHERE `venue_id` = :vid AND `booking_date` = :d' . $blocking
            );
            $wStmt->execute([':vid' => $venueId, ':d' => $date]);
            $w = $wStmt->fetch();
        } catch (Throwable $e) {
            // Pre-003 rows have no hold column; confirmed still counts as held.
            drade_log_error('venue_day_state whole-day fallback: ' . $e->getMessage());
            $wStmt = $pdo->prepare(
                'SELECT SUM(`status` = \'paid\') AS `paid_count`,'
                . ' SUM(`status` = \'confirmed\') AS `held_count`,'
                . ' NULL AS `first_hold` FROM `bookings`'
                . " WHERE `venue_id` = :vid AND `booking_date` = :d"
                . " AND `status` IN ('confirmed','paid')"
            );
            $wStmt->execute([':vid' => $venueId, ':d' => $date]);
            $w = $wStmt->fetch();
        }

        $paidCount = ($w === false) ? 0 : (int) ($w['paid_count'] ?? 0);
        $heldCount = ($w === false) ? 0 : (int) ($w['held_count'] ?? 0);
        if ($paidCount > 0) {
            $result['state'] = 'booked';
        } elseif ($heldCount === 0) {
            $result['state'] = 'open';
        } else {
            $result['state'] = 'held';
            // Earliest NULL hold = legacy indefinite hold; leave it null then.
            $firstHold = ($w === false) ? null : ($w['first_hold'] ?? null);
            $result['hold_expires_at'] = $firstHold !== null ? (string) $firstHold : null;
        }
    } catch (Throwable $e) {
        drade_log_error('venue_day_state failed: ' . $e->getMessage());
        throw new RuntimeException('Availability could not be checked.', 0, $e);
    }

    return $result;
}

/**
 * Fixed price for a booking, keyed off venue: per-seat for the workspace only,
 * flat for every other space. Unknown key or missing price returns 0.
 */
function drade_venue_amount_kobo(array $venue, int $guests): int
{
    try {
        $price = (int) ($venue['price_kobo'] ?? 0);
        if ($price <= 0) {
            return 0;
        }

        // Per-seat only for the workspace; a hall capacity is not a seat count.
        if ((string) ($venue['key'] ?? '') === 'workspace') {
            return $price * max(0, $guests);
        }

        return $price;
    } catch (Throwable $e) {
        drade_log_error('venue_amount_kobo failed: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Validate an ISO date (YYYY-MM-DD) that is not in the past.
 */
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
