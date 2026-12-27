<?php
/** Read-only daily availability from bookings, holds and existing blocks. */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';

$admin = drade_require_admin();
$pdo   = drade_db();

// This calendar cannot create or remove blocks, including via legacy POSTs.
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit('Availability is read-only. Manage bookings from the booking record.');
}

// ---- GET: load blocks + render ---------------------------------------------
$flashSuccess = isset($_SESSION['flash_success']) && is_string($_SESSION['flash_success']) ? $_SESSION['flash_success'] : '';
$flashError   = isset($_SESSION['flash_error']) && is_string($_SESSION['flash_error']) ? $_SESSION['flash_error'] : '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$blocks = [];
try {
    $stmt = $pdo->query(
        'SELECT bl.`id`, bl.`block_date`, bl.`start_time`, bl.`end_time`, bl.`reason`,'
        . ' bl.`created_by`, bl.`created_at`, v.`name` AS venue_name'
        . ' FROM `availability_blocks` bl'
        . ' INNER JOIN `venues` v ON v.`id` = bl.`venue_id`'
        . ' ORDER BY bl.`block_date` ASC, bl.`id` DESC'
    );
    $blocks = $stmt->fetchAll();
} catch (Throwable $e) {
    drade_log_error('availability list failed: ' . $e->getMessage());
}

$venues = [];
try {
    $venues = drade_available_venues(false);
} catch (Throwable $e) {
    drade_log_error('availability venues failed: ' . $e->getMessage());
}

// ---- v2: resolve the current view state (venue / month / day) --------------
// Selected venue: ?venue= must match a real venue, else the first venue.
$selectedVenueId = 0;
$requestedVenue  = isset($_GET['venue']) ? (int) $_GET['venue'] : 0;
foreach ($venues as $v) {
    if ((int) $v['id'] === $requestedVenue) {
        $selectedVenueId = (int) $v['id'];
        break;
    }
}
if ($selectedVenueId === 0 && $venues !== []) {
    $selectedVenueId = (int) $venues[0]['id'];
}

// Selected month: ?month=YYYY-MM, clamped to a sane range; defaults to now.
$today        = new DateTimeImmutable('today');
$requestedMon = isset($_GET['month']) && is_string($_GET['month']) ? $_GET['month'] : '';
$monthStart   = $today->modify('first day of this month');
if (preg_match('/^\d{4}-\d{2}$/', $requestedMon)) {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m', $requestedMon);
    if ($parsed instanceof DateTimeImmutable) {
        $monthStart = $parsed->modify('first day of this month');
    }
}
$prevMonth = $monthStart->modify('-1 month');
$nextMonth = $monthStart->modify('+1 month');
$monthEnd  = $monthStart->modify('last day of this month');

// Selected day: ?day=YYYY-MM-DD, only accepted when inside the shown month.
$selectedDay = '';
$requestedDay = isset($_GET['day']) && is_string($_GET['day']) ? $_GET['day'] : '';
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $requestedDay)) {
    $parsedDay = DateTimeImmutable::createFromFormat('!Y-m-d', $requestedDay);
    if ($parsedDay instanceof DateTimeImmutable
        && $parsedDay >= $monthStart && $parsedDay <= $monthEnd) {
        $selectedDay = $parsedDay->format('Y-m-d');
    }
}

// ---- v2.4: derive five-state status from bookings + blocks -----------------
// Per-day state comes from the frozen venue helper so this page matches the
// booking rules: hall/outdoor are exclusive days, workspace counts seats.
$stateTimes = [];   // date => [state => list of [start, end] tuples]
$dayFlags   = [];   // date => [state => true]  (fast day-level precedence)
$seatsUsed  = [];   // workspace date => confirmed booking guest count (hours)
$rangeLabels = [];  // date => list of inclusive-range rows covering that date
$weekdayStates = []; // weekday index (1=Mon..7=Sun) => state => true
$selectedVenue = null;
foreach ($venues as $v) {
    if ((int) $v['id'] === $selectedVenueId) {
        $selectedVenue = $v;
        break;
    }
}

