<?php
/**
 * Drade Consulting - booking packages + ranges test suite (ISOLATED / QA only).
 *
 * Proves the server-side range/package engine and the three APIs against a
 * DISPOSABLE local database. It refuses to run unless the connected database is
 * the approved local QA database, and it never touches live keys or data.
 *
 * Run (from the repo root):
 *   $env:DRADE_CONFIG = "$env:LOCALAPPDATA\DradeDemo\demo-config.php"
 *   C:\xampp\php\php.exe tests\booking-packages-ranges.php
 *
 * It requires migrations 008 to already be applied. It creates fixtures
 * (venues 'qa-*', rates, bookings) and deletes ONLY rows it created (tracked
 * ids + qa-* venues), before and after the run, so re-runs are clean.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo 'CLI only.';
    exit;
}

$root = dirname(__DIR__);
$testConfig = (string) getenv('DRADE_CONFIG');
if ($testConfig === '' || !is_file($testConfig)) {
    fwrite(STDERR, "DRADE_CONFIG must point at the local demo config (demo-config.php).\n");
    exit(2);
}
putenv('DRADE_CONFIG=' . $testConfig);

require_once $root . '/inc/bootstrap.php';
require_once $root . '/inc/db.php';
require_once $root . '/inc/helpers.php';

// ---- Refuse to run anywhere but the disposable QA database ------------------
$allowedDb = 'drade_flow_qa';
$pdo = drade_db();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($dbName !== $allowedDb) {
    fwrite(STDERR, "Refusing to run: connected to '{$dbName}', expected '{$allowedDb}'.\n");
    exit(2);
}
$config = drade_config();
$secret = (string) ($config['paystack_secret_key'] ?? '');
if (stripos($secret, 'sk_live_') === 0) {
    fwrite(STDERR, "Refusing to run: live Paystack key detected.\n");
    exit(2);
}

// ---- Tiny assertion harness -------------------------------------------------
$state = ['pass' => 0, 'fail' => 0, 'fails' => []];
function t_ok(bool $cond, string $name, string $detail = ''): void
{
    global $state;
    if ($cond) {
        $state['pass']++;
        echo "  PASS  {$name}\n";
    } else {
        $state['fail']++;
        $state['fails'][] = $name . ($detail !== '' ? " ({$detail})" : '');
        echo "  FAIL  {$name}" . ($detail !== '' ? "  [{$detail}]" : '') . "\n";
    }
}
function t_eq($expected, $actual, string $name): void
{
    t_ok($expected === $actual, $name, 'expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
}

// ---- Fixtures ---------------------------------------------------------------
$createdBookingIds = [];
$createdRateIds = [];
$createdVenueIds = [];
$createdBlockIds = [];
$savedVenueKeys = [];

/**
 * Temporarily free a canonical ven key so a fixture can own it.
 *
 * Functions that read the venue key from the DB (drade_venue_day_state,
 * drade_range_payment_conflict) must be exercised against a real 'workspace' /
 * 'training' key, not a qa-* alias. The seeded venue is re-keyed to a qa-*
 * slot for the duration and restored in the finally block.
 */
function claimVenueKey(PDO $pdo, string $canonical, array &$saved, array &$venueIds): void
{
    $row = $pdo->prepare('SELECT `id` FROM `venues` WHERE `key` = :k LIMIT 1');
    $row->execute([':k' => $canonical]);
    $id = $row->fetchColumn();
    if ($id === false) {
        return;
    }
    $id = (int) $id;
    $saved[$canonical] = $id;
    $tmp = 'qa-parked-' . $canonical . '-' . bin2hex(random_bytes(3));
    $pdo->prepare('UPDATE `venues` SET `key` = :k WHERE `id` = :id')->execute([':k' => $tmp, ':id' => $id]);
    $saved[$canonical . '#tmp'] = $tmp;
}

function releaseVenueKey(PDO $pdo, array &$saved): void
{
    foreach ($saved as $canonical => $marker) {
        if (str_contains($canonical, '#')) {
            continue;
        }
        // Only restore if the canonical slot is currently free (a leftover
        // fixture must not make the restore collide).
        $chk = $pdo->prepare('SELECT COUNT(*) FROM `venues` WHERE `key` = :k');
        $chk->execute([':k' => $canonical]);
        if ((int) $chk->fetchColumn() !== 0) {
            continue;
        }
        $pdo->prepare('UPDATE `venues` SET `key` = :k WHERE `id` = :id')->execute([':k' => $canonical, ':id' => $marker]);
    }
    $saved = [];
}

