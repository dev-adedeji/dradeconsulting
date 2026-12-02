<?php
/**
 * Drade Consulting - admin dashboard: booking list, stats, filters, tabs.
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
if (!in_array($status, $allowedStatuses, true)) {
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

$perPage = 20;
$page    = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

// ---- Build WHERE clause -----------------------------------------------------
$where  = [];
$params = [];

if ($status !== '') {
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
    $where[]         = 'b.`booking_date` >= :date_from';
    $params[':date_from'] = $dateFrom;
}

if ($dateTo !== '') {
    $where[]       = 'b.`booking_date` <= :date_to';
    $params[':date_to'] = $dateTo;
}

$whereSql = $where === [] ? '' : (' WHERE ' . implode(' AND ', $where));

$pdo = drade_db();

// ---- Counts for stats (independent of the active filter) --------------------
$stats = ['total' => 0, 'pending' => 0, 'confirmed' => 0, 'paid' => 0];
try {
    $statStmt = $pdo->query(
        "SELECT"
        . " COUNT(*) AS total,"
        . " SUM(CASE WHEN `status` IN ('new','reviewing') THEN 1 ELSE 0 END) AS pending,"
        . " SUM(CASE WHEN `status` = 'confirmed' THEN 1 ELSE 0 END) AS confirmed,"
        . " SUM(CASE WHEN `status` = 'paid' THEN 1 ELSE 0 END) AS paid"
        . " FROM `bookings`"
    );
    $statRow = $statStmt->fetch();
    if (is_array($statRow)) {
        $stats['total']     = (int) ($statRow['total'] ?? 0);
        $stats['pending']   = (int) ($statRow['pending'] ?? 0);
        $stats['confirmed'] = (int) ($statRow['confirmed'] ?? 0);
        $stats['paid']      = (int) ($statRow['paid'] ?? 0);
    }
} catch (Throwable $e) {
    drade_log_error('dashboard stats failed: ' . $e->getMessage());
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
    $listSql = 'SELECT b.`id`, b.`reference`, b.`booking_date`, b.`start_time`, b.`end_time`,'
        . ' b.`guests`, b.`customer_name`, b.`customer_email`, b.`amount_kobo`, b.`currency`,'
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

$tabs = [
    ''          => 'All',
    'new'       => 'New',
    'reviewing' => 'Reviewing',
    'confirmed' => 'Confirmed',
    'paid'      => 'Paid',
    'declined'  => 'Declined',
    'cancelled' => 'Cancelled',
    'refunded'  => 'Refunded',
];

$adminTitle  = 'Bookings';
$adminActive = 'dashboard';
require __DIR__ . '/partials/header.php';
?>

<div class="stats">
  <div><b><?= drade_h((string) $stats['total']) ?></b><span>Total bookings</span></div>
  <div><b><?= drade_h((string) $stats['pending']) ?></b><span>Awaiting review</span></div>
  <div><b><?= drade_h((string) $stats['confirmed']) ?></b><span>Confirmed</span></div>
  <div><b><?= drade_h((string) $stats['paid']) ?></b><span>Paid</span></div>
</div>

<div class="toolbar">
  <nav class="tabs">
    <?php foreach ($tabs as $key => $label): ?>
      <a href="dashboard.php<?= drade_h($buildQuery(['status' => $key, 'page' => ''])) ?>"
         class="<?= $status === $key ? 'active' : '' ?>"><?= drade_h($label) ?></a>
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
  <div class="empty">
    No bookings match the current filters.
  </div>
<?php else: ?>
  <div class="records">
    <?php foreach ($bookings as $booking): ?>
      <?php
        $bStatus = (string) ($booking['status'] ?? 'new');
        $pillClass = 'status-' . $bStatus;
        if ($bStatus === 'paid') {
            // No .status-paid rule exists in admin.css; reuse confirmed's green.
            $pillClass = 'status-confirmed';
        } elseif ($bStatus === 'cancelled' || $bStatus === 'refunded') {
            // No dedicated rule; reuse declined's red treatment.
            $pillClass = 'status-declined';
        }
      ?>
      <a class="record" href="booking.php?id=<?= drade_h((string) (int) ($booking['id'] ?? 0)) ?>">
        <div class="record-heading">
          <div>
            <div class="reference"><?= drade_h((string) ($booking['reference'] ?? '')) ?></div>
            <h2><?= drade_h((string) ($booking['customer_name'] ?? '')) ?></h2>
          </div>
          <span class="status-pill <?= drade_h($pillClass) ?>"><?= drade_h($bStatus) ?></span>
        </div>
        <div class="record-info">
          <div><b>Space</b><?= drade_h((string) ($booking['venue_name'] ?? '')) ?></div>
          <div><b>Date</b><?= drade_h((string) ($booking['booking_date'] ?? '')) ?></div>
          <div><b>Time</b><?= drade_h(substr((string) ($booking['start_time'] ?? ''), 0, 5)) ?> &ndash; <?= drade_h(substr((string) ($booking['end_time'] ?? ''), 0, 5)) ?></div>
          <div><b>Guests</b><?= drade_h((string) (int) ($booking['guests'] ?? 0)) ?></div>
          <div><b>Email</b><?= drade_h((string) ($booking['customer_email'] ?? '')) ?></div>
          <div><b>Amount</b><?= drade_h(drade_money((int) ($booking['amount_kobo'] ?? 0), (string) ($booking['currency'] ?? 'NGN'))) ?></div>
        </div>
      </a>
    <?php endforeach; ?>
  </div>

  <?php if ($totalPages > 1): ?>
    <nav class="tabs" style="justify-content:center;gap:14px;margin-top:28px">
      <?php if ($page > 1): ?>
        <a href="dashboard.php<?= drade_h($buildQuery(['page' => (string) ($page - 1)])) ?>">&larr; Newer</a>
      <?php endif; ?>
      <span class="smallprint">Page <?= drade_h((string) $page) ?> of <?= drade_h((string) $totalPages) ?></span>
      <?php if ($page < $totalPages): ?>
        <a href="dashboard.php<?= drade_h($buildQuery(['page' => (string) ($page + 1)])) ?>">Older &rarr;</a>
      <?php endif; ?>
    </nav>
  <?php endif; ?>
<?php endif; ?>

<p class="dashboard-footnote">
  Booking requests arrive with no charge. Confirm availability, set a price, then
  send the customer a payment link from the booking record.
</p>

<?php require __DIR__ . '/partials/footer.php'; ?>
