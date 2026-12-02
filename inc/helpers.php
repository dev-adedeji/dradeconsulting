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
 * Find a confirmed/paid booking whose time range overlaps the requested slot.
 *
 * Overlap is inclusive of boundaries: a slot ending exactly when another starts
 * still counts as a conflict, matching the half-open-vs-closed decision to keep
 * the venue free at touching edges conservative. Optionally excludes a booking
 * by its reference (used when re-checking an existing request).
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
    $sql = 'SELECT `id`, `reference`, `venue_id`, `booking_date`, `start_time`, `end_time`, `status` '
        . 'FROM `bookings` '
        . 'WHERE `venue_id` = :vid '
        . "AND `booking_date` = :d "
        . "AND `status` IN ('confirmed','paid') "
        . 'AND `start_time` <= :end '
        . 'AND `end_time` >= :start';

    $params = [
        ':vid'   => $venue_id,
        ':d'     => $date,
        ':end'   => $end,
        ':start' => $start,
    ];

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
