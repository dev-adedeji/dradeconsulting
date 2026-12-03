<?php
/**
 * Drade Consulting - admin availability blocks (Admin v2).
 *
 * Lists block-out records and lets staff add or remove them. A block with no
 * start/end times covers the whole day. All writes are POST + CSRF and follow
 * the redirect-after-post pattern with a flash notice.
 *
 * Admin v2 adds a month calendar, a per-day slot grid, and an Edit Availability
 * panel. Day status uses the five-state model (spec 1.8): Blocked > Booked >
 * Held > Requested > Available, derived from bookings (paid, confirmed-in-hold,
 * new/reviewing) and availability_blocks. All GET state lives in the query
 * string (month, venue, day) so prev/next navigation works without JS.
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
                // v2: return to the day view the editor was working on.
                $redirectTarget = 'availability.php?venue=' . $venueId . '&day=' . $date;
            }
        } elseif ($action === 'delete') {
            $blockId = isset($_POST['block_id']) ? (int) $_POST['block_id'] : 0;
            if ($blockId > 0) {
                $stmt = $pdo->prepare('DELETE FROM `availability_blocks` WHERE `id` = :id');
                $stmt->execute([':id' => $blockId]);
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

// ---- v2.3: derive five-state status from bookings + blocks -----------------
// One batched, prepared pass over the visible month for the selected venue.
// State intervals keyed by state: blocked > booked > held > requested.
$stateTimes = [];   // date => [state => list of [start, end] tuples]
$dayFlags   = [];   // date => [state => true]  (fast day-level precedence)

try {
    if ($selectedVenueId > 0) {
        $from = $monthStart->format('Y-m-d');
        $to   = $monthEnd->format('Y-m-d');

        // Blocking + soft bookings in one prepared read; status decides meaning.
        // paid => booked (permanent); confirmed within hold => held; new/reviewing => requested.
        $bStmt = $pdo->prepare(
            'SELECT `booking_date`, `start_time`, `end_time`, `status`, `hold_expires_at`'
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

            if ($status === 'paid') {
                $state = 'booked';
            } elseif ($status === 'confirmed'
                && ($hold === null || new DateTimeImmutable($hold) > $now)) {
                $state = 'held';
            } elseif ($status === 'confirmed') {
                // Expired hold: auto-released on read, contributes nothing.
                continue;
            } else {
                $state = 'requested';
            }

            $dayFlags[$d][$state] = true;
            $stateTimes[$d][$state][] = [
                substr((string) $row['start_time'], 0, 5),
                substr((string) $row['end_time'], 0, 5),
            ];
        }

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
        }
    }
} catch (Throwable $e) {
    drade_log_error('availability status derivation failed: ' . $e->getMessage());
}

/**
 * Derive one date's state with the spec precedence.
 * Blocked > Booked > Held > Requested > Available (spec 1.1/1.8).
 */
