<?php
/**
 * Drade Consulting - admin shared header (Admin v2 shell).
 *
 * Renders the application shell: a fixed sidebar (primary navigation) plus a
 * top bar (page title, centred wordmark, notifications bell, user chip) and
 * opens <main class="dashboard"> for the page body. admin/partials/footer.php
 * closes the shell. All output is escaped; helper/database failures degrade
 * gracefully so the shell always renders.
 *
 * Expects from the including page:
 *   $adminTitle     (string)  page <title> + top-bar page title
 *   $adminActive    (string)  optional nav key (see mapping below)
 *   $adminHideTitle (bool)    accepted for compatibility; pages with their own
 *                             hero (booking detail) no longer need it because
 *                             the only page heading now lives in the top bar
 *
 * $adminActive mapping (documented contract - match the nav key exactly):
 *   'bookings'     -> Bookings (dashboard.php lists them; booking.php detail)
 *   'availability' -> Availability (availability.php)
 *   'settings'     -> Settings (settings.php)
 *   'staff'        -> Staff (settings.php?tab=staff; settings.php passes
 *                     'staff' while the staff tab is active)
 * Unknown values highlight nothing; exactly one item is ever active.
 */

declare(strict_types=1);

$adminTitle  = isset($adminTitle) && is_string($adminTitle) ? $adminTitle : 'Admin';
$adminActive = isset($adminActive) && is_string($adminActive) ? $adminActive : '';
$adminUser   = function_exists('drade_admin_user') ? drade_admin_user() : null;
// Kept for page compatibility; the heading itself now renders in the top bar.
$adminHideTitle = isset($adminHideTitle) && $adminHideTitle === true;

// --- Primary navigation: one Bookings entry (no duplicate Dashboard link) ----
// Icons come only from drade_icon().
$adminNav = [
    'bookings'     => ['label' => 'Bookings',     'href' => 'dashboard.php',          'icon' => 'bookings'],
    // Admin-only create flow: booking + fixed price + discount, then confirm.
    'create-booking' => ['label' => 'Create booking', 'href' => 'create-booking.php',   'icon' => 'bookings'],
    'availability' => ['label' => 'Availability', 'href' => 'availability.php',       'icon' => 'availability'],
    'settings'     => ['label' => 'Settings',     'href' => 'settings.php',           'icon' => 'settings'],
    'staff'        => ['label' => 'Staff',        'href' => 'settings.php?tab=staff', 'icon' => 'staff'],
    // Audit is admin-only; the page itself enforces the role gate.
    'audit'        => ['label' => 'Audit',        'href' => 'audit.php',              'icon' => 'shield'],
];
// Admin-only pages: hide their nav entries for staff accounts.
$isAdmin = (($adminUser['role'] ?? 'staff') === 'admin');
if (!$isAdmin) {
    unset($adminNav['settings'], $adminNav['staff'], $adminNav['audit'], $adminNav['create-booking']);
}
$adminActiveKey = array_key_exists($adminActive, $adminNav) ? $adminActive : '';

// --- Current user presentation: session name -> email local-part -> generic.
$adminDisplayName = 'Admin';
$adminRoleLabel   = 'admin';
$adminInitials    = 'A';
if ($adminUser !== null) {
    $adminRoleLabel = (string) ($adminUser['role'] ?? 'admin');
    $name = trim((string) ($adminUser['name'] ?? ''));
    if ($name === '') {
        $email = (string) ($adminUser['email'] ?? '');
        $at    = strpos($email, '@');
        $name  = $at !== false && $at > 0 ? substr($email, 0, $at) : '';
        if ($name === '') {
            $name = 'Admin';
        }
    }
    $adminDisplayName = $name;

    // Initials: first character of each of the first two words. Character-wise
    // matching keeps UTF-8 names intact (no mid-sequence byte cuts).
    $chars = preg_match_all('/./u', $name, $m) ? $m[0] : [];
    $ini  = '';
    $seen = 0;
    $atWordStart = true;
    foreach ($chars as $c) {
        if (trim($c) === '') {
            $atWordStart = true;
            continue;
        }
        if ($atWordStart) {
            $ini .= $c;
            $seen++;
            $atWordStart = false;
            if ($seen >= 2) {
                break;
            }
        }
    }
    if ($ini !== '') {
        $adminInitials = function_exists('mb_strtoupper') ? mb_strtoupper($ini, 'UTF-8') : strtoupper($ini);
    }
}

