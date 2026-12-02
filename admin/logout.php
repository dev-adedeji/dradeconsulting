<?php
/**
 * Drade Consulting - admin logout.
 *
 * Destroys the admin session and returns the visitor to the login page.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/auth.php';

drade_secure_session_start();
drade_admin_logout();

if (!headers_sent()) {
    header('Location: index.php');
}
exit;
