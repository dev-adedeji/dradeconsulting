<?php
/**
 * Drade Consulting - audit log CSV export (Admin v2).
 *
 * Admin-only, GET-only download that reuses admin/audit.php's filters
 * (staff, action, from, to, q). A date range is mandatory. Streams UTF-8
 * CSV (BOM first so Excel reads it) newest-first, capped at 10,000 rows.
 * IPs are excluded unless include_ip=1 is passed explicitly. The export
 * itself is recorded as an `audit_export` row in admin_audit.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';

// Export is admin-only: staff get the branded 403 page and exit.
drade_require_admin_role('admin');

// Known action list; must match admin/audit.php.
$auditActions = [
    'login_success', 'login_failure', 'logout',
    'staff_create', 'staff_deactivate', 'staff_role_change',
    'settings_save', 'rate_add', 'rate_delete', 'space_update',
    'block_add', 'block_delete', 'booking_status', 'refund',
    'payment_link_generated', 'payment_verified', 'hold_expired',
    'audit_export',
];

$rowCap = 10000;

/** Small branded page for a refused export; ends the request. */
$refuse = static function (int $status, string $title, string $message): void {
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex">'
        . '<title>' . drade_h($title) . '</title>'
        . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
        . 'font-family:system-ui,-apple-system,Segoe UI,sans-serif;background:#0f1115;color:#e8eaed}'
        . '.box{max-width:440px;padding:2.5rem;text-align:center}'
        . 'h1{font-size:1.4rem;margin:0 0 .5rem}p{margin:0 0 1rem;color:#9aa0a6;line-height:1.5}'
        . 'a{color:#d7b36a}</style>'
        . '</head><body><div class="box"><h1>' . drade_h($title) . '</h1>'
        . '<p>' . drade_h($message) . '</p><a href="audit.php">&larr; Back to audit log</a></div></body></html>';
    exit;
};

// GET only: a CSV download must never be triggered by a POST.
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
    if (!headers_sent()) {
        header('Allow: GET');
    }
    $refuse(405, 'Method not allowed', 'Use the Export CSV link on the audit log.');
}

// ---- Read + validate filters (same rules as admin/audit.php) ----------------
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

// A date range is mandatory so a stray click cannot dump the whole table.
if ($dateFrom === '' && $dateTo === '') {
    $refuse(400, 'Choose a date range', 'Choose a date range to export.');
}

$q = isset($_GET['q']) && is_string($_GET['q']) ? drade_sanitize_text($_GET['q'], 100) : '';

// IPs are opt-in only; anything other than an explicit 1 keeps them out.
$includeIp = isset($_GET['include_ip']) && (string) $_GET['include_ip'] === '1';

// ---- Build WHERE clause (all bound) -----------------------------------------
$where  = [];
$params = [];

if ($staffId > 0) {
    $where[]             = 'a.`staff_id` = :staff_id';
    $params[':staff_id'] = $staffId;
}

if ($action !== '') {
    $where[]            = 'a.`action` = :action';
    $params[':action'] = $action;
}

if ($dateFrom !== '') {
    $where[]              = 'a.`created_at` >= :date_from';
    $params[':date_from'] = $dateFrom . ' 00:00:00';
}

if ($dateTo !== '') {
    $where[]            = 'a.`created_at` <= :date_to';
    $params[':date_to'] = $dateTo . ' 23:59:59';
}

if ($q !== '') {
    $where[]      = 'a.`detail` LIKE :q';
    $params[':q'] = '%' . $q . '%';
}

$whereSql = $where === [] ? '' : (' WHERE ' . implode(' AND ', $where));

$pdo = drade_db();

// ---- Count first so the cap can be reported honestly ------------------------
$totalRows = 0;
try {
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM `admin_audit` a' . $whereSql);
    $countStmt->execute($params);
    $totalRows = (int) $countStmt->fetchColumn();
} catch (Throwable $e) {
    drade_log_error('audit export count failed: ' . $e->getMessage());
    $refuse(500, 'Export unavailable', 'The audit log could not be read. Please try again.');
}

$capped    = $totalRows > $rowCap;
$rowLimit  = $capped ? $rowCap : $totalRows;
$exported  = 0;

// ---- Fetch rows newest-first, capped ----------------------------------------
$rows = [];
if ($rowLimit > 0) {
    try {
        $columns = 'a.`created_at`, a.`staff_email_snapshot`, a.`action`, a.`entity`, a.`entity_id`, a.`detail`'
            . ($includeIp ? ', a.`ip`' : '');
        $listStmt = $pdo->prepare(
            'SELECT ' . $columns
            . ' FROM `admin_audit` a'
            . $whereSql
            . ' ORDER BY a.`created_at` DESC, a.`id` DESC'
            . ' LIMIT :limit'
        );
        foreach ($params as $key => $value) {
            $listStmt->bindValue($key, $value);
        }
        // Bind the cap as an integer so native prepares accept it.
        $listStmt->bindValue(':limit', $rowLimit, PDO::PARAM_INT);
        $listStmt->execute();
        $rows = $listStmt->fetchAll() ?: [];
        $exported = count($rows);
    } catch (Throwable $e) {
        drade_log_error('audit export list failed: ' . $e->getMessage());
        $refuse(500, 'Export unavailable', 'The audit log could not be read. Please try again.');
    }
}

// ---- Record the export itself (count is the true filtered total) ------------
drade_audit(
    'audit_export',
    'admin_audit',
    null,
    'from=' . ($dateFrom !== '' ? $dateFrom : '-')
        . ' to=' . ($dateTo !== '' ? $dateTo : '-')
        . ' rows=' . $totalRows
);

// ---- Stream CSV -------------------------------------------------------------
if (!headers_sent()) {
    $filename = 'drade-audit-' . date('Ymd-His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Export-Rows: ' . $exported);
    header('X-Export-Total: ' . $totalRows);
    header('X-Export-Capped: ' . ($capped ? '1' : '0'));
}

$out = fopen('php://output', 'wb');
if ($out === false) {
    exit;
}

// UTF-8 BOM so Excel decodes the file correctly.
fwrite($out, "\xEF\xBB\xBF");

// Note capping in a header comment row so the file explains itself.
if ($capped) {
    fputcsv($out, ['NOTE', 'Showing first ' . $rowCap . ' of ' . $totalRows . ' matching rows (export capped).']);
}

$header = ['When', 'Staff', 'Action', 'Entity', 'Entity ID', 'Detail'];
if ($includeIp) {
    $header[] = 'IP';
}
fputcsv($out, $header);

foreach ($rows as $r) {
    $entityId = $r['entity_id'] !== null ? (string) (int) $r['entity_id'] : '';
    $line = [
        (string) ($r['created_at'] ?? ''),
        (string) ($r['staff_email_snapshot'] ?? ''),
        (string) ($r['action'] ?? ''),
        (string) ($r['entity'] ?? ''),
        $entityId,
        (string) ($r['detail'] ?? ''),
    ];
    if ($includeIp) {
        $line[] = (string) ($r['ip'] ?? '');
    }
    fputcsv($out, $line);
}

fclose($out);
exit;