// --- Notifications (defensive: a missing/unmigrated table must never break
// --- the shell). Renders the bell with an unread dot + latest unread rows.
$adminUnread   = 0;
$adminNotifs   = [];
$adminNotifsOk = false;
try {
    if ($adminUser !== null && function_exists('drade_db')) {
        $adminNotifs = drade_db()->query(
            'SELECT `type`, `title`, `body`, `created_at` FROM `notifications`'
            . ' WHERE `is_read` = 0 ORDER BY `created_at` DESC, `id` DESC LIMIT 6'
        )->fetchAll() ?: [];
        $adminUnread  = (int) drade_db()->query(
            'SELECT COUNT(*) FROM `notifications` WHERE `is_read` = 0'
        )->fetchColumn();
        $adminNotifsOk = true;
    }
} catch (Throwable $e) {
    // Table not migrated yet (or DB unreachable): quiet bell, no dot.
    $adminNotifs   = [];
    $adminUnread   = 0;
    $adminNotifsOk = false;
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= drade_h($adminTitle) ?> &middot; Drade Admin</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<!-- Weights actually used: DM Sans 400-800 body/UI, Manrope 600-800 numerals/titles -->
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet">
<!-- JS flag must land before CSS: modals stay inline (usable) without JS -->
<script>document.documentElement.classList.add('js');</script>
<!-- Perf: cache-bust admin.css (v2 tokens + app shell) --><link rel="stylesheet" href="../assets/admin.css?v=8">
</head>
<body>
<a class="skip-link" href="#admin-main">Skip to content</a>
<div class="app-shell">

  <aside class="sidebar" id="admin-sidebar">
    <div class="sidebar-logo">
      <a href="dashboard.php" aria-label="Drade Consulting admin bookings">
        <img src="../assets/images/drade-logo-transparent.png" alt="Drade Consulting">
      </a>
    </div>
    <nav class="sidebar-nav" aria-label="Primary">
      <?php foreach ($adminNav as $key => $item): ?>
        <?php $isActive = $key === $adminActiveKey; ?>
        <a href="<?= drade_h((string) $item['href']) ?>"<?= $isActive ? ' class="active" aria-current="page"' : '' ?>>
          <?= drade_icon((string) $item['icon'], 18) ?><span><?= drade_h((string) $item['label']) ?></span>
        </a>
      <?php endforeach; ?>
    </nav>
    <div class="sidebar-foot">
      <a href="logout.php"><?= drade_icon('logout', 18) ?><span>Log out</span></a>
    </div>
  </aside>

  <div class="shell-main">
    <!-- Top bar: page title left, centred wordmark, bell + user chip right -->
    <header class="topbar">
      <div class="topbar-left">
        <button class="topbar-menu" type="button" aria-label="Open navigation menu" aria-expanded="false" aria-controls="admin-sidebar" data-drawer-toggle>
          <span class="topbar-menu-bars" aria-hidden="true"><span></span><span></span><span></span></span>
        </button>
        <h1 class="topbar-title"><?= drade_h($adminTitle) ?></h1>
      </div>
      <p class="topbar-wordmark">Drade Consulting &middot; Booking Admin</p>
      <div class="topbar-tools">
        <?php if ($adminUser !== null): ?>
        <div class="bell-wrap">
          <button class="bell" type="button" aria-haspopup="true" aria-expanded="false" aria-controls="bell-menu" data-menu-toggle="#bell-menu"
                  aria-label="Notifications<?= $adminUnread > 0 ? ' (' . $adminUnread . ' unread)' : '' ?>">
            <?= drade_icon('bell', 18) ?>
            <?php if ($adminUnread > 0): ?><span class="bell-dot" aria-hidden="true"></span><?php endif; ?>
          </button>
          <div class="menu-pop bell-menu" id="bell-menu" hidden>
            <p class="menu-head">Notifications<?php if ($adminUnread > 0): ?><span class="tab-count"><?= (int) $adminUnread ?> unread</span><?php endif; ?></p>
            <?php if (!$adminNotifsOk): ?>
              <p class="menu-empty">Notifications are being set up.</p>
            <?php elseif ($adminNotifs === []): ?>
              <p class="menu-empty">No unread notifications.</p>
            <?php else: ?>
              <ul class="menu-list">
                <?php foreach ($adminNotifs as $n): ?>
                  <?php
                    $when = (string) ($n['created_at'] ?? '');
                    $ts   = $when !== '' ? strtotime($when) : false;
                    $whenTxt = $ts ? date('j M, H:i', $ts) : $when;
                  ?>
                  <li class="notif-item">
                    <span class="notif-title"><?= drade_h((string) ($n['title'] ?? '')) ?></span>
                    <span class="notif-when"><?= drade_h($whenTxt) ?></span>
                  </li>
                <?php endforeach; ?>
              </ul>
              <?php if ($adminUnread > count($adminNotifs)): ?>
                <p class="menu-foot"><?= (int) ($adminUnread - count($adminNotifs)) ?> more unread</p>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        </div>
        <?php endif; ?>

        <?php if ($adminUser !== null): ?>
        <div class="user-wrap">
          <button class="user-chip" type="button" aria-haspopup="true" aria-expanded="false" aria-controls="user-menu" data-menu-toggle="#user-menu">
            <span class="user-chip-avatar" aria-hidden="true"><?= drade_h($adminInitials) ?></span>
            <span class="user-chip-meta">
              <span class="user-chip-name"><?= drade_h($adminDisplayName) ?></span>
              <span class="user-chip-role"><?= drade_h($adminRoleLabel) ?></span>
            </span>
            <span class="user-chip-caret" aria-hidden="true"></span>
          </button>
          <div class="menu-pop user-menu" id="user-menu" hidden>
            <p class="menu-head">Signed in as</p>
            <p class="user-menu-id">
              <strong><?= drade_h($adminDisplayName) ?></strong>
              <span><?= drade_h((string) ($adminUser['email'] ?? '')) ?></span>
            </p>
            <div class="menu-sep" role="presentation"></div>
            <?php if ($isAdmin): ?>
            <a class="menu-link" href="settings.php">Settings</a>
            <?php endif; ?>
            <a class="menu-link" href="logout.php">Log out</a>
          </div>
        </div>
        <?php endif; ?>
      </div>
    </header>

    <main class="dashboard" id="admin-main">
