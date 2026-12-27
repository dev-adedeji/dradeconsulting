<?php
/**
 * Drade Consulting - admin dashboard: KPI row, tabs-with-counts, booking table.
 *
 * Read-only listing. Every state change happens on booking.php. All input is
 * validated against a whitelist and every query uses prepared statements with
 * bound parameters; all output is escaped with drade_h().
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';

drade_require_admin();

$allowedStatuses = ['new', 'reviewing', 'confirmed', 'declined', 'paid', 'cancelled', 'refunded'];

// ---- Read + validate filters -----------------------------------------------
$status = isset($_GET['status']) && is_string($_GET['status']) ? strtolower(trim($_GET['status'])) : '';
// Tabs expose a virtual "pending" bucket that maps to two DB statuses.
if ($status === 'pending') {
    $status = 'pending';
} elseif (!in_array($status, $allowedStatuses, true)) {
    $status = '';
}

$q = isset($_GET['q']) && is_string($_GET['q']) ? drade_sanitize_text($_GET['q'], 100) : '';

$venueId = isset($_GET['venue']) ? (int) $_GET['venue'] : 0;

$dateFrom = isset($_GET['from']) && is_string($_GET['from']) ? trim($_GET['from']) : '';
$dateTo   = isset($_GET['to']) && is_string($_GET['to']) ? trim($_GET['to']) : '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $dateFrom = '';
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $dateTo = '';
}

$perPage = 15;
$page    = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

// ---- Build WHERE clause -----------------------------------------------------
$where  = [];
$params = [];

if ($status === 'pending') {
    // Pending tab = the two "awaiting action" statuses, still fully bound.
    $where[] = "b.`status` IN ('new','reviewing')";
} elseif ($status !== '') {
    $where[]            = 'b.`status` = :status';
    $params[':status']  = $status;
}

if ($q !== '') {
    $where[]       = '(b.`reference` LIKE :q OR b.`customer_name` LIKE :q OR b.`customer_email` LIKE :q)';
    $params[':q']  = '%' . $q . '%';
}

if ($venueId > 0) {
    $where[]          = 'b.`venue_id` = :venue_id';
    $params[':venue_id'] = $venueId;
}

if ($dateFrom !== '') {
    // Range-aware: a booking matches the From filter if any of its inclusive
    // dates falls on/after it (interior dates included).
    $where[]         = 'COALESCE(b.`booking_end_date`, b.`booking_date`) >= :date_from';
    $params[':date_from'] = $dateFrom;
}

if ($dateTo !== '') {
    $where[]       = 'b.`booking_date` <= :date_to';
    $params[':date_to'] = $dateTo;
}

$whereSql = $where === [] ? '' : (' WHERE ' . implode(' AND ', $where));

$pdo = drade_db();

// ---- KPI row: last 30d vs previous 30d (single query, bound window ends) ----
$kpi = [
    'total_cur' => 0, 'total_prev' => 0,
    'pending_cur' => 0, 'pending_prev' => 0,
    'confirmed_cur' => 0, 'confirmed_prev' => 0,
    'revenue_cur' => 0, 'revenue_prev' => 0,
];
try {
    // Windows computed in PHP (Africa/Lagos app tz), bound as Y-m-d H:i:s.
    $aFrom = (new DateTimeImmutable('today', new DateTimeZone('Africa/Lagos')))
        ->modify('-29 days')->format('Y-m-d 00:00:00');
    $aTo   = (new DateTimeImmutable('tomorrow', new DateTimeZone('Africa/Lagos')))
        ->format('Y-m-d 00:00:00');
    $bFrom = (new DateTimeImmutable('today', new DateTimeZone('Africa/Lagos')))
        ->modify('-59 days')->format('Y-m-d 00:00:00');
    $bTo   = $aFrom;

    $kpiStmt = $pdo->prepare(
        'SELECT'
        . ' SUM(CASE WHEN `created_at` >= :a_from_1 AND `created_at` < :a_to_1 THEN 1 ELSE 0 END) AS total_cur,'
        . ' SUM(CASE WHEN `created_at` >= :b_from_1 AND `created_at` < :b_to_1 THEN 1 ELSE 0 END) AS total_prev,'
        . " SUM(CASE WHEN `created_at` >= :a_from_2 AND `created_at` < :a_to_2 AND `status` IN ('new','reviewing') THEN 1 ELSE 0 END) AS pending_cur,"
        . " SUM(CASE WHEN `created_at` >= :b_from_2 AND `created_at` < :b_to_2 AND `status` IN ('new','reviewing') THEN 1 ELSE 0 END) AS pending_prev,"
        . " SUM(CASE WHEN `created_at` >= :a_from_3 AND `created_at` < :a_to_3 AND `status` = 'confirmed' THEN 1 ELSE 0 END) AS confirmed_cur,"
        . " SUM(CASE WHEN `created_at` >= :b_from_3 AND `created_at` < :b_to_3 AND `status` = 'confirmed' THEN 1 ELSE 0 END) AS confirmed_prev,"
        . " SUM(CASE WHEN `created_at` >= :a_from_4 AND `created_at` < :a_to_4 AND `status` = 'paid' THEN `amount_kobo` ELSE 0 END) AS revenue_cur,"
        . " SUM(CASE WHEN `created_at` >= :b_from_4 AND `created_at` < :b_to_4 AND `status` = 'paid' THEN `amount_kobo` ELSE 0 END) AS revenue_prev"
        . ' FROM `bookings`'
    );
    $kpiStmt->execute([
        ':a_from_1' => $aFrom, ':a_to_1' => $aTo, ':b_from_1' => $bFrom, ':b_to_1' => $bTo,
        ':a_from_2' => $aFrom, ':a_to_2' => $aTo, ':b_from_2' => $bFrom, ':b_to_2' => $bTo,
        ':a_from_3' => $aFrom, ':a_to_3' => $aTo, ':b_from_3' => $bFrom, ':b_to_3' => $bTo,
        ':a_from_4' => $aFrom, ':a_to_4' => $aTo, ':b_from_4' => $bFrom, ':b_to_4' => $bTo,
    ]);
    $kpiRow = $kpiStmt->fetch();
    if (is_array($kpiRow)) {
        foreach (array_keys($kpi) as $k) {
            $kpi[$k] = (int) ($kpiRow[$k] ?? 0);
        }
    }
} catch (Throwable $e) {
    drade_log_error('dashboard kpi failed: ' . $e->getMessage());
}

/** Delta indicator vs the previous 30 days, in plain language: a real
 * percentage when a prior period exists, "No prior period yet" when the
 * baseline is empty, and nothing at all when both windows are empty. */
