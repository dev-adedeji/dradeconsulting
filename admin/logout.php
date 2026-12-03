<?php
/**
 * Drade Consulting - admin logout.
 *
 * Destroys the admin session and returns the visitor to the login page.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';

drade_secure_session_start();

// System audit trail: record the logout while the session still has the id.
drade_audit('logout', 'staff', (int) ($_SESSION['admin_id'] ?? 0));

drade_admin_logout();

if (!headers_sent()) {
    header('Location: index.php');
}
exit;