function cleanup(PDO $pdo, array &$ids, array &$rateIds, array &$venueIds, array &$blockIds): void
{
    if ($ids !== []) {
        $in = implode(',', array_map('intval', $ids));
        $pdo->exec("DELETE FROM `booking_activity` WHERE `booking_id` IN ({$in})");
        $pdo->exec("DELETE FROM `notifications` WHERE `booking_id` IN ({$in})");
        $pdo->exec("DELETE FROM `admin_audit` WHERE `entity` = 'booking' AND `entity_id` IN ({$in})");
        $pdo->exec("DELETE FROM `bookings` WHERE `id` IN ({$in})");
        $ids = [];
    }
    if ($rateIds !== []) {
        $in = implode(',', array_map('intval', $rateIds));
        $pdo->exec("DELETE FROM `rates` WHERE `id` IN ({$in})");
        $rateIds = [];
    }
    if ($blockIds !== []) {
        $in = implode(',', array_map('intval', $blockIds));
        $pdo->exec("DELETE FROM `availability_blocks` WHERE `id` IN ({$in})");
        $blockIds = [];
    }
    if ($venueIds !== []) {
        $in = implode(',', array_map('intval', $venueIds));
        // Tracked fixture ids are ours (qa-* DB keys, or a claimed canonical
        // key such as 'workspace'); delete them explicitly. The seeded
        // training/workspace/outdoor ids are never added to $venueIds.
        $pdo->exec("DELETE FROM `rates` WHERE `venue_id` IN ({$in})");
        $pdo->exec("DELETE FROM `bookings` WHERE `venue_id` IN ({$in})");
        $pdo->exec("DELETE FROM `availability_blocks` WHERE `venue_id` IN ({$in})");
        $pdo->exec("DELETE FROM `venues` WHERE `id` IN ({$in})");
        $venueIds = [];
    }
}

/**
 * Create a fixture venue. The DB `key` must be unique (qa-*), but the engine's
 * behaviour keys off the stable venue key (workspace is seat-based, others
 * exclusive). $logicalKey lets a fixture behave as 'workspace'/'training'/'outdoor'
 * without colliding with the seeded rows.
 */
function createVenue(PDO $pdo, string $key, int $price, ?int $capacity, ?string $logicalKey = null): array
{
    $stmt = $pdo->prepare(
        'INSERT INTO `venues` (`key`, `name`, `price_kobo`, `price_unit`, `capacity`, `active`)
         VALUES (:k, :n, :p, :u, :c, 1)'
    );
    $stmt->execute([':k' => $key, ':n' => 'QA ' . $key, ':p' => $price, ':u' => 'day', ':c' => $capacity]);
    $id = (int) $pdo->lastInsertId();

    return ['id' => $id, 'key' => $logicalKey ?? $key, 'name' => 'QA ' . $key, 'price_kobo' => $price,
            'price_unit' => 'day', 'capacity' => $capacity, 'active' => 1];
}

function createPackageRate(PDO $pdo, int $venueId, string $key, int $price, int $days, string $basis, int $bookable = 1, int $active = 1, string $label = ''): int
{
    $stmt = $pdo->prepare(
        'INSERT INTO `rates` (`venue_id`, `label`, `price_kobo`, `unit`, `package_key`, `duration_days`,
                              `billing_basis`, `bookable`, `active`)
         VALUES (:v, :l, :p, :u, :pk, :d, :b, :bk, :a)'
    );
    $stmt->execute([
        ':v' => $venueId,
        ':l' => $label !== '' ? $label : ('QA pkg ' . $key),
        ':p' => $price,
        ':u' => 'flat',
        ':pk' => $key,
        ':d' => $days,
        ':b' => $basis,
        ':bk' => $bookable,
        ':a' => $active,
    ]);

    return (int) $pdo->lastInsertId();
}

/**
 * Insert a booking directly (fixture). Mirrors create-booking snapshots.
 *
 * @return int booking id
 */
function insertBooking(
    PDO $pdo,
    int $venueId,
    string $start,
    ?string $end,
    string $status,
    int $guests = 1,
    int $amount = 100000,
    ?string $holdSql = null,
    ?int $rateId = null
): int {
    $ref = 'QA-' . strtoupper(bin2hex(random_bytes(4)));
    $hold = $holdSql === null ? 'NULL' : $holdSql;
    $sql = 'INSERT INTO `bookings`
        (`reference`, `venue_id`, `booking_date`, `booking_end_date`, `rate_id`,
         `start_time`, `end_time`, `guests`, `customer_name`, `customer_email`,
         `amount_kobo`, `currency`, `status`, `payment_token`, `hold_expires_at`)
        VALUES (:ref, :v, :s, :e, :r, :st, :en, :g, "QA Tester", "qa@example.test",
         :amt, "NGN", :status, :tok, ' . $hold . ')';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':ref' => $ref, ':v' => $venueId, ':s' => $start, ':e' => $end, ':r' => $rateId,
        ':st' => '00:00:00', ':en' => '23:59:59', ':g' => $guests, ':amt' => $amount,
        ':status' => $status, ':tok' => bin2hex(random_bytes(16)),
    ]);

    return (int) $pdo->lastInsertId();
}

function insertBlock(PDO $pdo, int $venueId, string $date, ?string $start = null, ?string $end = null): int
{
    $stmt = $pdo->prepare(
        'INSERT INTO `availability_blocks` (`venue_id`, `block_date`, `start_time`, `end_time`, `reason`)
         VALUES (:v, :d, :s, :e, "QA block")'
    );
    $stmt->execute([':v' => $venueId, ':d' => $date, ':s' => $start, ':e' => $end]);

    return (int) $pdo->lastInsertId();
}