$kpiDelta = static function (int $cur, int $prev): ?array {
    if ($prev > 0) {
        $pct = (int) round(($cur - $prev) / $prev * 100);
        $dir = $pct > 0 ? 'up' : ($pct < 0 ? 'down' : 'flat');
        $arrow = $pct > 0 ? "\u{2191}" : ($pct < 0 ? "\u{2193}" : "\u{2192}");
        return ['dir' => $dir, 'text' => $arrow . ' ' . abs($pct) . '%', 'period' => 'vs previous 30d'];
    }
    if ($cur > 0) {
        // Baseline window has no data yet; a percentage would be meaningless.
        return ['dir' => 'flat', 'text' => 'No prior period yet', 'period' => ''];
    }
    return null;
};

$kpiTotalDelta     = $kpiDelta($kpi['total_cur'], $kpi['total_prev']);
$kpiPendingDelta   = $kpiDelta($kpi['pending_cur'], $kpi['pending_prev']);
$kpiConfirmedDelta = $kpiDelta($kpi['confirmed_cur'], $kpi['confirmed_prev']);
$kpiRevenueDelta   = $kpiDelta($kpi['revenue_cur'], $kpi['revenue_prev']);

// ---- Tab counts (whole table, independent of the active filter) -------------
$tabCounts = [
    'all' => 0, 'pending' => 0, 'confirmed' => 0, 'paid' => 0,
    'cancelled' => 0, 'refunded' => 0, 'declined' => 0,
];
try {
    $tabStmt = $pdo->query(
        'SELECT COUNT(*) AS all_c,'
        . " SUM(`status` IN ('new','reviewing')) AS pending_c,"
        . " SUM(`status`='confirmed') AS confirmed_c,"
        . " SUM(`status`='paid') AS paid_c,"
        . " SUM(`status`='cancelled') AS cancelled_c,"
        . " SUM(`status`='refunded') AS refunded_c,"
        . " SUM(`status`='declined') AS declined_c"
        . ' FROM `bookings`'
    );
    $tabRow = $tabStmt->fetch();
    if (is_array($tabRow)) {
        $tabCounts['all']       = (int) ($tabRow['all_c'] ?? 0);
        $tabCounts['pending']   = (int) ($tabRow['pending_c'] ?? 0);
        $tabCounts['confirmed'] = (int) ($tabRow['confirmed_c'] ?? 0);
        $tabCounts['paid']      = (int) ($tabRow['paid_c'] ?? 0);
        $tabCounts['cancelled'] = (int) ($tabRow['cancelled_c'] ?? 0);
        $tabCounts['refunded']  = (int) ($tabRow['refunded_c'] ?? 0);
        $tabCounts['declined']  = (int) ($tabRow['declined_c'] ?? 0);
    }
} catch (Throwable $e) {
    drade_log_error('dashboard tab counts failed: ' . $e->getMessage());
}