// Seat-based is the workspace key; 20 seats when capacity is NULL. A hall with
// a capacity set stays an exclusive whole-day space.
$isSeatedVenue = $selectedVenue !== null && (string) ($selectedVenue['key'] ?? '') === 'workspace';
$seatCapacity  = $isSeatedVenue
    ? (($selectedVenue['capacity'] !== null && (int) $selectedVenue['capacity'] > 0)
        ? (int) $selectedVenue['capacity'] : 20)
    : 0;
$holdExpires = [];   // whole-day held date => earliest hold limit (string|null)
$seatTotals  = [];   // workspace date => [total, left] from the day-state helper

try {
    if ($selectedVenueId > 0) {
        $from = $monthStart->format('Y-m-d');
        $to   = $monthEnd->format('Y-m-d');

        // Consuming bookings (paid or live-held) plus enquiries in one read,
        // EXPANDED across their inclusive range: a booking that starts before
        // this month (or ends after it) still shows on every interior date.
        // booking_end_date NULL = legacy single day.
        $bStmt = $pdo->prepare(
            'SELECT `id`, `reference`, `booking_date`, `booking_end_date`, `start_time`, `end_time`,'
            . ' `status`, `hold_expires_at`, `guests`, `package_key`, `package_label`'
            . ' FROM `bookings`'
            . " WHERE `venue_id` = :v"
            . " AND `status` IN ('paid', 'confirmed', 'new', 'reviewing')"
            . ' AND `booking_date` <= :to'
            . ' AND COALESCE(`booking_end_date`, `booking_date`) >= :from'
            . ' ORDER BY `booking_date` ASC, `id` ASC'
        );
        $bStmt->execute([':v' => $selectedVenueId, ':from' => $from, ':to' => $to]);
        $now = new DateTimeImmutable('now');
        foreach ($bStmt->fetchAll() as $row) {
            $rowStart = (string) ($row['booking_date'] ?? '');
            if ($rowStart === '') {
                continue;
            }
            $rowEnd = $row['booking_end_date'] !== null && $row['booking_end_date'] !== ''
                ? (string) $row['booking_end_date'] : $rowStart;
            if ($rowEnd < $rowStart) {
                $rowEnd = $rowStart; // defensive: never negative span
            }
            $status = (string) ($row['status'] ?? '');
            $hold   = $row['hold_expires_at'] !== null ? (string) $row['hold_expires_at'] : null;
            $slot   = [
                substr((string) $row['start_time'], 0, 5),
                substr((string) $row['end_time'], 0, 5),
            ];
            $consuming = $status === 'paid'
                || ($status === 'confirmed' && ($hold === null || new DateTimeImmutable($hold) > $now));
            $isPackage = isset($row['package_key']) && $row['package_key'] !== null && (string) $row['package_key'] !== '';

            // Expand the inclusive range to the visible days only.
            $cursor = new DateTimeImmutable(max($rowStart, $from));
            $last   = new DateTimeImmutable(min($rowEnd, $to));
            $rangeInfo = [
                'id'        => (int) ($row['id'] ?? 0),
                'reference' => (string) ($row['reference'] ?? ''),
                'start'     => $rowStart,
                'end'       => $rowEnd,
                'guests'    => max(0, (int) ($row['guests'] ?? 0)),
                'status'    => $status,
                'package'   => $isPackage ? (string) ($row['package_label'] ?? $row['package_key']) : '',
            ];
            while ($cursor <= $last) {
                $d = $cursor->format('Y-m-d');

                // Live-consuming bookings: helper decides for exclusive spaces;
                // seat tally is kept per day so a day shows seats until full.
                if ($consuming) {
                    if ($isSeatedVenue) {
                        $seatsUsed[$d] = ($seatsUsed[$d] ?? 0) + max(0, (int) ($row['guests'] ?? 0));
                    }
                    $stateTimes[$d]['booked'][] = $slot; // final state re-derived below
                } else {
                    $dayFlags[$d]['requested'] = true;
                    $stateTimes[$d]['requested'][] = $slot;
                }
                // Range labels so interior dates are never hidden.
                $rangeLabels[$d][] = $rangeInfo;
                $cursor = $cursor->modify('+1 day');
            }
        }

        // Classify each visible day through the frozen helper (defensive call).
        $cursor = $monthStart;
        while ($cursor <= $monthEnd) {
            $iso = $cursor->format('Y-m-d');
            $state = null;
            try {
                if (function_exists('drade_venue_day_state')) {
                    $dayInfo = drade_venue_day_state($selectedVenueId, $iso);
                    $state = isset($dayInfo['state']) ? (string) $dayInfo['state'] : null;
                }
            } catch (Throwable $e) {
                drade_log_error('availability day_state failed: ' . $e->getMessage());
            }
            // Keep the helper's real seat figures for workspace days.
            if (isset($dayInfo) && isset($dayInfo['seats_total']) && $dayInfo['seats_total'] !== null) {
                $seatTotals[$iso] = [(int) $dayInfo['seats_total'], max(0, (int) ($dayInfo['seats_left'] ?? 0))];
            }
            if ($state === null) {
                // Fallback: same rules from the rows read above.
                if ($isSeatedVenue) {
                    $state = ($seatsUsed[$iso] ?? 0) >= $seatCapacity ? 'booked' : 'open';
                } else {
                    $state = !empty($stateTimes[$iso]['booked']) ? 'booked' : 'open';
                }
            }
            if ($state === 'booked' && $isSeatedVenue && ($seatsUsed[$iso] ?? 0) < $seatCapacity) {
                $state = 'open'; // partial seat use leaves the workspace available
            }
            if ($state === 'booked') {
                $dayFlags[$iso]['booked'] = true;
            } elseif ($state === 'held') {
                // Whole-day space with live holds only: show Held separately.
                $dayFlags[$iso]['held'] = true;
                $holdExpires[$iso] = isset($dayInfo['hold_expires_at']) ? $dayInfo['hold_expires_at'] : null;
            }
            $weekdayStates[(int) $cursor->format('N')][$state] = true;
            $cursor = $cursor->modify('+1 day');
        }

        // Staff blocks win over everything.
        $kStmt = $pdo->prepare(
            'SELECT `block_date`, `start_time`, `end_time`, `reason` FROM `availability_blocks`'
            . ' WHERE `venue_id` = :v AND `block_date` BETWEEN :from AND :to'
        );
        $kStmt->execute([':v' => $selectedVenueId, ':from' => $from, ':to' => $to]);
        foreach ($kStmt->fetchAll() as $row) {
            $d = (string) ($row['block_date'] ?? '');
            if ($d === '') {
                continue;
            }
            $s = $row['start_time'] !== null ? substr((string) $row['start_time'], 0, 5) : null;
            $e = $row['end_time'] !== null ? substr((string) $row['end_time'], 0, 5) : null;
            $dayFlags[$d]['blocked'] = true;
            $stateTimes[$d]['blocked'][] = [$s, $e, (string) ($row['reason'] ?? '')];
            $weekdayStates[(int) (new DateTimeImmutable($d))->format('N')]['blocked'] = true;
        }
    }
} catch (Throwable $e) {
    drade_log_error('availability status derivation failed: ' . $e->getMessage());
}

