<?php
/**
 * Drade Consulting - admin audit log (Admin v2).
 *
 * Read-only, admin-only system trail (spec AVAILABILITY-AUDIT-SPEC.md §2.5).
 * Shows every admin_audit row newest-first with GET filters (staff, action,
 * from/to date, free-text q) and 50-per-page pagination. There are no POST
 * handlers: this page never writes. All output is escaped with drade_h() and
 * every filter is bound in a prepared statement.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';

// Audit is admin-only (spec §2.5): staff get the branded 403 page.
drade_require_admin_role('admin');

$pdo = drade_db();

// The known action list (§2.4) drives the action filter <select>.
$auditActions = [
    'login_success', 'login_failure', 'logout',
    'staff_create', 'staff_deactivate', 'staff_role_change',
    'settings_save', 'rate_add', 'rate_delete', 'space_update',
    'block_add', 'block_delete', 'booking_status', 'refund',
    'payment_link_generated', 'payment_verified', 'hold_expired',
    'audit_export',
];

// ---- Read + validate filters (GET only) -------------------------------------
$staff = isset($_GET['staff']) && is_string($_GET['staff']) ? trim($_GET['staff']) : '';
$staffId = $staff !== '' ? (int) $staff : 0;
if ($staffId < 0) {
    $staffId = 0;
}

$action = isset($_GET['action']) && is_string($_GET['action']) ? trim($_GET['action']) : '';
if (!in_array($action, $auditActions, true)) {
    $action = '';
}

$dateFrom = isset($_GET['from']) && is_string($_GET['from']) ? trim($_GET['from']) : '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $dateFrom = '';
}
$dateTo = isset($_GET['to']) && is_string($_GET['to']) ? trim($_GET['to']) : '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $dateTo = '';
}

$q = isset($_GET['q']) && is_string($_GET['q']) ? drade_sanitize_text($_GET['q'], 100) : '';

$perPage = 50;
$page    = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

// ---- Build WHERE clause (all bound) -----------------------------------------
$where  = [];
$params = [];

if ($staffId > 0) {
    $where[]         = 'a.`staff_id` = :staff_id';
    $params[':staff_id'] = $staffId;
}

if ($action !== '') {
    $where[]        = 'a.`action` = :action';
    $params[':action'] = $action;
}

if ($dateFrom !== '') {
    $where[]            = 'a.`created_at` >= :date_from';
    $params[':date_from'] = $dateFrom . ' 00:00:00';
}

if ($dateTo !== '') {
    $where[]          = 'a.`created_at` <= :date_to';
    $params[':date_to'] = $dateTo . ' 23:59:59';
}

if ($q !== '') {
    $where[]     = 'a.`detail` LIKE :q';
    $params[':q'] = '%' . $q . '%';
}

$whereSql = $where === [] ? '' : (' WHERE ' . implode(' AND ', $where));

// ---- Total for pagination ---------------------------------------------------
$totalRows = 0;
try {
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM `admin_audit` a' . $whereSql);
    $countStmt->execute($params);
    $totalRows = (int) $countStmt->fetchColumn();
} catch (Throwable $e) {
    drade_log_error('audit count failed: ' . $e->getMessage());
}

$totalPages = max(1, (int) ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

// ---- Fetch the page of rows (newest first) ----------------------------------
$rows = [];
try {
    $listStmt = $pdo->prepare(
        'SELECT a.`id`, a.`staff_id`, a.`staff_email_snapshot`, a.`action`, a.`entity`,'
        . ' a.`entity_id`, a.`detail`, a.`ip`, a.`created_at`'
        . ' FROM `admin_audit` a'
        . $whereSql
        . ' ORDER BY a.`created_at` DESC, a.`id` DESC'
        . ' LIMIT :limit OFFSET :offset'
    );
    foreach ($params as $key => $value) {
        $listStmt->bindValue($key, $value);
    }
    $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $rows = $listStmt->fetchAll() ?: [];
} catch (Throwable $e) {
    drade_log_error('audit list failed: ' . $e->getMessage());
}

// ---- Staff filter dropdown (id + email only; never the hash) ----------------
$staffOptions = [];
try {
    $staffOptions = $pdo->query(
        'SELECT `id`, `email` FROM `staff_users` ORDER BY `email` ASC'
    )->fetchAll() ?: [];
} catch (Throwable $e) {
    drade_log_error('audit staff list failed: ' . $e->getMessage());
}

/** Build a query string preserving current filters, overriding some. */
$buildQuery = static function (array $overrides = []) use ($staffId, $action, $dateFrom, $dateTo, $q, $page): string {
    $base = [
        'staff'  => $staffId > 0 ? (string) $staffId : '',
        'action' => $action,
        'from'   => $dateFrom,
        'to'     => $dateTo,
        'q'      => $q,
        'page'   => $page > 1 ? (string) $page : '',
    ];
    $merged = array_merge($base, $overrides);
    $merged = array_filter($merged, static fn ($value): bool => $value !== '' && $value !== null);
    return $merged === [] ? '' : ('?' . http_build_query($merged));
};