// ---- Total for pagination ---------------------------------------------------
$totalRows = 0;
try {
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM `bookings` b' . $whereSql);
    $countStmt->execute($params);
    $totalRows = (int) $countStmt->fetchColumn();
} catch (Throwable $e) {
    drade_log_error('dashboard count failed: ' . $e->getMessage());
}

$totalPages = max(1, (int) ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

// ---- Fetch the page of bookings --------------------------------------------
$bookings = [];
try {
    $listSql = 'SELECT b.`id`, b.`reference`, b.`booking_date`, b.`booking_end_date`,'
        . ' b.`start_time`, b.`end_time`, b.`guests`, b.`customer_name`, b.`customer_email`,'
        . ' b.`amount_kobo`, b.`currency`, b.`package_label`, b.`package_days`,'
        . ' b.`status`, v.`name` AS venue_name'
        . ' FROM `bookings` b'
        . ' INNER JOIN `venues` v ON v.`id` = b.`venue_id`'
        . $whereSql
        . ' ORDER BY b.`created_at` DESC, b.`id` DESC'
        . ' LIMIT :limit OFFSET :offset';

    $listStmt = $pdo->prepare($listSql);
    foreach ($params as $key => $value) {
        $listStmt->bindValue($key, $value);
    }
    $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $bookings = $listStmt->fetchAll();
} catch (Throwable $e) {
    drade_log_error('dashboard list failed: ' . $e->getMessage());
}

$venues = [];
try {
    $venues = drade_available_venues(false);
} catch (Throwable $e) {
    drade_log_error('dashboard venues failed: ' . $e->getMessage());
}

/** Build a query string preserving current filters, overriding some. */
$buildQuery = static function (array $overrides = []) use ($status, $q, $venueId, $dateFrom, $dateTo, $page): string {
    $base = [
        'status' => $status,
        'q'      => $q,
        'venue'  => $venueId > 0 ? (string) $venueId : '',
        'from'   => $dateFrom,
        'to'     => $dateTo,
        'page'   => $page > 1 ? (string) $page : '',
    ];
    $merged = array_merge($base, $overrides);
    $merged = array_filter($merged, static fn ($value): bool => $value !== '' && $value !== null);
    return $merged === [] ? '' : ('?' . http_build_query($merged));
};

// Tabs mirror the design spec order; "pending" is the two-status bucket.
$tabs = [
    ''          => ['label' => 'All',       'count' => $tabCounts['all']],
    'pending'   => ['label' => 'Pending',   'count' => $tabCounts['pending']],
    'confirmed' => ['label' => 'Confirmed', 'count' => $tabCounts['confirmed']],
    'paid'      => ['label' => 'Paid',      'count' => $tabCounts['paid']],
    'cancelled' => ['label' => 'Cancelled', 'count' => $tabCounts['cancelled']],
    'refunded'  => ['label' => 'Refunded',  'count' => $tabCounts['refunded']],
    'declined'  => ['label' => 'Declined',  'count' => $tabCounts['declined']],
];

$showingFrom = $totalRows === 0 ? 0 : $offset + 1;
$showingTo   = $offset + count($bookings);

$adminTitle  = 'Bookings';
$adminActive = 'bookings'; // single Bookings nav item; dashboard.php is that list
require __DIR__ . '/partials/header.php';
?>

<!-- KPI cards: icon + delta share the top row so all cards align on a baseline -->
<section class="kpis" aria-label="Key metrics">
  <article class="kpi">
    <div class="kpi-top">
      <span class="kpi-icon"><?= drade_icon('bookings', 20) ?></span>
      <?php if ($kpiTotalDelta !== null): ?>
      <span class="delta <?= drade_h($kpiTotalDelta['dir']) ?>"><?= drade_h($kpiTotalDelta['text']) ?><?php if ($kpiTotalDelta['period'] !== ''): ?><span class="delta-period"><?= drade_h($kpiTotalDelta['period']) ?></span><?php endif; ?></span>
      <?php endif; ?>
    </div>
    <span class="kpi-value"><?= drade_h((string) $kpi['total_cur']) ?></span>
    <span class="kpi-label">Bookings &middot; 30d</span>
  </article>
  <article class="kpi">
    <div class="kpi-top">
      <span class="kpi-icon"><?= drade_icon('calendar', 20) ?></span>
      <?php if ($kpiPendingDelta !== null): ?>
      <span class="delta <?= drade_h($kpiPendingDelta['dir']) ?>"><?= drade_h($kpiPendingDelta['text']) ?><?php if ($kpiPendingDelta['period'] !== ''): ?><span class="delta-period"><?= drade_h($kpiPendingDelta['period']) ?></span><?php endif; ?></span>
      <?php endif; ?>
    </div>
    <span class="kpi-value"><?= drade_h((string) $kpi['pending_cur']) ?></span>
    <span class="kpi-label">Pending &middot; 30d</span>
  </article>
  <article class="kpi">
    <div class="kpi-top">
      <span class="kpi-icon"><?= drade_icon('check', 20) ?></span>
      <?php if ($kpiConfirmedDelta !== null): ?>
      <span class="delta <?= drade_h($kpiConfirmedDelta['dir']) ?>"><?= drade_h($kpiConfirmedDelta['text']) ?><?php if ($kpiConfirmedDelta['period'] !== ''): ?><span class="delta-period"><?= drade_h($kpiConfirmedDelta['period']) ?></span><?php endif; ?></span>
      <?php endif; ?>
    </div>
    <span class="kpi-value"><?= drade_h((string) $kpi['confirmed_cur']) ?></span>
    <span class="kpi-label">Confirmed &middot; 30d</span>
  </article>
  <article class="kpi">
    <div class="kpi-top">
      <span class="kpi-icon"><?= drade_icon('money', 20) ?></span>
      <?php if ($kpiRevenueDelta !== null): ?>
      <span class="delta <?= drade_h($kpiRevenueDelta['dir']) ?>"><?= drade_h($kpiRevenueDelta['text']) ?><?php if ($kpiRevenueDelta['period'] !== ''): ?><span class="delta-period"><?= drade_h($kpiRevenueDelta['period']) ?></span><?php endif; ?></span>
      <?php endif; ?>
    </div>
    <span class="kpi-value"><?= drade_h(drade_money_display($kpi['revenue_cur'])) ?></span>
    <span class="kpi-label">Paid revenue &middot; 30d</span>
  </article>
</section>

<div class="toolbar">
  <nav class="tabs" aria-label="Filter by status">
    <?php foreach ($tabs as $key => $tab): ?>
      <a href="dashboard.php<?= drade_h($buildQuery(['status' => $key, 'page' => ''])) ?>"
         class="<?= $status === $key ? 'active' : '' ?>"<?= $status === $key ? ' aria-current="page"' : '' ?>>
        <?= drade_h((string) $tab['label']) ?><span class="tab-count"><?= drade_h((string) $tab['count']) ?></span>
      </a>
    <?php endforeach; ?>
  </nav>
</div>

<form class="filters" method="get" action="dashboard.php" data-filter-form>
  <input type="hidden" name="status" value="<?= drade_h($status) ?>">
  <label>Search
    <input type="search" name="q" value="<?= drade_h($q) ?>" placeholder="Reference, name or email">
  </label>
  <label>Space
    <select name="venue" data-filter-auto>
      <option value="">All spaces</option>
      <?php foreach ($venues as $venue): ?>
        <?php $vid = (int) ($venue['id'] ?? 0); ?>
        <option value="<?= drade_h((string) $vid) ?>"<?= $vid === $venueId ? ' selected' : '' ?>>
          <?= drade_h((string) ($venue['name'] ?? '')) ?>
        </option>
      <?php endforeach; ?>
    </select>
  </label>
  <label>From
    <input type="date" name="from" value="<?= drade_h($dateFrom) ?>">
  </label>
  <label>To
    <input type="date" name="to" value="<?= drade_h($dateTo) ?>">
  </label>
  <button class="btn" type="submit">Apply</button>
  <a class="btn btn-outline" href="dashboard.php">Reset</a>
</form>

<?php if ($bookings === []): ?>
  <!-- Clearer empty state with a hint (also covers filtered "no results"). -->
  <div class="empty">
    <i aria-hidden="true">&#9671;</i>
    <strong>No bookings match the current filters.</strong>
    <span>Try clearing the search, choosing another status tab, or widening the date range.</span>
  </div>
<?php else: ?>
  <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th scope="col">Ref #</th>
          <th scope="col">Customer</th>
          <th scope="col">Space</th>
          <th scope="col">Date &amp; Time</th>
          <th scope="col">Guests</th>
          <th scope="col">Amount</th>
          <th scope="col">Status</th>
          <th scope="col">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($bookings as $booking): ?>
          <?php
            $bid       = (int) ($booking['id'] ?? 0);
            $bStatus   = (string) ($booking['status'] ?? 'new');
            $bAmount   = (int) ($booking['amount_kobo'] ?? 0);
            $bCurrency = (string) ($booking['currency'] ?? 'NGN');
            $bUrl      = 'booking.php?id=' . $bid;
            $bDate     = (string) ($booking['booking_date'] ?? '');
            $bEndRaw   = isset($booking['booking_end_date']) && $booking['booking_end_date'] !== null
                ? (string) $booking['booking_end_date'] : '';
            $bEnd      = $bEndRaw !== '' ? $bEndRaw : $bDate;
            $bStart    = substr((string) ($booking['start_time'] ?? ''), 0, 5);
            $bEndTime  = substr((string) ($booking['end_time'] ?? ''), 0, 5);
            $bDays     = drade_inclusive_range($bDate, $bEnd);
            $bDayCount = $bDays !== null ? $bDays['days'] : 1;
            $bFullDay  = $bStart === '00:00' && $bEndTime === '23:59';
            $bPkgLabel = isset($booking['package_label']) && $booking['package_label'] !== null && (string) $booking['package_label'] !== ''
                ? (string) $booking['package_label'] : '';
            $bRoad     = $bDayCount > 1 ? $bDate . ' → ' . $bEnd : $bDate;
          ?>
          <tr>
            <td class="cell-ref"><a href="<?= drade_h($bUrl) ?>"><?= drade_h((string) ($booking['reference'] ?? '')) ?></a></td>
            <td class="cell-customer">
              <strong><?= drade_h((string) ($booking['customer_name'] ?? '')) ?></strong><br>
              <span class="is-empty"><?= drade_h((string) ($booking['customer_email'] ?? '')) ?></span>
            </td>
            <td class="cell-space"><?= drade_h((string) ($booking['venue_name'] ?? '')) ?><?= $bPkgLabel !== '' ? '<br><span class="badge badge-gold">' . drade_h($bPkgLabel) . '</span>' : '' ?></td>
            <td class="cell-when">
              <span class="cell-when-date"><?= drade_h($bRoad) ?><?= $bDayCount > 1 ? ' <span class="is-empty">· ' . (int) $bDayCount . ' days</span>' : '' ?></span>
              <span class="cell-when-time is-empty"><?= $bFullDay ? 'Full day' : drade_h($bStart) . ' &ndash; ' . drade_h($bEndTime) ?></span>
            </td>
            <td><?= drade_h((string) (int) ($booking['guests'] ?? 0)) ?></td>
            <td class="cell-amount<?= $bAmount === 0 ? ' is-empty' : '' ?>"><?= $bAmount === 0 ? '&mdash;' : drade_h(drade_money_display($bAmount, $bCurrency)) ?></td>
            <td><span class="status-pill status-<?= drade_h($bStatus) ?>"><?= drade_h($bStatus) ?></span></td>
            <td class="cell-actions"><a class="btn btn-outline" href="<?= drade_h($bUrl) ?>">View</a></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <nav class="table-foot" aria-label="Pagination">
    <span>Showing <?= drade_h((string) $showingFrom) ?>&ndash;<?= drade_h((string) $showingTo) ?> of <?= drade_h((string) $totalRows) ?></span>
    <?php if ($totalPages > 1): ?>
      <span class="tabs">
        <?php if ($page > 1): ?>
          <a href="dashboard.php<?= drade_h($buildQuery(['page' => (string) ($page - 1)])) ?>">&larr; Prev</a>
        <?php endif; ?>
        <span class="smallprint">Page <?= drade_h((string) $page) ?> of <?= drade_h((string) $totalPages) ?></span>
        <?php if ($page < $totalPages): ?>
          <a href="dashboard.php<?= drade_h($buildQuery(['page' => (string) ($page + 1)])) ?>">Next &rarr;</a>
        <?php endif; ?>
      </span>
    <?php endif; ?>
  </nav>
<?php endif; ?>

<p class="dashboard-footnote">
  Public bookings proceed directly to payment with a temporary hold.
  For bookings created by staff, generate a payment link from the booking record.
</p>

<?php if (in_array(drade_admin_user()['role'] ?? '', ['admin', 'staff'], true)): ?>
  <dialog class="create-booking-dialog" id="create-booking-dialog" aria-label="Create booking">
    <button type="button" class="btn btn-outline create-booking-close" data-close-create>Close</button>
    <?php require __DIR__ . '/partials/create-booking-form.php'; ?>
  </dialog>
  <script src="../assets/create-booking-modal.js?v=4" defer></script>
<?php endif; ?>
<?php require __DIR__ . '/partials/footer.php'; ?>