/**
 * Derive one date's state with the spec precedence.
 * Blocked > Booked > Held > Requested > Available; workspace days also read
 * the helper's seat state so a part-full day stays Available.
 */
$dayStatus = static function (string $date) use ($dayFlags): string {
    foreach (['blocked', 'booked', 'held', 'requested'] as $state) {
        if (!empty($dayFlags[$date][$state])) {
            return $state;
        }
    }
    return 'available';
};

// Whole hours left on a live hold, for the "Held · Nh left" label (>0 only).
$holdHoursLeft = static function (?string $expires): int {
    if ($expires === null || $expires === '') {
        return 0;
    }
    $ts = strtotime($expires);
    if ($ts === false) {
        return 0;
    }
    return max(0, (int) ceil(($ts - time()) / 3600));
};

// weekday index => shown state, using the same precedence as a single day.
$weekdayStatus = static function (int $n) use ($weekdayStates): string {
    foreach (['blocked', 'booked', 'held', 'requested'] as $state) {
        if (!empty($weekdayStates[$n][$state])) {
            return $state;
        }
    }
    return 'available';
};

// Build the 7-column month grid, Monday-first, with leading/trailing padding
// cells from the neighbouring months (rendered dim and non-interactive).
$gridStart = $monthStart->modify(
    ($monthStart->format('N') === '1' ? 'monday' : 'last monday')
);
$daysInMonth = (int) $monthEnd->format('j');
$leading     = (int) $gridStart->diff($monthStart)->days;
$totalCells  = (int) (ceil(($leading + $daysInMonth) / 7) * 7);