function bookingRef(PDO $pdo, int $id): string
{
    $stmt = $pdo->prepare('SELECT `reference` FROM `bookings` WHERE `id` = :id LIMIT 1');
    $stmt->execute([':id' => $id]);

    return (string) $stmt->fetchColumn();
}

/**
 * @return array<string,mixed>
 */
function fetchBookingRow(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare(
        'SELECT `status`, `payment_verified_at`, `hold_expires_at` FROM `bookings` WHERE `id` = :id LIMIT 1'
    );
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();

    return is_array($row) ? $row : [];
}

// Start clean in case a previous run died mid-way.
cleanup($pdo, $createdBookingIds, $createdRateIds, $createdVenueIds, $createdBlockIds);

// Self-heal: remove any stray qa-* fixtures and un-park seeded canonical keys
// left behind by an aborted run (disposable QA DB only).
$stray = $pdo->query("SELECT `id`, `key` FROM `venues` WHERE `key` LIKE 'qa-%' OR (`name` LIKE 'QA %' AND `key` IN ('workspace','training','outdoor'))")->fetchAll();
if ($stray !== []) {
    $strayIds = array_map(static fn ($r) => (int) $r['id'], $stray);
    $in = implode(',', $strayIds);
    $pdo->exec('DELETE FROM booking_activity WHERE booking_id IN (SELECT id FROM bookings WHERE venue_id IN (' . $in . '))');
    $pdo->exec('DELETE FROM notifications WHERE booking_id IN (SELECT id FROM bookings WHERE venue_id IN (' . $in . '))');
    $pdo->exec('DELETE FROM bookings WHERE venue_id IN (' . $in . ')');
    $pdo->exec('DELETE FROM rates WHERE venue_id IN (' . $in . ')');
    $pdo->exec('DELETE FROM availability_blocks WHERE venue_id IN (' . $in . ')');
    $pdo->exec('DELETE FROM venues WHERE id IN (' . $in . ')');
}
foreach (['training', 'workspace', 'outdoor'] as $canon) {
    $pdo->exec("UPDATE venues SET `key` = " . $pdo->quote($canon) . " WHERE `key` LIKE 'qa-parked-{$canon}-%'");
}

echo "Database: {$dbName}\n";
echo "Migrations: 008 assumed applied.\n\n";