$showingFrom = $totalRows === 0 ? 0 : $offset + 1;
$showingTo   = $offset + count($rows);

$adminTitle  = 'Audit';
$adminActive = 'audit';
require __DIR__ . '/partials/header.php';
?>

<!-- Audit log is read-only: filters submit via GET, no writes from this page. -->
<form class="filters" method="get" action="audit.php" data-filter-form>
  <label>Search detail
    <input type="search" name="q" value="<?= drade_h($q) ?>" placeholder="Detail text">
  </label>
  <label>Staff
    <select name="staff" data-filter-auto>
      <option value="">All staff</option>
      <?php foreach ($staffOptions as $s): ?>
        <?php $sid = (int) ($s['id'] ?? 0); ?>
        <option value="<?= drade_h((string) $sid) ?>"<?= $sid === $staffId ? ' selected' : '' ?>>
          <?= drade_h((string) ($s['email'] ?? '')) ?>
        </option>
      <?php endforeach; ?>
    </select>
  </label>
  <label>Action
    <select name="action" data-filter-auto>
      <option value="">All actions</option>
      <?php foreach ($auditActions as $a): ?>
        <option value="<?= drade_h($a) ?>"<?= $a === $action ? ' selected' : '' ?>><?= drade_h($a) ?></option>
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
  <a class="btn btn-outline" href="audit.php">Reset</a>
  <!-- CSV export link carries the current filters; GET because it downloads. -->
  <?php
    $exportQuery = $buildQuery(['page' => '']);
    $exportHref  = 'export-audit.php' . $exportQuery;
  ?>
  <a class="btn btn-outline" href="<?= drade_h($exportHref) ?>">Export CSV</a>
</form>

<?php if ($rows === []): ?>
  <div class="empty">
    <i aria-hidden="true">&#9671;</i>
    <strong>No audit entries match the current filters.</strong>
    <span>Admin actions are recorded here as they happen. Try clearing the search or widening the date range.</span>
  </div>
<?php else: ?>
  <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th scope="col">When</th>
          <th scope="col">Staff</th>
          <th scope="col">Action</th>
          <th scope="col">Entity</th>
          <th scope="col">Detail</th>
          <th scope="col">IP</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
          <?php
            $when    = (string) ($r['created_at'] ?? '');
            $whenTs  = $when !== '' ? strtotime($when) : false;
            $whenTxt = $whenTs !== false ? date('j M Y, H:i', $whenTs) : $when;
            $entity  = (string) ($r['entity'] ?? '');
            $entityId = $r['entity_id'] !== null ? (int) $r['entity_id'] : null;
            $email   = (string) ($r['staff_email_snapshot'] ?? '');
            $detail  = (string) ($r['detail'] ?? '');
            $ip      = (string) ($r['ip'] ?? '');
          ?>
          <tr>
            <td class="cell-when"><span class="cell-when-date"><?= drade_h($whenTxt) ?></span></td>
            <td><?= $email === '' ? '<span class="is-empty">&mdash;</span>' : drade_h($email) ?></td>
            <td><span class="badge"><?= drade_h((string) ($r['action'] ?? '')) ?></span></td>
            <td>
              <?php if ($entity === ''): ?>
                <span class="is-empty">&mdash;</span>
              <?php elseif ($entityId !== null): ?>
                <?= drade_h($entity) ?> #<?= drade_h((string) $entityId) ?>
              <?php else: ?>
                <?= drade_h($entity) ?>
              <?php endif; ?>
            </td>
            <td><?= $detail === '' ? '<span class="is-empty">&mdash;</span>' : drade_h($detail) ?></td>
            <td class="cell-ip"><?= $ip === '' ? '<span class="is-empty">&mdash;</span>' : drade_h($ip) ?></td>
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
          <a href="audit.php<?= drade_h($buildQuery(['page' => (string) ($page - 1)])) ?>">&larr; Prev</a>
        <?php endif; ?>
        <span class="smallprint">Page <?= drade_h((string) $page) ?> of <?= drade_h((string) $totalPages) ?></span>
        <?php if ($page < $totalPages): ?>
          <a href="audit.php<?= drade_h($buildQuery(['page' => (string) ($page + 1)])) ?>">Next &rarr;</a>
        <?php endif; ?>
      </span>
    <?php endif; ?>
  </nav>
<?php endif; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