$calendarCells = [];
for ($i = 0; $i < $totalCells; $i++) {
    $cellDate = $gridStart->modify('+' . $i . ' day');
    $calendarCells[] = [
        'date'     => $cellDate,
        'in_month' => $cellDate >= $monthStart && $cellDate <= $monthEnd,
        'today'    => $cellDate->format('Y-m-d') === $today->format('Y-m-d'),
    ];
}

$statusLabels = [
    'available' => 'Available',
    'requested' => 'Requested',
    'held'      => 'Held',
    'booked'    => 'Booked',
    'blocked'   => 'Blocked',
];

// Month caption label for one date: exclusive spaces say whole-day; seats say taken/total.
$dayLabel = static function (string $iso, string $state) use ($isSeatedVenue, $seatCapacity, $seatsUsed, $statusLabels, $holdExpires, $holdHoursLeft): string {
    if ($isSeatedVenue) {
        $taken = min($seatCapacity, max(0, (int) ($seatsUsed[$iso] ?? 0)));
        return $taken . ' / ' . $seatCapacity . ' taken';
    }
    if ($state === 'held') {
        // Whole-day held day carries the hours left on its live hold.
        $hrs = $holdHoursLeft($holdExpires[$iso] ?? null);
        return $hrs > 0 ? 'Held · ' . $hrs . 'h left' : 'Held';
    }
    return $statusLabels[$state] ?? $statusLabels['available'];
};

// Labels for calendar dots: strongest-first, up to 3 per day (spec 1.8).
function drade_cal_dots(string $status, array $labels): array
{
    // v2.4 helper: dots encode state without relying on colour alone (aria-label).
    $order = ['blocked', 'booked', 'held', 'requested', 'available'];
    $out = [];
    foreach ($order as $key) {
        if ($key === $status) {
            $out[] = ['class' => $key, 'label' => $labels[$key]];
            if (count($out) >= 3) {
                break;
            }
        }
    }
    return $out;
}