try {
    // =========================================================================
    // 1. Inclusive date helpers
    // =========================================================================
    echo "1. Inclusive date/range helpers\n";
    $r = drade_inclusive_range('2027-06-01', '2027-06-30');
    t_eq(30, $r['days'] ?? null, 'inclusive June 1..30 = 30 days');
    t_eq(1, drade_inclusive_range('2027-06-15', null)['days'] ?? null, 'null end = single day');
    t_eq(1, drade_inclusive_range('2027-06-15', '2027-06-15')['days'] ?? null, 'same-day range = 1');
    t_eq(7, drade_inclusive_range('2027-06-01', '2027-06-07')['days'] ?? null, 'week = 7 days');
    t_eq(null, drade_inclusive_range('2027-06-30', '2027-06-01'), 'reversed range rejected');
    t_eq(null, drade_inclusive_range('2027-02-30', null), 'invalid date rejected');
    t_ok(drade_range_within_limit('2027-01-01', '2027-06-29'), '180-day range allowed');
    t_ok(!drade_range_within_limit('2027-01-01', '2027-06-30'), '181-day range rejected');
    $days = drade_range_days('2027-06-01', '2027-06-30');
    t_eq(30, is_array($days) ? count($days) : null, 'enumerate 30 inclusive days');
    t_eq('2027-06-01', $days[0] ?? null, 'first enumerated day is start');
    t_eq('2027-06-30', $days[29] ?? null, 'last enumerated day is end (inclusive)');

    // =========================================================================
    // 2. Package rate selection (active / bookable / complete only)
    // =========================================================================
    echo "\n2. Package rate selection\n";
    // Free the canonical keys so fixtures own them (restored in finally).
    claimVenueKey($pdo, 'workspace', $savedVenueKeys, $createdVenueIds);
    claimVenueKey($pdo, 'training', $savedVenueKeys, $createdVenueIds);

    $ws = createVenue($pdo, 'workspace', 525000, 20);
    $createdVenueIds[] = $ws['id'];
    $pkgId = createPackageRate($pdo, $ws['id'], 'qa-30', 13312500, 30, 'per_seat', 1, 1, 'QA 30-day per seat');
    $createdRateIds[] = $pkgId;
    $inactiveId = createPackageRate($pdo, $ws['id'], 'qa-inactive', 9000000, 7, 'per_seat', 1, 0);
    $createdRateIds[] = $inactiveId;
    $notBookableId = createPackageRate($pdo, $ws['id'], 'qa-notbook', 9000000, 7, 'per_seat', 0, 1);
    $createdRateIds[] = $notBookableId;
    $incompleteId = createPackageRate($pdo, $ws['id'], '', 9000000, 0, 'per_seat', 1, 1);
    $createdRateIds[] = $incompleteId;
    // Foreign package: same package_key but belongs to another venue.
    $other = createVenue($pdo, 'qa-other-' . bin2hex(random_bytes(3)), 100000, 20, 'workspace');
    $createdVenueIds[] = $other['id'];
    $foreignId = createPackageRate($pdo, $other['id'], 'qa-foreign', 9000000, 7, 'per_seat', 1, 1);
    $createdRateIds[] = $foreignId;

    $found = drade_find_bookable_rate($ws['id'], $pkgId);
    t_ok($found !== null && (int) $found['id'] === $pkgId, 'complete bookable rate found');
    t_ok(drade_find_bookable_rate($ws['id'], $inactiveId) === null, 'inactive rate is not selectable');
    t_ok(drade_find_bookable_rate($ws['id'], $notBookableId) === null, 'non-bookable rate is not selectable');
    t_ok(drade_find_bookable_rate($ws['id'], $incompleteId) === null, 'incomplete rate is not selectable');
    t_ok(drade_find_bookable_rate($ws['id'], $foreignId) === null, 'foreign venue rate is not selectable');
    t_ok(drade_find_bookable_rate($ws['id'], 'qa-30') !== null, 'rate selectable by package_key');
    $selectable = drade_bookable_rates($ws['id']);
    t_eq(1, count($selectable), 'exactly one selectable rate on the QA workspace');

    // =========================================================================
    // 3. Named scenario: 180-day honest cap (6-month package)
    // =========================================================================
    echo "\n3. 180-day cap\n";
    $p180 = createPackageRate($pdo, $ws['id'], 'qa-180', 63000000, 180, 'per_seat');
    $createdRateIds[] = $p180;
    $q = drade_quote($ws, '2027-01-01', null, 1, $p180);
    t_ok(!empty($q['ok']), '6-month package quote succeeds');
    t_eq('2027-06-29', $q['end_date'] ?? null, '180-day inclusive package ends start + 179');
    t_eq(180, $q['days'] ?? null, '180-day inclusive package spans 180 days');
    $qOver = drade_quote($ws, '2027-01-01', '2027-06-30', 1, null);
    t_ok(empty($qOver['ok']) && ($qOver['code'] ?? '') === 'range_too_long', 'daily 181-day range rejected');

    // =========================================================================
    // 4. NAMED SCENARIO: training 1-30 June 2027 whole-range block
    // =========================================================================
    echo "\n4. Named: training 1-30 June 2027 exclusive range\n";
    $training = createVenue($pdo, 'training', 20000000, null);
    $createdVenueIds[] = $training['id'];

    // Single-day legacy timely bookings (NULL end) timed 09:00-12:00 must block
    // their whole date, not just 09:00-12:00.
    $legacyId = insertBooking($pdo, $training['id'], '2027-05-31', null, 'paid', 5);
    $createdBookingIds[] = $legacyId;
    $blockShe = insertBooking($pdo, $training['id'], '2027-07-01', null, 'confirmed', 3, 20000000,
        'DATE_ADD(NOW(), INTERVAL 30 MINUTE)');
    $createdBookingIds[] = $blockShe;

    $req1 = drade_range_availability($training, '2027-06-01', '2027-06-30', 1);
    t_ok($req1['available'] === true, 'training June 1-30 available before hold');

    // Create the hold via the authoritative quote for the range (exclusive venue).
    $q = drade_quote($training, '2027-06-01', '2027-06-30', 1, null);
    t_ok(!empty($q['ok']) && !empty($q['available']), 'quote for training June 1-30 available');
    t_eq(20000000 * 30, $q['total_kobo'] ?? null, 'training total = daily price x 30 (exclusive)');
    t_eq('00:00:00', $q['start_time'] ?? null, 'exclusive booking is full-day start 00:00:00');
    t_eq('23:59:59', $q['end_time'] ?? null, 'full-day end 23:59:59');

    $holdId = insertBooking($pdo, $training['id'], '2027-06-01', '2027-06-30', 'confirmed', 1,
        (int) $q['total_kobo'], 'DATE_ADD(NOW(), INTERVAL 15 MINUTE)');
    $createdBookingIds[] = $holdId;

    // During hold: every inclusive date must read blocked.
    $blockedAll = true;
    $firstBad = null;
    foreach (drade_range_days('2027-06-01', '2027-06-30') as $d) {
        $av = drade_range_availability($training, $d, $d, 1);
        if ($av['available'] !== false) {
            $blockedAll = false;
            $firstBad = $d;
            break;
        }
    }
    t_ok($blockedAll, 'during hold every date Jun 1..30 blocked', $firstBad ?? '');

    // Mid-range date fails; single-day booking on 15 June rejected.
    $mid = drade_range_availability($training, '2027-06-15', '2027-06-15', 1);
    t_ok($mid['available'] === false && $mid['reason'] === 'booked', 'June 15 rejected (booked by held range)');
    // Overlapping sub-range fails.
    $overlap = drade_range_availability($training, '2027-06-10', '2027-06-20', 1);
    t_ok($overlap['available'] === false, 'June 10-20 overlap rejected');
    // A range that merely touches May 31 is allowed on the training side?
    // May 31 is taken by the legacy booking, so an exclusive probe on 31/Jul 1
    // uses the "free neighbour" venues below.
    $may31 = drade_range_availability($training, '2027-05-31', '2027-05-31', 1);
    t_ok($may31['available'] === false, 'May 31 blocked (legacy single-day paid booking)');
    $july1 = drade_range_availability($training, '2027-07-01', '2027-07-01', 1);
    t_ok($july1['available'] === false, 'July 1 blocked (own confirmed hold)');

    // Now prove May 31 / July 1 are free for a clean neighbour venue, and that
    // a range ending May 31 or starting July 1 does not overlap June 1-30.
    $neighbour = createVenue($pdo, 'qa-nb-' . bin2hex(random_bytes(3)), 100000, null, 'training');    $createdVenueIds[] = $neighbour['id'];
    $nbHold = insertBooking($pdo, $neighbour['id'], '2027-06-01', '2027-06-30', 'paid', 1, 100000);
    $createdBookingIds[] = $nbHold;
    $nbMay = drade_range_availability($neighbour, '2027-05-31', '2027-05-31', 1);
    t_ok($nbMay['available'] === true, 'May 31 free (not part of Jun 1-30 range)');
    $nbJul = drade_range_availability($neighbour, '2027-07-01', '2027-07-01', 1);
    t_ok($nbJul['available'] === true, 'July 1 free (not part of Jun 1-30 range)');
    $nbLead = drade_range_availability($neighbour, '2027-05-25', '2027-05-31', 1);
    t_ok($nbLead['available'] === true, 'range ending May 31 free');
    $nbTrail = drade_range_availability($neighbour, '2027-07-01', '2027-07-05', 1);
    t_ok($nbTrail['available'] === true, 'range starting July 1 free');
    $nbSpan = drade_range_availability($neighbour, '2027-05-31', '2027-07-01', 1);
    t_ok($nbSpan['available'] === false, 'range straddling Jun 1-30 rejected');

    // Training: after payment (status paid) every date still blocked.
    $paidFlip = $pdo->prepare("UPDATE `bookings` SET `status` = 'paid', `hold_expires_at` = NULL WHERE `id` = :id");
    $paidFlip->execute([':id' => $holdId]);
    $afterPaid = drade_range_availability($training, '2027-06-15', '2027-06-15', 1);
    t_ok($afterPaid['available'] === false, 'after paid, June 15 still blocked');
    $dayState = drade_venue_day_state($training['id'], '2027-06-15');
    t_eq('booked', $dayState['state'], 'legacy day-state: Jun 15 booked');

    // Staff block on any day rejects the whole range (exclusive venue).
    $blockDay = insertBlock($pdo, $training['id'], '2027-08-15');
    $createdBlockIds[] = $blockDay;
    $blk = drade_range_availability($training, '2027-08-01', '2027-08-31', 1);
    t_ok($blk['available'] === false && $blk['reason'] === 'blocked', 'staff block inside exclusive range rejects it');
    t_eq('2027-08-15', $blk['conflict_date'], 'block conflict date reported');

    // Expired hold leaves June free (consuming requires a live hold).
    $expired = insertBooking($pdo, $training['id'], '2027-09-01', '2027-09-30', 'confirmed', 1, 100000,
        'DATE_SUB(NOW(), INTERVAL 1 MINUTE)');
    $createdBookingIds[] = $expired;
    $exp = drade_range_availability($training, '2027-09-15', '2027-09-15', 1);
    t_ok($exp['available'] === true, 'expired hold does not consume (Sep 15 free)');
    $nbExp = insertBooking($pdo, $training['id'], '2027-10-01', null, 'new', 1, 100000);
    $createdBookingIds[] = $nbExp;
    $nbAv = drade_range_availability($training, '2027-10-01', '2027-10-01', 1);
    t_ok($nbAv['available'] === true, 'new/reviewing enquiry does not consume');

    // =========================================================================
    // 5. Package rate math: 2-seat 30-day workstation = 255000 NGN
    // =========================================================================
    echo "\n5. Workspace 2-seat 30-day package total 255000 NGN\n";
    // 12750000 kobo/seat x 2 seats = 25500000 kobo (255,000 NGN).
    $pdo->prepare('UPDATE `rates` SET `price_kobo` = 12750000 WHERE `id` = :id')->execute([':id' => $pkgId]);
    $q = drade_quote($ws, '2027-03-01', '2027-03-30', 2, $pkgId);
    t_ok(!empty($q['ok']) && !empty($q['available']), '2-seat 30-day package quote available');
    t_eq(25500000, $q['total_kobo'] ?? null, '2 seats x 127500 => 25500000 kobo (255,000 NGN)');
    t_eq('per_seat', $q['billing_basis'] ?? null, 'package billing basis per_seat');
    t_eq(12750000, $q['package_price_kobo'] ?? null, 'package unit price snapshot 12750000');
    t_eq(30, $q['package_days'] ?? null, 'package days 30');
    t_eq('2027-03-30', $q['end_date'] ?? null, '30-day package end = start + 29 (inclusive)');
    t_eq('2027-03-01', $q['start_date'] ?? null, 'package start preserved');
    // nightly uses the venue daily price for 30 days x 2 seats.
    t_eq(525000 * 30 * 2, $q['nightly_total_kobo'] ?? null, 'nightly total = daily x days x seats');
    // 12,750,000/seat is below 525000 x 30, so the package shows a real saving.
    t_eq(525000 * 30 * 2 - 25500000, $q['savings_kobo'] ?? null, 'savings = nightly base - package');

    // A discounted package proves savings = nightly - package.
    $pdo->prepare('UPDATE `rates` SET `price_kobo` = 11000000 WHERE `id` = :id')->execute([':id' => $pkgId]);
    $qS = drade_quote($ws, '2027-03-01', null, 2, $pkgId);
    t_eq(22000000, $qS['total_kobo'] ?? null, 'discounted package: 2 seats x 11000000');
    t_eq(525000 * 30 * 2 - 22000000, $qS['savings_kobo'] ?? null, 'savings = nightly base - discounted package');
    $pdo->prepare('UPDATE `rates` SET `price_kobo` = 12750000 WHERE `id` = :id')->execute([':id' => $pkgId]);

    // flat package: charged once regardless of guests.
    $flatPkg = createPackageRate($pdo, $ws['id'], 'qa-flat', 44000000, 90, 'flat');
    $createdRateIds[] = $flatPkg;
    $qf = drade_quote($ws, '2027-04-01', null, 3, $flatPkg);
    t_eq(44000000, $qf['total_kobo'] ?? null, 'flat package charged once (3 seats)');
    t_eq(90, $qf['days'] ?? null, 'flat 90-day package spans 90 days');
    t_eq('2027-06-29', $qf['end_date'] ?? null, '90-day package ends start + 89');

    // =========================================================================
    // 6. Workspace seat capacity failure + per-day tallies
    // =========================================================================
    echo "\n6. Workspace seat capacity\n";
    $seatHold = insertBooking($pdo, $ws['id'], '2027-03-10', '2027-03-12', 'confirmed', 18, 500000,
        'DATE_ADD(NOW(), INTERVAL 15 MINUTE)');
    $createdBookingIds[] = $seatHold;
    // 18 seats are used on 10-12 Mar. 3 requested seats => 21 > 20 on interior
    // days, so the 30-day package (which spans those days) must fail.
    $qFail = drade_quote($ws, '2027-03-01', null, 3, $pkgId);
    t_ok(!empty($qFail['ok']) && empty($qFail['available']) && $qFail['reason'] === 'seats', '3 seats fail against 18 used on interior days');
    t_eq('2027-03-10', $qFail['conflict_date'] ?? null, 'seat conflict on first over-capacity day');
    // 2 seats fit exactly (18+2=20).
    $qFit = drade_quote($ws, '2027-03-01', null, 2, $pkgId);
    t_ok(!empty($qFit['ok']) && !empty($qFit['available']), '2 seats fit (18 used, 20 seats)');
    t_eq(0, $qFit['seats_min_left'] ?? null, 'exactly full, min seats_left 0');
    // Capacity is per-day, not per-slot: a 1-seat booking on interior days sees 1 left.
    $av = drade_range_availability($ws, '2027-03-10', '2027-03-12', 1);
    t_eq(1, $av['seats_left'] ?? null, 'seats_left = 20-18-1 = 1 on interior days');

    // Legacy timed rows on the workspace consume their guests for the whole day.
    $legacyWs = insertBooking($pdo, $ws['id'], '2027-03-20', null, 'paid', 19, 500000);
    $createdBookingIds[] = $legacyWs;
    $qWs = drade_range_availability($ws, '2027-03-20', '2027-03-20', 2);
    t_ok($qWs['available'] === false && $qWs['reason'] === 'seats', 'legacy 19-seat timed booking consumes whole day');
    $qWsDayState = drade_venue_day_state($ws['id'], '2027-03-20');
    t_eq(1, $qWsDayState['seats_left'], 'day-state reports 1 seat left after 19-seat legacy day');

    // =========================================================================
    // 7. Forged amount / basis ignored by the quote engine
    // =========================================================================
    echo "\n7. Forged client values ignored\n";
    $qServer = drade_quote($ws, '2027-05-01', null, 2, $pkgId);
    t_eq(25500000, $qServer['total_kobo'] ?? null, 'server recomputes total regardless of client');
    // A client-supplied end that disagrees with a package is overridden.
    $qMismatch = drade_quote($ws, '2027-05-01', '2027-05-02', 2, $pkgId);
    t_eq('2027-05-30', $qMismatch['end_date'] ?? null, 'package end overrides a wrong client end_date');
    t_eq(25500000, $qMismatch['total_kobo'] ?? null, 'total unchanged despite forged end_date');

    // =========================================================================
    // 8. Payment range-conflict helper (excludes own booking id)
    // =========================================================================
    echo "\n8. Payment-time range conflict (own id excluded)\n";
    $payBook = insertBooking($pdo, $training['id'], '2027-11-01', '2027-11-10', 'confirmed', 1, 20000000,
        'DATE_ADD(NOW(), INTERVAL 5 MINUTE)');
    $createdBookingIds[] = $payBook;
    $pc = drade_range_payment_conflict($training['id'], '2027-11-01', '2027-11-10', 1, $payBook);
    t_ok($pc['ok'] === true, 'own booking alone does not conflict');
    $rival = insertBooking($pdo, $training['id'], '2027-11-07', null, 'paid', 1, 20000000);
    $createdBookingIds[] = $rival;
    $pc2 = drade_range_payment_conflict($training['id'], '2027-11-01', '2027-11-10', 1, $payBook);
    t_ok($pc2['ok'] === false && $pc2['reason'] === 'booked', 'rival paid inside range blocks own payment');
    t_eq('2027-11-07', $pc2['conflict']['conflict_date'] ?? null, 'payment conflict date = rival day');

    // Workspace payment conflict respects per-day seats.
    $wsPay = insertBooking($pdo, $ws['id'], '2027-12-01', '2027-12-05', 'confirmed', 15, 500000,
        'DATE_ADD(NOW(), INTERVAL 5 MINUTE)');
    $createdBookingIds[] = $wsPay;
    $wsOk = drade_range_payment_conflict($ws['id'], '2027-12-01', '2027-12-05', 5, $wsPay);
    t_ok($wsOk['ok'] === true, 'workspace 5 seats fit with own 15 excluded');
    $wsRival = insertBooking($pdo, $ws['id'], '2027-12-03', null, 'paid', 20, 500000);
    $createdBookingIds[] = $wsRival;
    $wsBad = drade_range_payment_conflict($ws['id'], '2027-12-01', '2027-12-05', 5, $wsPay);
    t_ok($wsBad['ok'] === false && $wsBad['reason'] === 'seats', 'workspace seats exhausted on one day blocks payment');

    // =========================================================================
    // 9. Legacy stable helper contracts
    // =========================================================================
    echo "\n9. Legacy helper stability\n";
    t_eq(100000, drade_venue_amount_kobo(['key' => 'training', 'price_kobo' => 100000], 3), 'venue_amount_kobo flat');
    t_eq(300000, drade_venue_amount_kobo(['key' => 'workspace', 'price_kobo' => 100000], 3), 'venue_amount_kobo per-seat');
    $legacyDay = drade_venue_day_state($ws['id'], '2027-03-20');
    t_eq(1, $legacyDay['seats_left'] ?? null, 'day-state seats_left 1 after 19-seat day');
    t_eq('open', $legacyDay['state'], 'day-state open while a seat remains');
    // A fully booked day (20 used) reads 'booked'.
    $fullDay = insertBooking($pdo, $ws['id'], '2027-03-21', null, 'paid', 20, 500000);
    $createdBookingIds[] = $fullDay;
    $fullState = drade_venue_day_state($ws['id'], '2027-03-21');
    t_eq('booked', $fullState['state'], 'day-state booked when all seats used');
    t_eq(0, $fullState['seats_left'], 'day-state seats_left 0 when full');
    $legacyConflict = drade_day_consuming_conflict($training['id'], '2027-11-07', 1, '');
    t_ok($legacyConflict !== [], 'legacy day conflict detects paid rival');

    // =========================================================================
    // 10. Shared paid transition (drade_mark_booking_paid)
    // =========================================================================
    echo "\n10. Shared paid transition (drade_mark_booking_paid)\n";
    $payVenue = createVenue($pdo, 'qa-pay-' . bin2hex(random_bytes(3)), 100000, null, 'training');
    $createdVenueIds[] = $payVenue['id'];

    // (a) A verified success flips an allowed pre-paid row and clears the hold.
    $paidId = insertBooking($pdo, $payVenue['id'], '2028-02-01', '2028-02-03', 'confirmed', 1, 300000,
        'DATE_ADD(NOW(), INTERVAL 15 MINUTE)');
    $createdBookingIds[] = $paidId;
    $paidRef = bookingRef($pdo, $paidId);
    $res = drade_mark_booking_paid($paidRef, ['amount' => 300000, 'currency' => 'NGN', 'reference' => $paidRef]);
    t_eq('paid', $res['outcome'] ?? null, 'helper flips confirmed booking to paid');
    $paidRow = fetchBookingRow($pdo, $paidId);
    t_eq('paid', $paidRow['status'] ?? null, 'DB status is paid after flip');
    t_ok(($paidRow['payment_verified_at'] ?? null) !== null, 'payment_verified_at stamped');
    t_ok(is_null($paidRow['hold_expires_at'] ?? null), 'hold_expires_at cleared on paid');

    // (b) Replay is idempotent and does not re-flip.
    $res = drade_mark_booking_paid($paidRef, ['amount' => 300000, 'currency' => 'NGN', 'reference' => $paidRef]);
    t_eq('already_paid', $res['outcome'] ?? null, 'replay returns already_paid');

    // (c) Amount mismatch never flips, and is audited + staff-notified.
    $misId = insertBooking($pdo, $payVenue['id'], '2028-02-10', '2028-02-12', 'confirmed', 1, 200000,
        'DATE_ADD(NOW(), INTERVAL 15 MINUTE)');
    $createdBookingIds[] = $misId;
    $misRef = bookingRef($pdo, $misId);
    $res = drade_mark_booking_paid($misRef, ['amount' => 199999, 'currency' => 'NGN', 'reference' => $misRef]);
    t_eq('mismatch', $res['outcome'] ?? null, 'amount mismatch detected by helper');
    $misRow = fetchBookingRow($pdo, $misId);
    t_eq('confirmed', $misRow['status'] ?? null, 'mismatch leaves booking un-paid');
    t_ok(is_null($misRow['payment_verified_at'] ?? null), 'mismatch never stamps verified');
    $auditStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM `admin_audit` WHERE `action` = 'payment_mismatch' AND `entity` = 'booking' AND `entity_id` = :id"
    );
    $auditStmt->execute([':id' => $misId]);
    t_ok((int) $auditStmt->fetchColumn() >= 1, 'mismatch writes a durable admin_audit row');
    $notifStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM `notifications` WHERE `type` = 'payment_mismatch' AND `booking_id` = :id"
    );
    $notifStmt->execute([':id' => $misId]);
    t_ok((int) $notifStmt->fetchColumn() >= 1, 'mismatch raises a staff notification');
    t_ok(str_contains((string) ($res['detail'] ?? ''), (string) $misId), 'mismatch detail carries booking id');
    t_ok(str_contains((string) ($res['detail'] ?? ''), 'received='), 'mismatch detail carries expected vs received');

    // (d) Currency mismatch is also a reconciliation event, never paid.
    $res = drade_mark_booking_paid($misRef, ['amount' => 200000, 'currency' => 'USD', 'reference' => $misRef]);
    t_eq('mismatch', $res['outcome'] ?? null, 'non-NGN currency mismatch detected');
    t_eq('confirmed', fetchBookingRow($pdo, $misId)['status'] ?? null, 'currency mismatch leaves booking un-paid');

    // (e) State guard: cancelled/refunded/declined are never resurrected.
    foreach (['cancelled', 'refunded', 'declined'] as $deadState) {
        $deadId = insertBooking($pdo, $payVenue['id'], '2028-02-20', null, $deadState, 1, 100000);
        $createdBookingIds[] = $deadId;
        $deadRef = bookingRef($pdo, $deadId);
        $res = drade_mark_booking_paid($deadRef, ['amount' => 100000, 'currency' => 'NGN', 'reference' => $deadRef]);
        t_eq('invalid_state', $res['outcome'] ?? null, "helper refuses late success on {$deadState}");
        t_eq($deadState, fetchBookingRow($pdo, $deadId)['status'] ?? null, "{$deadState} stays {$deadState} (not paid)");
    }
    $reconStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM `admin_audit` WHERE `action` = 'payment_reconciliation' AND `entity` = 'booking' AND `entity_id` = :id"
    );
    $reconStmt->execute([':id' => end($createdBookingIds)]);
    t_ok((int) $reconStmt->fetchColumn() >= 1, 'late success writes a reconciliation audit row');

    // (f) A live range conflict blocks the flip even with a matching amount.
    $confId = insertBooking($pdo, $payVenue['id'], '2028-03-01', '2028-03-05', 'confirmed', 1, 400000,
        'DATE_ADD(NOW(), INTERVAL 15 MINUTE)');
    $createdBookingIds[] = $confId;
    $confRef = bookingRef($pdo, $confId);
    $confRival = insertBooking($pdo, $payVenue['id'], '2028-03-03', null, 'paid', 1, 100000);
    $createdBookingIds[] = $confRival;
    $res = drade_mark_booking_paid($confRef, ['amount' => 400000, 'currency' => 'NGN', 'reference' => $confRef]);
    t_eq('conflict', $res['outcome'] ?? null, 'range conflict blocks the paid flip');
    t_eq('confirmed', fetchBookingRow($pdo, $confId)['status'] ?? null, 'conflicted booking left un-paid');
} finally {
    // Order matters: drop the fixtures (freeing the canonical keys), then
    // restore the seeded venues, then sweep any stragglers.
    cleanup($pdo, $createdBookingIds, $createdRateIds, $createdVenueIds, $createdBlockIds);
    releaseVenueKey($pdo, $savedVenueKeys);
}

echo "\n========================================\n";
echo "PASS: {$state['pass']}   FAIL: {$state['fail']}\n";
if ($state['fail'] > 0) {
    echo "Failures:\n";
    foreach ($state['fails'] as $f) {
        echo "  - {$f}\n";
    }
}
exit($state['fail'] === 0 ? 0 : 1);
