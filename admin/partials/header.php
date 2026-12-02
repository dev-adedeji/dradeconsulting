<?php
/**
 * Drade Consulting - admin shared header.
 *
 * Renders the admin chrome (logo/eyebrow bar) and opens the dashboard shell.
 * Expects $adminTitle (string) and optional $adminActive (string) from the
 * including page. All output is escaped.
 */

declare(strict_types=1);

$adminTitle  = isset($adminTitle) && is_string($adminTitle) ? $adminTitle : 'Admin';
$adminActive = isset($adminActive) && is_string($adminActive) ? $adminActive : '';
$adminUser   = function_exists('drade_admin_user') ? drade_admin_user() : null;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= drade_h($adminTitle) ?> &middot; Drade Admin</title>
<!-- Perf: cache-bust admin.css --><link rel="stylesheet" href="../assets/admin.css?v=1">
</head>
<body>
<header class="admin-header">
  <a href="dashboard.php" aria-label="Drade Consulting admin dashboard">
    <img src="../assets/images/drade-logo-transparent.png" alt="Drade Consulting">
  </a>
  <span>ADMIN CONSOLE</span>
</header>
<main class="dashboard">
  <div class="dashboard-top">
    <div>
      <div class="eyebrow"><?= drade_h($adminTitle) ?></div>
      <h1><?= drade_h($adminTitle) ?></h1>
    </div>
    <div style="display:grid;gap:10px;justify-items:end;text-align:right">
      <?php if ($adminUser !== null): ?>
        <div class="smallprint">Signed in as<br><strong><?= drade_h((string) $adminUser['email']) ?></strong></div>
      <?php endif; ?>
      <nav class="tabs" style="justify-content:flex-end;gap:14px">
        <a href="dashboard.php"<?= $adminActive === 'dashboard' ? ' class="active"' : '' ?>>Bookings</a>
        <a href="availability.php"<?= $adminActive === 'availability' ? ' class="active"' : '' ?>>Availability</a>
        <a href="settings.php"<?= $adminActive === 'settings' ? ' class="active"' : '' ?>>Settings</a>
        <a href="logout.php">Log out</a>
      </nav>
    </div>
  </div>

