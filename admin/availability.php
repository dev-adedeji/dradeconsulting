<?php
/**
 * Drade Consulting - admin availability blocks (Admin v2).
 *
 * Lists block-out records and lets staff add or remove them. A block with no
 * start/end times covers the whole day. All writes are POST + CSRF and follow
 * the redirect-after-post pattern with a flash notice.
 *
 * Admin v2 adds a month calendar, a per-day slot grid, and an Edit Availability
 * panel. Day status is Blocked > Booked > Held > Requested > Available, derived
 * via drade_venue_day_state(): hall/outdoor are exclusive whole days (Held when
 * just live holds, Booked when paid); workspace counts seats. All GET state
 * lives in the query string (month, venue, day) so prev/next navigation works.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';

$admin = drade_require_admin();
$pdo   = drade_db();

// Build the redirect target preserving the current GET view state (PRG).
// New v2 helper: keeps calendar/month/day/venue after a POST redirect.
$redirectTarget = 'availability.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!drade_csrf_check()) {
        $_SESSION['flash_error'] = 'Your session expired. Please try again.';
        header('Location: availability.php');
        exit;
    }

    $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';

    try {
        if ($action === 'add') {
            $venueId = isset($_POST['venue_id']) ? (int) $_POST['venue_id'] : 0;
            $date    = isset($_POST['date']) && is_string($_POST['date']) ? trim($_POST['date']) : '';
            $start   = isset($_POST['start']) && is_string($_POST['start']) ? trim($_POST['start']) : '';
            $end     = isset($_POST['end']) && is_string($_POST['end']) ? trim($_POST['end']) : '';
            $reason  = isset($_POST['reason']) && is_string($_POST['reason'])
                ? drade_sanitize_text($_POST['reason'], 160) : '';

            // Validate venue against the real list.
            $validVenue = false;
            foreach (drade_available_venues(false) as $venue) {
                if ((int) $venue['id'] === $venueId) {
                    $validVenue = true;
                    break;
                }
            }

            $errors = [];
            if (!$validVenue) {
                $errors[] = 'Choose a valid space.';
            }
            if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $errors[] = 'Choose a valid date.';
            }

            // Both empty => whole day. Otherwise both must be valid and ordered.
            $hasStart = ($start !== '');
            $hasEnd   = ($end !== '');
            if ($hasStart !== $hasEnd) {
                $errors[] = 'Provide both a start and end time, or leave both blank for a whole day.';
            }
            if ($hasStart && $hasEnd) {
                if (!drade_valid_time($start) || !drade_valid_time($end)) {
                    $errors[] = 'Times must use 24-hour HH:MM format.';
                } elseif (!drade_time_lt($start, $end)) {
                    $errors[] = 'The end time must be after the start time.';
                }
            }

            if ($errors !== []) {
                $_SESSION['flash_error'] = implode(' ', $errors);
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO `availability_blocks`'
                    . ' (`venue_id`, `block_date`, `start_time`, `end_time`, `reason`, `created_by`)'
                    . ' VALUES (:venue_id, :block_date, :start_time, :end_time, :reason, :created_by)'
                );
                $stmt->execute([
                    ':venue_id'   => $venueId,
                    ':block_date' => $date,
                    ':start_time' => $hasStart ? $start : null,
                    ':end_time'   => $hasEnd ? $end : null,
                    ':reason'     => $reason !== '' ? $reason : null,
                    ':created_by' => (string) ($admin['email'] ?? ''),
                ]);
                $_SESSION['flash_success'] = 'Availability block added.';
                // Audit the new block; fail-safe so adding never breaks.
                drade_audit(
                    'block_add',
                    'availability_block',
                    (int) $pdo->lastInsertId(),
                    (string) $venueId . ' ' . $date . ($hasStart ? ' ' . $start . '-' . $end : ' whole day')
                );
                // v2: return to the day view the editor was working on.
                $redirectTarget = 'availability.php?venue=' . $venueId . '&day=' . $date;
            }
        } elseif ($action === 'delete') {
            // Removing blocks is admin-only; adding stays open to staff.
            drade_require_admin_role('admin');
            $blockId = isset($_POST['block_id']) ? (int) $_POST['block_id'] : 0;
            if ($blockId > 0) {
                // Read the block first so the audit row records what was removed.
                $lookup = $pdo->prepare(
                    'SELECT `block_date`, `start_time`, `end_time`'
                    . ' FROM `availability_blocks` WHERE `id` = :id'
                );
                $lookup->execute([':id' => $blockId]);
                $removed = $lookup->fetch() ?: null;

                $stmt = $pdo->prepare('DELETE FROM `availability_blocks` WHERE `id` = :id');
                $stmt->execute([':id' => $blockId]);
                if ($removed !== null) {
                    $rDate  = (string) ($removed['block_date'] ?? '');
                    $rStart = (string) ($removed['start_time'] ?? '');
                    $rEnd   = (string) ($removed['end_time'] ?? '');
                    // Audit the removal; fail-safe so deleting still succeeds.
                    drade_audit(
                        'block_delete',
                        'availability_block',
                        $blockId,
                        $rDate . ($rStart === '' || $rEnd === '' ? ' whole day' : ' ' . substr($rStart, 0, 5) . '-' . substr($rEnd, 0, 5))
                    );
                }
                $_SESSION['flash_success'] = 'Availability block removed.';
            } else {
                $_SESSION['flash_error'] = 'Invalid block.';
            }
        }
    } catch (Throwable $e) {
        drade_log_error('availability action failed: ' . $e->getMessage());
        $_SESSION['flash_error'] = 'That action could not be completed. Please try again.';
    }

    header('Location: ' . $redirectTarget);
    exit;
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

        // Consuming bookings (paid or live-held) plus enquiries in one read.
        $bStmt = $pdo->prepare(
            'SELECT `booking_date`, `start_time`, `end_time`, `status`, `hold_expires_at`, `guests`'
            . ' FROM `bookings`'
            . " WHERE `venue_id` = :v"
            . " AND `status` IN ('paid', 'confirmed', 'new', 'reviewing')"
            . ' AND `booking_date` BETWEEN :from AND :to'
        );
        $bStmt->execute([':v' => $selectedVenueId, ':from' => $from, ':to' => $to]);
        $now = new DateTimeImmutable('now');
        foreach ($bStmt->fetchAll() as $row) {
            $d = (string) ($row['booking_date'] ?? '');
            if ($d === '') {
                continue;
            }
            $status = (string) ($row['status'] ?? '');
            $hold   = $row['hold_expires_at'] !== null ? (string) $row['hold_expires_at'] : null;
            $slot   = [
                substr((string) $row['start_time'], 0, 5),
                substr((string) $row['end_time'], 0, 5),
            ];

            // Live-consuming bookings: helper decides for exclusive spaces; seat
            // tally is kept locally so a day shows seats until it is full.
            $consuming = $status === 'paid'
                || ($status === 'confirmed' && ($hold === null || new DateTimeImmutable($hold) > $now));
            if ($consuming) {
                if ($isSeatedVenue) {
                    $seatsUsed[$d] = ($seatsUsed[$d] ?? 0) + max(0, (int) ($row['guests'] ?? 0));
                }
                $stateTimes[$d]['booked'][] = $slot; // hours only; final state re-derived below
            } else {
                $dayFlags[$d]['requested'] = true;
                $stateTimes[$d]['requested'][] = $slot;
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

// ---- v2.4: hourly slot grid for the selected day (08:00-20:00) ------------
// Each hour takes its own state from the interval lists above. Exclusive
// spaces that are booked for the whole day show every slot as Booked.
$slotStartHour = 8;
$slotEndHour   = 20;
$slots         = [];
$nowSlot       = new DateTimeImmutable('now');
if ($selectedDay !== '') {
    // Whole-day spaces: a consuming booking takes the entire day (§4.5).
    $exclusiveState = !$isSeatedVenue ? $dayStatus($selectedDay) : 'available';
    $exclusiveTaken = in_array($exclusiveState, ['booked', 'held'], true);

    for ($h = $slotStartHour; $h < $slotEndHour; $h++) {
        $slotBegin  = sprintf('%02d:00', $h);
        $slotFinish = sprintf('%02d:00', $h + 1);

        // Hour-level state: strongest interval covering this hour wins.
        $state = 'available';
        if ($exclusiveTaken) {
            $state = $exclusiveState; // whole day reads Booked or Held
        } else {
            foreach (['blocked', 'booked', 'held', 'requested'] as $candidate) {
                if (empty($stateTimes[$selectedDay][$candidate])) {
                    continue;
                }
                foreach ($stateTimes[$selectedDay][$candidate] as $iv) {
                    [$ivS, $ivE] = $iv;
                    // Whole-day block (null times) covers every hour.
                    if ($ivS === null || $ivE === null) {
                        $state = $candidate;
                        break 2;
                    }
                    if ($ivS < $slotFinish && $ivE > $slotBegin) {
                        $state = $candidate;
                        break 2;
                    }
                }
            }
        }

        $slots[] = [
            'start'     => $slotBegin,
            'end'       => $slotFinish,
            'state'     => $state,
            'remaining' => $state === 'held'
                ? $holdHoursLeft($holdExpires[$selectedDay] ?? null) : null,
        ];
    }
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

// Drawer opens server-side on ?block=1 or ?start=&end= (deep link / no-JS fallback).
$blockOpen    = isset($_GET['block']) && (string) $_GET['block'] === '1';
$prefillStart = isset($_GET['start']) && is_string($_GET['start']) ? $_GET['start'] : '';
$prefillEnd   = isset($_GET['end']) && is_string($_GET['end']) ? $_GET['end'] : '';
if ($prefillStart !== '' || $prefillEnd !== '') {
    $blockOpen = true;
}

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
  <!-- Toolbar: pick a space (auto-submits with JS, needs Show without JS) + block time -->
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
    <!-- Block time opens the drawer; without JS it falls back to the inline form link -->
    <button class="btn btn-sm" type="button" data-modal-open="#modal-block">Block time</button>
    <noscript><a class="btn btn-outline btn-sm" href="availability.php?venue=<?= drade_h((string) (int) $selectedVenueId) ?>&amp;block=1">Block time</a></noscript>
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
      <!-- v2: slots live inside the same calendar card; click a slot to open the block drawer -->
      <div class="slots-inline" aria-labelledby="avail-slots-heading">
        <div class="slots-head">
          <h3 class="slots-title" id="avail-slots-heading">Slots — <?= drade_h($selectedDay) ?></h3>
          <?php if ($isSeatedVenue): ?>
            <!-- Workspace: per-seat capacity shown for the selected day. -->
            <?php
              $selTotal = $seatTotals[$selectedDay][0] ?? $seatCapacity;
              $selLeft  = $seatTotals[$selectedDay][1] ?? max(0, $seatCapacity - (int) ($seatsUsed[$selectedDay] ?? 0));
            ?>
            <span class="slots-seats">
              <?= drade_h((string) max(0, $selTotal - $selLeft)) ?> / <?= drade_h((string) $selTotal) ?> taken
            </span>
          <?php endif; ?>
          <a class="btn btn-outline btn-sm" href="<?= drade_avail_url('availability.php', ['venue' => $selectedVenueId ?: null, 'month' => $monthStart->format('Y-m'), 'day' => $selectedDay, 'block' => '1']) ?>">Block whole day</a>
        </div>
        <div class="slot-grid">
          <?php foreach ($slots as $slot): ?>
            <?php
              $slotLabel = $statusLabels[$slot['state']] ?? $statusLabels['available'];
              // Held slots show hours left on the live hold beside the label.
              $slotRemaining = ($slot['state'] === 'held' && (int) ($slot['remaining'] ?? 0) > 0)
                  ? 'Held · ' . (int) $slot['remaining'] . 'h left'
                  : '';
              // Whole-day spaces report a consuming booking as booked/held all day.
              $slotAria  = $slotRemaining !== '' ? $slotRemaining : $slotLabel;
              // Slot links carry modal prefill hooks; href stays the no-JS fallback.
              $slotUrl   = drade_avail_url('availability.php', [
                  'venue' => $selectedVenueId ?: null,
                  'month' => $monthStart->format('Y-m'),
                  'day'   => $selectedDay,
                  'start' => $slot['start'],
                  'end'   => $slot['end'],
              ]);
            ?>
            <a class="slot <?= drade_h($slot['state']) ?>" href="<?= $slotUrl ?>"
               data-modal-open="#modal-block"
               data-modal-date="<?= drade_h($selectedDay) ?>"
               data-modal-start="<?= drade_h($slot['start']) ?>"
               data-modal-end="<?= drade_h($slot['end']) ?>"
               aria-label="<?= drade_h($slot['start'] . ' to ' . $slot['end'] . ' — ' . $slotAria) ?>">
              <span class="slot-time"><?= drade_h($slot['start']) ?>&ndash;<?= drade_h($slot['end']) ?></span>
              <span class="slot-state"><?= drade_h($slotLabel) ?></span>
              <?php if ($slotRemaining !== ''): ?>
                <span class="slot-remaining"><?= drade_h($slotRemaining) ?></span>
              <?php endif; ?>
            </a>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>
  </div>
</section>

<!-- v2: block editor is now a drawer; opens on ?block=1 or ?start=&end= (server-rendered) -->
<div class="modal is-drawer<?= $blockOpen ? ' is-open' : '' ?>" id="modal-block">
  <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="modal-block-title">
    <div class="modal-head">
      <h2 class="modal-title" id="modal-block-title">Block time</h2>
      <button class="modal-close" type="button" data-modal-close aria-label="Close dialog"><?= drade_icon('x', 16) ?></button>
    </div>
    <p class="modal-intro">Block a whole day, or a specific time range. Leave both times blank for a whole day.</p>
    <div class="modal-body">
      <!-- Same add form field names/CSRF/action; posts to the existing add handler -->
      <form method="post" action="availability.php" class="record-block-form space-editor">
        <?= drade_csrf_field() ?>
        <input type="hidden" name="action" value="add">
        <label>Space
          <select name="venue_id" required>
            <option value="">Choose a space</option>
            <?php foreach ($venues as $venue): ?>
              <option value="<?= drade_h((string) (int) $venue['id']) ?>"<?= (int) $venue['id'] === $selectedVenueId ? ' selected' : '' ?>><?= drade_h((string) $venue['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Date
          <input type="date" name="date" required value="<?= drade_h($selectedDay) ?>">
        </label>
        <div class="form-row-2">
          <label>Start (optional)
            <input type="time" name="start" value="<?= drade_h($prefillStart) ?>">
          </label>
          <label>End (optional)
            <input type="time" name="end" value="<?= drade_h($prefillEnd) ?>">
          </label>
        </div>
        <label>Reason
          <input type="text" name="reason" maxlength="160" placeholder="e.g. Private event">
        </label>
        <p class="help">Leave both times blank to block the whole day.</p>
        <div class="modal-actions">
          <button class="btn" type="submit">Add block</button>
        </div>
      </form>
    </div>
  </div>
</div>

<?php if ($blocks === []): ?>
  <!-- Clearer empty state with a hint -->
  <div class="empty">
    <i aria-hidden="true">&#9671;</i>
    <strong>No availability blocks yet.</strong>
    <span>Blocked dates appear here as soon as you add one above.</span>
  </div>
<?php else: ?>
  <!-- v2: compact block list replaces the large record cards -->
  <section class="panel-card" aria-labelledby="avail-blocks-heading">
    <h2 class="panel-card-title" id="avail-blocks-heading">Blocked times</h2>
    <div class="block-rows">
      <?php foreach ($blocks as $block): ?>
        <?php
          $start = (string) ($block['start_time'] ?? '');
          $end   = (string) ($block['end_time'] ?? '');
          $label = ($start === '' || $end === '') ? 'Whole day' : (substr($start, 0, 5) . ' – ' . substr($end, 0, 5));
          $reason = (string) ($block['reason'] ?? '');
        ?>
        <div class="block-row">
          <div class="block-row-main">
            <span class="block-when"><?= drade_h((string) ($block['block_date'] ?? '')) ?> &middot; <?= drade_h($label) ?></span>
            <span class="block-reason"><?= drade_h((string) ($block['venue_name'] ?? '')) ?><?= $reason !== '' ? ' — ' . drade_h($reason) : '' ?></span>
          </div>
          <form method="post" action="availability.php" data-confirm="Remove this availability block?">
            <?= drade_csrf_field() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="block_id" value="<?= drade_h((string) (int) $block['id']) ?>">
            <button class="btn btn-outline btn-sm" type="submit">Remove</button>
          </form>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
<?php endif; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