$dayStatus = static function (string $date) use ($dayFlags): string {
    foreach (['blocked', 'booked', 'held', 'requested'] as $state) {
        if (!empty($dayFlags[$date][$state])) {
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

// ---- v2.3: hourly slot grid for the selected day (08:00-20:00) ------------
// Each hour takes its own five-state value from the interval lists above.
// Held hours also report remaining hold time (hold_expires_at - now).
$slotStartHour = 8;
$slotEndHour   = 20;
$slots         = [];
$nowSlot       = new DateTimeImmutable('now');
if ($selectedDay !== '') {
    // Earliest future hold expiry for this day, used for the "Nh left" label.
    $holdLeftHours = null;
    try {
        $hStmt = $pdo->prepare(
            'SELECT MIN(`hold_expires_at`) AS next_hold FROM `bookings`'
            . " WHERE `venue_id` = :v AND `booking_date` = :d"
            . " AND `status` = 'confirmed'"
            . ' AND (`hold_expires_at` IS NULL OR `hold_expires_at` > NOW())'
        );
        $hStmt->execute([':v' => $selectedVenueId, ':d' => $selectedDay]);
        $nextHold = $hStmt->fetchColumn();
        if (is_string($nextHold) && $nextHold !== '') {
            $expiresIn = $nowSlot->diff(new DateTimeImmutable($nextHold));
            $holdLeftHours = max(0, (int) ceil($expiresIn->s / 3600 + $expiresIn->i / 60 + $expiresIn->h + $expiresIn->d * 24));
        }
    } catch (Throwable $e) {
        drade_log_error('availability hold window failed: ' . $e->getMessage());
    }

    for ($h = $slotStartHour; $h < $slotEndHour; $h++) {
        $slotBegin  = sprintf('%02d:00', $h);
        $slotFinish = sprintf('%02d:00', $h + 1);

        // Hour-level state: strongest interval covering this hour wins.
        $state = 'available';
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

        $slots[] = [
            'start'     => $slotBegin,
            'end'       => $slotFinish,
            'state'     => $state,
            'remaining' => ($state === 'held' && $holdLeftHours !== null) ? $holdLeftHours : null,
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

// Labels for calendar dots: strongest-first, up to 3 per day (spec 1.8).
function drade_cal_dots(string $status, array $labels): array
{
    // v2.3 helper: dots encode state without relying on colour alone (aria-label).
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
          $cellUrl  = drade_avail_url('availability.php', ['venue' => $selectedVenueId ?: null, 'month' => $monthStart->format('Y-m'), 'day' => $iso]);
          $classes  = 'cal-day' . ($inMonth ? '' : ' is-out') . ($cell['today'] ? ' is-today' : '');
        ?>
        <div class="cal-cell" role="gridcell">
          <?php if ($inMonth): ?>
            <a class="<?= drade_h($classes) ?>" href="<?= $cellUrl ?>"
               aria-label="<?= drade_h($cellDate->format('j F Y') . ' — ' . $statusLabels[$status]) ?>"
               aria-current="<?= $cell['today'] ? 'date' : 'false' ?>">
              <span><?= drade_h($cellDate->format('j')) ?></span>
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

    <!-- Legend: five states, each with text so state is never colour-alone -->
    <div class="legend" aria-label="Status legend">
      <span class="legend-item"><span class="legend-swatch available" aria-hidden="true"></span>Available</span>
      <span class="legend-item"><span class="legend-swatch requested" aria-hidden="true"></span>Requested — enquiry, does not block</span>
      <span class="legend-item"><span class="legend-swatch held" aria-hidden="true"></span>Held — confirmed, awaiting payment, expires</span>
      <span class="legend-item"><span class="legend-swatch booked" aria-hidden="true"></span>Booked — paid</span>
      <span class="legend-item"><span class="legend-swatch blocked" aria-hidden="true"></span>Blocked</span>
    </div>

    <?php if ($selectedDay !== ''): ?>
      <!-- v2: slots live inside the same calendar card; click a slot to open the block drawer -->
      <div class="slots-inline" aria-labelledby="avail-slots-heading">
        <div class="slots-head">
          <h3 class="slots-title" id="avail-slots-heading">Slots — <?= drade_h($selectedDay) ?></h3>
          <a class="btn btn-outline btn-sm" href="<?= drade_avail_url('availability.php', ['venue' => $selectedVenueId ?: null, 'month' => $monthStart->format('Y-m'), 'day' => $selectedDay, 'block' => '1']) ?>">Block whole day</a>
        </div>
        <div class="slot-grid">
          <?php foreach ($slots as $slot): ?>
            <?php
              $slotLabel = $statusLabels[$slot['state']];
              // Held hours report the remaining hold window next to the state.
              $slotAria  = $slot['state'] === 'held' && $slot['remaining'] !== null
                  ? $slotLabel . ' - ' . $slot['remaining'] . 'h left'
                  : $slotLabel;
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
              <?php if ($slot['state'] === 'held' && $slot['remaining'] !== null): ?>
                <span class="slot-remaining">Held &middot; <?= drade_h((string) $slot['remaining']) ?>h left</span>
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