// Helper: build a month-nav link keeping the venue selection.
function drade_avail_url(string $base, array $params): string
{
    // v2 helper: compose escaped query-string links for nav + form prefill.
    $parts = [];
    foreach ($params as $k => $v) {
        if ($v !== null && $v !== '') {
            $parts[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
        }
    }
    return $base . ($parts !== [] ? '?' . implode('&amp;', $parts) : '');
}

$monthLabel = $monthStart->format('F Y');
$prevUrl    = drade_avail_url('availability.php', ['venue' => $selectedVenueId ?: null, 'month' => $prevMonth->format('Y-m')]);
$nextUrl    = drade_avail_url('availability.php', ['venue' => $selectedVenueId ?: null, 'month' => $nextMonth->format('Y-m')]);
$todayUrl   = drade_avail_url('availability.php', ['venue' => $selectedVenueId ?: null, 'month' => $today->format('Y-m'), 'day' => $today->format('Y-m-d')]);

$adminTitle  = 'Availability';
$adminActive = 'availability';
require __DIR__ . '/partials/header.php';
?>

<?php if ($flashSuccess !== ''): ?>
  <div class="notice success" role="status"><?= drade_h($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="notice error" role="alert"><?= drade_h($flashError) ?></div>
<?php endif; ?>

<!-- v2: venue selector drives calendar + slot + editor state -->
<section class="panel-card" aria-labelledby="avail-calendar-heading">
  <p class="settings-note">Daily availability updates automatically from bookings and payment holds. This calendar is read-only. Existing blocks remain reflected in the calendar.</p>
  <div class="cal-toolbar">
    <form method="get" action="availability.php" data-filter-form>
      <label>Space
        <select name="venue" data-filter-auto>
          <?php foreach ($venues as $venue): ?>
            <option value="<?= drade_h((string) (int) $venue['id']) ?>"<?= (int) $venue['id'] === $selectedVenueId ? ' selected' : '' ?>>
              <?= drade_h((string) $venue['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </label>
      <noscript><button class="btn btn-outline" type="submit">Show</button></noscript>
    </form>
  </div>

  <div class="calendar">
    <div class="calendar-head">
      <h2 class="calendar-title" id="avail-calendar-heading"><?= drade_h($monthLabel) ?></h2>
      <div class="cal-nav">
        <a href="<?= $prevUrl ?>" aria-label="Previous month">&larr;</a>
        <a href="<?= $todayUrl ?>" aria-label="Go to today">Today</a>
        <a href="<?= $nextUrl ?>" aria-label="Next month">&rarr;</a>
      </div>
    </div>

    <div class="calendar-grid" role="grid" aria-label="Availability calendar for <?= drade_h($monthLabel) ?>">
      <?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $dow): ?>
        <div class="cal-dow" role="columnheader"><?= drade_h($dow) ?></div>
      <?php endforeach; ?>

      <?php foreach ($calendarCells as $cell): ?>
        <?php
          $cellDate = $cell['date'];
          $iso      = $cellDate->format('Y-m-d');
          $inMonth  = $cell['in_month'];
          $status   = $inMonth ? $dayStatus($iso) : 'available';
          $dots     = $inMonth ? drade_cal_dots($status, $statusLabels) : [];
          $seatTaken = $isSeatedVenue && $inMonth ? min($seatCapacity, max(0, (int) ($seatsUsed[$iso] ?? 0))) : 0;
          $cellUrl  = drade_avail_url('availability.php', ['venue' => $selectedVenueId ?: null, 'month' => $monthStart->format('Y-m'), 'day' => $iso]);
          $classes  = 'cal-day' . ($inMonth ? '' : ' is-out') . ($cell['today'] ? ' is-today' : '');
        ?>
        <div class="cal-cell" role="gridcell">
          <?php if ($inMonth): ?>
            <a class="<?= drade_h($classes) ?>" href="<?= $cellUrl ?>"
               aria-label="<?= drade_h($cellDate->format('j F Y') . ' — ' . $dayLabel($iso, $status)) ?>"
               aria-current="<?= $cell['today'] ? 'date' : 'false' ?>">
              <span><?= drade_h($cellDate->format('j')) ?></span>
              <?php if ($isSeatedVenue): ?>
                <span class="cal-seats"><?= drade_h((string) $seatTaken) ?> / <?= drade_h((string) $seatCapacity) ?></span>
              <?php endif; ?>
              <span class="cal-dots">
                <?php foreach ($dots as $dot): ?>
                  <span class="cal-dot <?= drade_h($dot['class']) ?>" role="img" aria-label="<?= drade_h($dot['label']) ?>"></span>
                <?php endforeach; ?>
              </span>
            </a>
          <?php else: ?>
            <div class="<?= drade_h($classes) ?>" aria-hidden="true">
              <span><?= drade_h($cellDate->format('j')) ?></span>
            </div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>

    <!-- Legend: seats taken/total for weekday averages, then day states with text -->
    <div class="legend" aria-label="Status legend">
      <span class="legend-item"><span class="legend-swatch available" aria-hidden="true"></span>Available</span>
      <span class="legend-item"><span class="legend-swatch requested" aria-hidden="true"></span>Requested — enquiry, does not block</span>
      <?php if (!$isSeatedVenue): ?>
        <span class="legend-item"><span class="legend-swatch held" aria-hidden="true"></span>Held — confirmed, awaiting payment</span>
      <?php endif; ?>
      <span class="legend-item"><span class="legend-swatch booked" aria-hidden="true"></span><?= $isSeatedVenue ? 'Booked — all seats taken' : 'Booked — whole day paid' ?></span>
      <span class="legend-item"><span class="legend-swatch blocked" aria-hidden="true"></span>Blocked</span>
    </div>

    <?php if ($selectedDay !== ''): ?>
      <div class="slots-inline" aria-labelledby="avail-day-heading">
        <h3 id="avail-day-heading">Day overview &mdash; <?= drade_h($selectedDay) ?></h3>
        <?php $selectedState = $dayStatus($selectedDay); ?>
        <p><strong><?= drade_h($statusLabels[$selectedState] ?? 'Available') ?></strong></p>
        <?php if ($isSeatedVenue): ?>
          <?php
            $total = $seatTotals[$selectedDay][0] ?? $seatCapacity;
            $left = $seatTotals[$selectedDay][1] ?? max(0, $seatCapacity - (int) ($seatsUsed[$selectedDay] ?? 0));
          ?>
          <p><?= (int) ($total - $left) ?> / <?= (int) $total ?> seats taken for the day. <?= (int) $left ?> seats remaining.</p>
        <?php else: ?>
          <p>Bookings for this space cover the whole day. A live payment hold reserves the date temporarily; verified payment secures it.</p>
        <?php endif; ?>
        <?php $dayRanges = $rangeLabels[$selectedDay] ?? []; ?>
        <?php if ($dayRanges !== []): ?>
          <div class="avail-ranges">
            <h4 class="booking-card-title">Bookings covering this date (inclusive ranges)</h4>
            <ul class="avail-range-list">
              <?php foreach ($dayRanges as $rng): ?>
                <?php
                  $rngRange = drade_inclusive_range($rng['start'], $rng['end']);
                  $rngDays  = $rngRange !== null ? $rngRange['days'] : 1;
                  $rngSpan  = $rng['start'] === $rng['end'] ? $rng['start'] : $rng['start'] . ' → ' . $rng['end'];
                ?>
                <li>
                  <a href="booking.php?id=<?= (int) $rng['id'] ?>"><?= drade_h($rng['reference']) ?></a>
                  &middot; <?= drade_h($rngSpan) ?> (<?= (int) $rngDays ?> days)
                  &middot; <?= drade_h($rng['status']) ?>
                  <?php if ($isSeatedVenue): ?>&middot; <?= (int) $rng['guests'] ?> seat(s)<?php endif; ?>
                  <?php if ($rng['package'] !== ''): ?>&middot; <span class="badge badge-gold"><?= drade_h($rng['package']) ?></span><?php endif; ?>
                </li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endif; ?>
        <p class="help">Availability updates automatically from bookings. Bookings that span several days are counted on every date in their range. Use the booking record to cancel a booking or release a hold.</p>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php require __DIR__ . '/partials/footer.php'; ?>
