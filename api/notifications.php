<?php
/**
 * Drade Consulting - api/notifications.php
 *
 * Admin notifications read endpoint.
 *   GET  ?action=list           -> latest 20 notifications + unread_count
 *   POST {action:'mark_read', id}    -> mark one notification read
 *   POST {action:'mark_all_read'}    -> mark every notification read
 *
 * Requires an authenticated admin session. Unauthenticated requests get a JSON
 * 401 (never a redirect, since this is a fetch() JSON endpoint). POST branches
 * are CSRF-protected. All reads/writes use prepared statements and the rows are
 * returned as a minimal DTO (never raw SELECT *).
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';

/**
 * Emit a JSON 401 and terminate. Used instead of drade_require_admin()'s HTML
 * redirect so a fetch() client still receives a machine-readable response.
 */
function drade_notifications_unauthorized(): void
{
    drade_json(['ok' => false, 'error' => 'Not authenticated.'], 401);
}

// ---- Auth (JSON 401, no redirect) -------------------------------------------
drade_secure_session_start();

$authorized = !empty($_SESSION['admin_id']);
if ($authorized) {
    // Mirror the idle/absolute session limits drade_require_admin() enforces.
    $idleLimit     = 1800;   // 30 minutes
    $absoluteLimit = 28800;  // 8 hours
    $now           = time();
    $created       = (int) ($_SESSION['_created'] ?? 0);
    $last          = (int) ($_SESSION['_last'] ?? 0);

    if ($created === 0 || ($now - $created) > $absoluteLimit || $last === 0 || ($now - $last) > $idleLimit) {
        drade_admin_logout();
        $authorized = false;
    }
}

if (!$authorized) {
    drade_notifications_unauthorized();
}

$_SESSION['_last'] = time();

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'GET' && $method !== 'POST') {
    if (!headers_sent()) {
        header('Allow: GET, POST');
    }
    drade_json(['ok' => false, 'error' => 'Method not allowed.'], 405);
}

// ---- Notification DTO -------------------------------------------------------
/**
 * Shape one notifications row into the public DTO.
 *
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function drade_notification_dto(array $row): array
{
    return [
        'id'         => (int) $row['id'],
        'type'       => (string) $row['type'],
        'title'      => (string) $row['title'],
        'body'       => $row['body'] === null ? null : (string) $row['body'],
        'booking_id' => $row['booking_id'] === null ? null : (int) $row['booking_id'],
        'is_read'    => (int) $row['is_read'] === 1,
        'created_at' => (string) $row['created_at'],
    ];
}

/** Count unread notifications. */
function drade_notifications_unread_count(): int
{
    try {
        return (int) drade_db()
            ->query('SELECT COUNT(*) FROM `notifications` WHERE `is_read` = 0')
            ->fetchColumn();
    } catch (Throwable $e) {
        drade_log_error('notifications unread_count failed: ' . $e->getMessage());
        return 0;
    }
}

// ---- GET ?action=list -------------------------------------------------------
if ($method === 'GET') {
    $action = isset($_GET['action']) ? (string) $_GET['action'] : 'list';
    if ($action !== 'list') {
        drade_json(['ok' => false, 'error' => 'Unknown action.'], 400);
    }

    try {
        $stmt = drade_db()->prepare(
            'SELECT `id`, `type`, `title`, `body`, `booking_id`, `is_read`, `created_at`
             FROM `notifications`
             ORDER BY `created_at` DESC, `id` DESC
             LIMIT 20'
        );
        $stmt->execute();
        $rows = $stmt->fetchAll();
    } catch (Throwable $e) {
        drade_log_error('notifications list failed: ' . $e->getMessage());
        drade_json(['ok' => false, 'error' => 'Could not load notifications.'], 500);
    }

    $items = [];
    foreach ($rows as $row) {
        $items[] = drade_notification_dto($row);
    }

    drade_json([
        'ok'           => true,
        'items'        => $items,
        'unread_count' => drade_notifications_unread_count(),
    ]);
}

// ---- POST: CSRF + mutation --------------------------------------------------
$input = drade_read_json_input();
if ($input === []) {
    $input = $_POST;
}

$csrf = '';
if (isset($input['csrf']) && is_string($input['csrf'])) {
    $csrf = $input['csrf'];
} elseif (isset($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN'])) {
    $csrf = (string) $_SERVER['HTTP_X_CSRF_TOKEN'];
}
if (!drade_csrf_check($csrf)) {
    drade_json(['ok' => false, 'error' => 'Invalid or expired CSRF token.'], 419);
}

$action = isset($input['action']) ? (string) $input['action'] : '';

try {
    if ($action === 'mark_read') {
        $id = isset($input['id']) ? (int) $input['id'] : 0;
        if ($id <= 0) {
            drade_json(['ok' => false, 'error' => 'A valid notification id is required.'], 422);
        }

        $stmt = drade_db()->prepare('UPDATE `notifications` SET `is_read` = 1 WHERE `id` = :id');
        $stmt->execute([':id' => $id]);

        drade_json([
            'ok'           => true,
            'updated'      => $stmt->rowCount(),
            'unread_count' => drade_notifications_unread_count(),
        ]);
    }

    if ($action === 'mark_all_read') {
        $stmt = drade_db()->prepare('UPDATE `notifications` SET `is_read` = 1 WHERE `is_read` = 0');
        $stmt->execute();

        drade_json([
            'ok'           => true,
            'updated'      => $stmt->rowCount(),
            'unread_count' => drade_notifications_unread_count(),
        ]);
    }
} catch (Throwable $e) {
    drade_log_error('notifications mutation failed: ' . $e->getMessage());
    drade_json(['ok' => false, 'error' => 'Could not update notifications.'], 500);
}

drade_json(['ok' => false, 'error' => 'Unknown action.'], 400);
