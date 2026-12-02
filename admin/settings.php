<?php
/**
 * Drade Consulting - admin settings console (Admin v2).
 *
 * Six tabbed panels driven by ?tab= (no-JS links):
 *   spaces        - list + edit venues (name/capacity/description/image_url/active)
 *   rates         - CRUD over the `rates` table (admin-only)
 *   rules         - booking_rules_* settings keys
 *   payments      - payments_* settings keys (+ TEST badge)
 *   notifications - notify_email/booking_email/whatsapp_* keys
 *   staff         - staff_users accounts (admin-only)
 *
 * Viewing requires any authenticated staff; every save branch requires the
 * 'admin' role. All writes are prepared INSERT ... ON DUPLICATE KEY UPDATE and
 * all output is escaped. Secrets stay in the server-only config file.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';

drade_require_admin();
$pdo = drade_db();

// --- Input helpers (bad input must never reach the DB/UI unchecked). ----------

/**
 * Read a trimmed string from $_POST ('' when missing/not a string).
 */
$postString = static function (string $key, int $max = 255): string {
    $v = $_POST[$key] ?? null;
    if (!is_string($v)) {
        return '';
    }
    return drade_sanitize_text($v, $max);
};

/**
 * Read a 0/1 flag from $_POST (checked = 1, absent = 0).
 */
$postFlag = static function (string $key): string {
    return isset($_POST[$key]) && (string) $_POST[$key] === '1' ? '1' : '0';
};

/**
 * Read a non-negative integer from $_POST, clamped to [$min,$max].
 */
$postInt = static function (string $key, int $min = 0, int $max = PHP_INT_MAX): int {
    $v = $_POST[$key] ?? null;
    $n = is_numeric($v) ? (int) $v : 0;
    if ($n < $min) {
        $n = $min;
    }
    if ($n > $max) {
        $n = $max;
    }
    return $n;
};

/**
 * Reusable prepared "settings" upsert.
 *
 * @param array<string,string> $pairs key => value
 */
$saveSettings = static function (PDO $pdo, array $pairs): void {
    $stmt = $pdo->prepare(
        'INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES (:k, :v)'
        . ' ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)'
    );
    foreach ($pairs as $k => $v) {
        $stmt->execute([':k' => $k, ':v' => $v]);
    }
};

/** PRG redirect back to a tab (list of allowed tabs prevents header injection). */
$redirectTab = static function (string $tab): void {
    header('Location: settings.php?tab=' . rawurlencode($tab));
    exit;
};

$validTabs = ['spaces', 'rates', 'rules', 'payments', 'notifications', 'staff'];

// --- Small local staff helpers (closures: no global namespace pollution) ----

/** Fetch a single staff row by id, or null. */
$fetchStaff = static function (PDO $pdo, int $id): ?array {
    $stmt = $pdo->prepare(
        'SELECT `id`, `email`, `name`, `role`, `active` FROM `staff_users` WHERE `id` = :id LIMIT 1'
    );
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
};

/** Count active admin accounts (used to protect the final active admin). */
$activeAdminCount = static function (PDO $pdo): int {
    return (int) $pdo->query(
        "SELECT COUNT(*) FROM `staff_users` WHERE `role` = 'admin' AND `active` = 1"
    )->fetchColumn();
};

/** List staff accounts without ever selecting the password hash. */
$listStaff = static function (PDO $pdo): array {
    return $pdo->query(
        'SELECT `id`, `email`, `name`, `role`, `active`, `created_at`, `last_login_at`'
        . ' FROM `staff_users` ORDER BY `role` ASC, `email` ASC'
    )->fetchAll() ?: [];
};

// --- POST handling -----------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!drade_csrf_check()) {
        $_SESSION['flash_error'] = 'Your session expired. Please try again.';
        header('Location: settings.php');
        exit;
    }

    // Every write is admin-only; staff may view but never save.
    drade_require_admin_role('admin');

    $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
    $tab    = isset($_POST['tab']) && is_string($_POST['tab']) ? $_POST['tab'] : 'spaces';
    $tab    = in_array($tab, $validTabs, true) ? $tab : 'spaces';

    $errors = [];

    try {
        if ($action === 'save_space') {
            $venueId = $postInt('venue_id', 0);
            $name    = $postString('name', 120);
            $capRaw  = $postString('capacity', 10);
            $descr   = $postString('description', 5000);
            $image   = $postString('image_url', 255);
            $active  = $postFlag('active');

            if ($venueId <= 0) {
                $errors[] = 'Choose a space to save.';
            }
            if ($name === '') {
                $errors[] = 'A space name is required.';
            }
            if ($image !== '' && filter_var($image, FILTER_VALIDATE_URL) === false
                && strpos($image, '/') !== 0) {
                $errors[] = 'Image URL must be a full URL or an absolute path starting with /.';
            }
            // Capacity is optional; empty string stores NULL.
            $capacity = $capRaw === '' ? null : $postInt('capacity', 0, 1000000);

            if ($errors === []) {
                $stmt = $pdo->prepare(
                    'UPDATE `venues` SET `name` = :n, `capacity` = :c, `description` = :d,'
                    . ' `image_url` = :i, `active` = :a WHERE `id` = :id'
                );
                $stmt->execute([
                    ':n'  => $name,
                    ':c'  => $capacity,
                    ':d'  => $descr,
                    ':i'  => $image,
                    ':a'  => $active,
                    ':id' => $venueId,
                ]);
                $_SESSION['flash_success'] = 'Space saved.';
            }
        } elseif ($action === 'save_rules') {
            $minNotice = $postInt('booking_rules_min_notice_hours', 0, 8760);
            $maxAdv    = $postInt('booking_rules_max_advance_days', 1, 3650);
            $minHours  = $postInt('booking_rules_min_hours', 1, 720);
            $reqDep    = $postFlag('booking_rules_require_deposit');
            $depPct    = $postInt('booking_rules_deposit_pct', 0, 100);
            $rulesText = $postString('booking_rules_text', 5000);

            if ($reqDep === '1' && $depPct < 1) {
                $errors[] = 'Deposit percentage must be at least 1 when a deposit is required.';
            }

            if ($errors === []) {
                $saveSettings($pdo, [
                    'booking_rules_min_notice_hours' => (string) $minNotice,
                    'booking_rules_max_advance_days' => (string) $maxAdv,
                    'booking_rules_min_hours'        => (string) $minHours,
                    'booking_rules_require_deposit'  => $reqDep,
                    'booking_rules_deposit_pct'      => (string) $depPct,
                    'booking_rules_text'             => $rulesText,
                ]);
                $_SESSION['flash_success'] = 'Booking rules saved.';
            }
        } elseif ($action === 'save_payments') {
            $gateway   = $postString('payments_gateway', 40);
            $testMode  = $postFlag('payments_test_mode');
            $expiry    = $postInt('payments_link_expiry_hours', 1, 720);
            $currency  = strtoupper($postString('payments_currency', 3));
            $decimals  = $postFlag('payments_display_decimals');

            $allowedGw = ['paystack'];
            if (!in_array($gateway, $allowedGw, true)) {
                $errors[] = 'Unsupported payment gateway.';
            }
            if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                $errors[] = 'Currency must be a three-letter ISO code (e.g. NGN).';
            }

            if ($errors === []) {
                $saveSettings($pdo, [
                    'payments_gateway'           => $gateway,
                    'payments_test_mode'         => $testMode,
                    'payments_link_expiry_hours' => (string) $expiry,
                    'payments_currency'          => $currency,
                    'payments_display_decimals'  => $decimals,
                ]);
                $_SESSION['flash_success'] = 'Payment settings saved.';
            }
        } elseif ($action === 'save_notifications') {
            $notifyEmail  = $postString('notify_email', 150);
            $bookingEmail = $postString('booking_email', 150);
            $waEnabled    = $postFlag('whatsapp_enabled');
            $waNumber     = preg_replace('/[^0-9]/', '', $postString('whatsapp_number', 20));
            $waNumber     = is_string($waNumber) ? $waNumber : '';

            if ($notifyEmail !== '' && filter_var($notifyEmail, FILTER_VALIDATE_EMAIL) === false) {
                $errors[] = 'Enter a valid staff notification email.';
            }
            if ($bookingEmail !== '' && filter_var($bookingEmail, FILTER_VALIDATE_EMAIL) === false) {
                $errors[] = 'Enter a valid booking sender email.';
            }
            if ($waEnabled === '1' && $waNumber === '') {
                $errors[] = 'A WhatsApp number is required when click-to-chat is enabled.';
            }

            if ($errors === []) {
                $saveSettings($pdo, [
                    'notify_email'     => $notifyEmail,
                    'booking_email'    => $bookingEmail,
                    'whatsapp_enabled' => $waEnabled,
                    'whatsapp_number'  => $waNumber,
                ]);
                $_SESSION['flash_success'] = 'Notification settings saved.';
            }
        } elseif ($action === 'add_rate') {
            $venueId = $postInt('venue_id', 0);
            $label   = $postString('label', 120);
            $price   = $postString('price_ngn', 20);
            $unit    = $postString('unit', 10);
            $active  = $postFlag('active');

            if (!in_array($unit, ['hour', 'day', 'flat'], true)) {
                $unit = 'flat';
            }
            if ($venueId <= 0) {
                $errors[] = 'Choose the venue this rate applies to.';
            }
            if ($label === '') {
                $errors[] = 'A rate label is required.';
            }
            // Major units (NGN) -> minor units (kobo), rounded to avoid float drift.
            $priceKobo = (int) round(((float) $price) * 100);
            if ($priceKobo < 0) {
                $priceKobo = 0;
            }

            if ($errors === []) {
                $stmt = $pdo->prepare(
                    'INSERT INTO `rates` (`venue_id`, `label`, `price_kobo`, `unit`, `active`)'
                    . ' VALUES (:v, :l, :p, :u, :a)'
                );
                $stmt->execute([
                    ':v' => $venueId, ':l' => $label, ':p' => $priceKobo,
                    ':u' => $unit, ':a' => $active,
                ]);
                $_SESSION['flash_success'] = 'Rate added.';
            }
        } elseif ($action === 'delete_rate') {
            $rateId = $postInt('rate_id', 0);
            if ($rateId <= 0) {
                $errors[] = 'That rate no longer exists.';
            }
            if ($errors === []) {
                $stmt = $pdo->prepare('DELETE FROM `rates` WHERE `id` = :id');
                $stmt->execute([':id' => $rateId]);
                if ($stmt->rowCount() === 0) {
                    $errors[] = 'That rate no longer exists.';
                } else {
                    $_SESSION['flash_success'] = 'Rate deleted.';
                }
            }
        } elseif ($action === 'create_staff') {
            $name  = $postString('name', 120);
            $email = strtolower($postString('email', 150));
            $role  = $postString('role', 10) === 'admin' ? 'admin' : 'staff';
            $temp  = $_POST['password'] ?? null;

            if ($name === '') {
                $errors[] = 'A staff name is required.';
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $errors[] = 'Enter a valid staff email address.';
            }
            if (!is_string($temp) || strlen($temp) < 8) {
                $errors[] = 'The temporary password must be at least 8 characters.';
            }

            if ($errors === []) {
                $dup = $pdo->prepare('SELECT 1 FROM `staff_users` WHERE `email` = :e LIMIT 1');
                $dup->execute([':e' => $email]);
                if ($dup->fetchColumn() !== false) {
                    $errors[] = 'An account with that email already exists.';
                }
            }

            if ($errors === []) {
                $hash = password_hash((string) $temp, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare(
                    'INSERT INTO `staff_users` (`email`, `password_hash`, `name`, `role`, `active`)'
                    . ' VALUES (:e, :h, :n, :r, 1)'
                );
                $stmt->execute([':e' => $email, ':h' => $hash, ':n' => $name, ':r' => $role]);
                $_SESSION['flash_success'] = 'Staff account created.';
            }
        } elseif ($action === 'toggle_staff') {
            $staffId = $postInt('staff_id', 0);
            $toActive = $postFlag('active');

            $target = $staffId > 0 ? $fetchStaff($pdo, $staffId) : null;
            if ($target === null) {
                $errors[] = 'That staff account no longer exists.';
            } elseif ((string) $target['role'] === 'admin'
                && (int) $target['active'] === 1
                && $toActive === '0'
                && $activeAdminCount($pdo) <= 1) {
                // Fast-path notice; the guarded UPDATE below is authoritative.
                $errors[] = 'At least one active admin must remain.';
            }

            if ($errors === []) {
                if ($toActive === '0') {
                    // Atomic guard: deactivate only if another active admin remains.
                    $stmt = $pdo->prepare(
                        "UPDATE `staff_users` SET `active` = 0"
                        . " WHERE `id` = :id AND `role` = 'admin' AND `active` = 1"
                        . " AND (SELECT cnt FROM (SELECT COUNT(*) cnt FROM `staff_users`"
                        . " WHERE `role` = 'admin' AND `active` = 1) x) > 1"
                    );
                    $stmt->execute([':id' => $staffId]);
                    if ($stmt->rowCount() === 0) {
                        // Active admin count unchanged: either not an active admin, or it is the last one.
                        $stillActive = $fetchStaff($pdo, $staffId);
                        if ($stillActive !== null && (int) $stillActive['active'] === 1) {
                            $errors[] = 'At least one active admin must remain.';
                        } else {
                            $stmt = $pdo->prepare('UPDATE `staff_users` SET `active` = 0 WHERE `id` = :id');
                            $stmt->execute([':id' => $staffId]);
                            $_SESSION['flash_success'] = 'Account deactivated.';
                        }
                    } else {
                        $_SESSION['flash_success'] = 'Account deactivated.';
                    }
                } else {
                    $stmt = $pdo->prepare('UPDATE `staff_users` SET `active` = 1 WHERE `id` = :id');
                    $stmt->execute([':id' => $staffId]);
                    $_SESSION['flash_success'] = 'Account activated.';
                }
            }
        } elseif ($action === 'change_staff_role') {
            $staffId = $postInt('staff_id', 0);
            $newRole = $postString('role', 10) === 'admin' ? 'admin' : 'staff';

            $target = $staffId > 0 ? $fetchStaff($pdo, $staffId) : null;
            if ($target === null) {
                $errors[] = 'That staff account no longer exists.';
            } elseif ($newRole === 'staff'
                && (string) $target['role'] === 'admin'
                && (int) $target['active'] === 1
                && $activeAdminCount($pdo) <= 1) {
                // Fast-path notice; the guarded UPDATE below is authoritative.
                $errors[] = 'At least one active admin must remain.';
            }

            if ($errors === []) {
                if ($newRole === 'staff') {
                    // Atomic guard: demote only if another active admin remains.
                    $stmt = $pdo->prepare(
                        "UPDATE `staff_users` SET `role` = 'staff'"
                        . " WHERE `id` = :id AND `role` = 'admin' AND `active` = 1"
                        . " AND (SELECT cnt FROM (SELECT COUNT(*) cnt FROM `staff_users`"
                        . " WHERE `role` = 'admin' AND `active` = 1) x) > 1"
                    );
                    $stmt->execute([':id' => $staffId]);
                    if ($stmt->rowCount() === 0) {
                        // Guard failed: still an active admin (the last one), or not an admin at all.
                        $stillAdmin = $fetchStaff($pdo, $staffId);
                        if ($stillAdmin !== null && (string) $stillAdmin['role'] === 'admin'
                            && (int) $stillAdmin['active'] === 1) {
                            $errors[] = 'At least one active admin must remain.';
                        } else {
                            $stmt = $pdo->prepare('UPDATE `staff_users` SET `role` = :r WHERE `id` = :id');
                            $stmt->execute([':r' => $newRole, ':id' => $staffId]);
                            $_SESSION['flash_success'] = 'Role updated.';
                        }
                    } else {
                        $_SESSION['flash_success'] = 'Role updated.';
                    }
                } else {
                    $stmt = $pdo->prepare('UPDATE `staff_users` SET `role` = :r WHERE `id` = :id');
                    $stmt->execute([':r' => $newRole, ':id' => $staffId]);
                    $_SESSION['flash_success'] = 'Role updated.';
                }
            }
        } else {
            $errors[] = 'Unknown action.';
        }
    } catch (Throwable $e) {
        drade_log_error('settings action failed: ' . $e->getMessage());
        $errors[] = 'The change could not be saved. Please try again.';
    }

    if ($errors !== []) {
        $_SESSION['flash_error'] = implode(' ', $errors);
    }

    $redirectTab($tab);
}

// --- GET: load data for the active tab ---------------------------------------
$flashSuccess = isset($_SESSION['flash_success']) && is_string($_SESSION['flash_success']) ? $_SESSION['flash_success'] : '';
$flashError   = isset($_SESSION['flash_error']) && is_string($_SESSION['flash_error']) ? $_SESSION['flash_error'] : '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$currentUser = drade_admin_user();
$currentRole = is_array($currentUser) ? (string) ($currentUser['role'] ?? 'staff') : 'staff';
$isAdmin     = $currentRole === 'admin';

$activeTab = isset($_GET['tab']) && is_string($_GET['tab']) ? $_GET['tab'] : 'spaces';
if (!in_array($activeTab, $validTabs, true)) {
    $activeTab = 'spaces';
}

// All settings keys are read once into $current.
$current = [];
$venues  = [];
$rates   = [];
$staff   = [];
try {
    $stmt = $pdo->query('SELECT `setting_key`, `setting_value` FROM `settings`');
    foreach ($stmt->fetchAll() as $row) {
        $current[(string) $row['setting_key']] = (string) ($row['setting_value'] ?? '');
    }

    if ($activeTab === 'spaces' || $activeTab === 'rates') {
        $venues = $pdo->query(
            'SELECT `id`, `key`, `name`, `capacity`, `description`, `image_url`, `active`'
            . ' FROM `venues` ORDER BY `id` ASC'
        )->fetchAll() ?: [];
    }
    if ($activeTab === 'rates') {
        $rates = $pdo->query(
            'SELECT r.`id`, r.`venue_id`, r.`label`, r.`price_kobo`, r.`unit`, r.`active`,'
            . ' v.`name` AS venue_name FROM `rates` r'
            . ' INNER JOIN `venues` v ON v.`id` = r.`venue_id`'
            . ' ORDER BY v.`name` ASC, r.`label` ASC'
        )->fetchAll() ?: [];
    }
    if ($activeTab === 'staff') {
        $staff = $listStaff($pdo);
    }
} catch (Throwable $e) {
    drade_log_error('settings load failed: ' . $e->getMessage());
}

/** Read one setting value with a fallback default. */
$setting = static function (array $current, string $key, string $default = ''): string {
    return array_key_exists($key, $current) ? $current[$key] : $default;
};

$lastAdmin = $isAdmin ? ($activeAdminCount($pdo) <= 1) : true;

$adminTitle  = 'Settings';
$adminActive = $activeTab === 'staff' ? 'staff' : 'settings';
require __DIR__ . '/partials/header.php';
?>

<?php if ($flashSuccess !== ''): ?>
  <div class="notice success" role="status"><?= drade_h($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="notice error" role="alert"><?= drade_h($flashError) ?></div>
<?php endif; ?>

<!-- Tabbed settings navigation: plain links so it works without JavaScript. -->
<nav class="tabs settings-tabs" aria-label="Settings sections">
  <?php
    $tabLabels = [
        'spaces'        => 'Spaces',
        'rates'         => 'Rates',
        'rules'         => 'Booking Rules',
        'payments'      => 'Payments',
        'notifications' => 'Notifications',
        'staff'         => 'Staff Access',
    ];
  ?>
  <?php foreach ($tabLabels as $key => $label): ?>
    <a href="settings.php?tab=<?= drade_h($key) ?>"<?= $activeTab === $key ? ' class="active" aria-current="page"' : '' ?>><?= drade_h($label) ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($isAdmin): ?>
  <p class="help" style="margin:-12px 0 18px;">You can view and edit every section.</p>
<?php else: ?>
  <p class="help" style="margin:-12px 0 18px;">You have read-only access. Saving changes requires the admin role.</p>
<?php endif; ?>

<?php if ($activeTab === 'spaces'): ?>
  <div class="settings-panel">
    <div class="settings-split">
      <section class="panel-card">
        <h2 class="panel-card-title">Spaces</h2>
        <div class="space-list">
          <?php if ($venues === []): ?>
            <div class="empty"><i aria-hidden="true">&#9633;</i><strong>No spaces yet</strong><span>Spaces appear here once venues are seeded.</span></div>
          <?php else: ?>
            <?php foreach ($venues as $v): ?>
              <div class="space-item">
                <div>
                  <div class="space-item-title"><?= drade_h((string) $v['name']) ?></div>
                  <div class="space-item-meta">
                    <?= drade_h((string) $v['key']) ?>
                    <?php if ($v['capacity'] !== null): ?>&middot; up to <?= (int) $v['capacity'] ?> guests<?php endif; ?>
                  </div>
                </div>
                <span class="badge<?= (int) $v['active'] === 1 ? ' badge-gold' : '' ?>"><?= (int) $v['active'] === 1 ? 'Active' : 'Hidden' ?></span>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </section>

      <section class="panel-card record-detail">
        <h2 class="panel-card-title">Edit a space</h2>
        <?php if (!$isAdmin): ?>
          <p class="is-empty">Editing is admin-only.</p>
        <?php else: ?>
          <form method="post" action="settings.php?tab=spaces" class="record-settings-form space-editor">
            <?= drade_csrf_field() ?>
            <input type="hidden" name="action" value="save_space">
            <input type="hidden" name="tab" value="spaces">
            <label>Space
              <select name="venue_id" required>
                <?php foreach ($venues as $v): ?>
                  <option value="<?= (int) $v['id'] ?>"><?= drade_h((string) $v['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label>Name
              <input type="text" name="name" maxlength="120" required>
            </label>
            <label>Capacity (guests)
              <input type="number" name="capacity" min="0" step="1" inputmode="numeric" placeholder="Leave blank if unlimited">
            </label>
            <label>Description
              <textarea name="description" rows="4" maxlength="5000"></textarea>
            </label>
            <label>Image URL
              <input type="text" name="image_url" maxlength="255" placeholder="/assets/images/... or https://...">
            </label>
            <label class="checkbox-row">
              <input type="checkbox" name="active" value="1" checked>
              <span>Active (visible to customers)</span>
            </label>
            <button class="btn" type="submit">Save space</button>
          </form>
          <p class="help">Pick the space in the dropdown, then fill in the fields you want to update.</p>
        <?php endif; ?>
      </section>
    </div>
  </div>

<?php elseif ($activeTab === 'rates'): ?>
  <div class="settings-panel">
    <section class="panel-card">
      <h2 class="panel-card-title">Current rates</h2>
      <?php if ($rates === []): ?>
        <div class="empty"><i aria-hidden="true">&#9633;</i><strong>No rates yet</strong><span>Add the first rate on the right.</span></div>
      <?php else: ?>
        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr><th>Venue</th><th>Label</th><th>Price</th><th>Unit</th><th>Status</th><th></th></tr>
            </thead>
            <tbody>
              <?php foreach ($rates as $r): ?>
                <tr>
                  <td><?= drade_h((string) $r['venue_name']) ?></td>
                  <td><?= drade_h((string) $r['label']) ?></td>
                  <td class="cell-amount"><?= drade_h(drade_money_display((int) $r['price_kobo'], 'NGN')) ?></td>
                  <td><?= drade_h(ucfirst((string) $r['unit'])) ?></td>
                  <td><span class="badge<?= (int) $r['active'] === 1 ? ' badge-gold' : '' ?>"><?= (int) $r['active'] === 1 ? 'Active' : 'Off' ?></span></td>
                  <td>
                    <?php if ($isAdmin): ?>
                      <form method="post" action="settings.php?tab=rates" class="record-simple-form">
                        <?= drade_csrf_field() ?>
                        <input type="hidden" name="action" value="delete_rate">
                        <input type="hidden" name="tab" value="rates">
                        <input type="hidden" name="rate_id" value="<?= (int) $r['id'] ?>">
                        <button class="btn btn-outline" type="submit">Delete</button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>

    <section class="panel-card record-detail">
      <h2 class="panel-card-title">Add a rate</h2>
      <?php if (!$isAdmin): ?>
        <p class="is-empty">Editing rates is admin-only.</p>
      <?php else: ?>
        <form method="post" action="settings.php?tab=rates" class="record-settings-form space-editor">
          <?= drade_csrf_field() ?>
          <input type="hidden" name="action" value="add_rate">
          <input type="hidden" name="tab" value="rates">
          <label>Venue
            <select name="venue_id" required>
              <?php foreach ($venues as $v): ?>
                <option value="<?= (int) $v['id'] ?>"><?= drade_h((string) $v['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label>Label
            <input type="text" name="label" maxlength="120" required placeholder="e.g. Weekday full day">
          </label>
          <label>Price (NGN)
            <input type="number" name="price_ngn" min="0" step="0.01" inputmode="decimal" required placeholder="e.g. 150000">
          </label>
          <label>Unit
            <select name="unit">
              <option value="hour">Per hour</option>
              <option value="day">Per day</option>
              <option value="flat" selected>Flat</option>
            </select>
          </label>
          <label class="checkbox-row">
            <input type="checkbox" name="active" value="1" checked>
            <span>Active</span>
          </label>
          <button class="btn" type="submit">Add rate</button>
        </form>
      <?php endif; ?>
    </section>
  </div>

<?php elseif ($activeTab === 'rules'): ?>
  <div class="settings-panel">
    <section class="panel-card">
      <h2 class="panel-card-title">Booking rules</h2>
      <?php if (!$isAdmin): ?>
        <p class="is-empty">Editing is admin-only.</p>
      <?php else: ?>
        <form method="post" action="settings.php?tab=rules" class="record-settings-form">
          <?= drade_csrf_field() ?>
          <input type="hidden" name="action" value="save_rules">
          <input type="hidden" name="tab" value="rules">
          <label>Minimum notice (hours)
            <input type="number" name="booking_rules_min_notice_hours" min="0" step="1" inputmode="numeric" value="<?= (int) $setting($current, 'booking_rules_min_notice_hours', '24') ?>">
          </label>
          <p class="help">How far ahead a customer must book.</p>
          <label>Maximum advance (days)
            <input type="number" name="booking_rules_max_advance_days" min="1" step="1" inputmode="numeric" value="<?= (int) $setting($current, 'booking_rules_max_advance_days', '180') ?>">
          </label>
          <p class="help">How far into the future the calendar opens.</p>
          <label>Minimum duration (hours)
            <input type="number" name="booking_rules_min_hours" min="1" step="1" inputmode="numeric" value="<?= (int) $setting($current, 'booking_rules_min_hours', '1') ?>">
          </label>
          <label class="checkbox-row">
            <input type="checkbox" name="booking_rules_require_deposit" value="1"<?= $setting($current, 'booking_rules_require_deposit', '0') === '1' ? ' checked' : '' ?>>
            <span>Require a deposit before confirming</span>
          </label>
          <label>Deposit amount (%)
            <input type="number" name="booking_rules_deposit_pct" min="0" max="100" step="1" inputmode="numeric" value="<?= (int) $setting($current, 'booking_rules_deposit_pct', '50') ?>">
          </label>
          <label>Customer-facing rules text
            <textarea name="booking_rules_text" rows="5" maxlength="5000"><?= drade_h($setting($current, 'booking_rules_text', '')) ?></textarea>
          </label>
          <button class="btn" type="submit">Save booking rules</button>
        </form>
      <?php endif; ?>
    </section>
  </div>

<?php elseif ($activeTab === 'payments'): ?>
  <div class="settings-panel">
    <section class="panel-card">
      <h2 class="panel-card-title">
        Payments
        <?php if ($setting($current, 'payments_test_mode', '1') === '1'): ?>
          <span class="status-pill status-reviewing">TEST</span>
        <?php endif; ?>
      </h2>
      <?php if (!$isAdmin): ?>
        <p class="is-empty">Editing is admin-only.</p>
      <?php else: ?>
        <form method="post" action="settings.php?tab=payments" class="record-settings-form">
          <?= drade_csrf_field() ?>
          <input type="hidden" name="action" value="save_payments">
          <input type="hidden" name="tab" value="payments">
          <label>Active gateway
            <select name="payments_gateway">
              <?php $gw = $setting($current, 'payments_gateway', 'paystack'); ?>
              <option value="paystack"<?= $gw === 'paystack' ? ' selected' : '' ?>>Paystack</option>
            </select>
          </label>
          <label class="checkbox-row">
            <input type="checkbox" name="payments_test_mode" value="1"<?= $setting($current, 'payments_test_mode', '1') === '1' ? ' checked' : '' ?>>
            <span>Test mode (no real charges)</span>
          </label>
          <label>Payment link expiry (hours)
            <input type="number" name="payments_link_expiry_hours" min="1" step="1" inputmode="numeric" value="<?= (int) $setting($current, 'payments_link_expiry_hours', '24') ?>">
          </label>
          <label>Display currency
            <input type="text" name="payments_currency" maxlength="3" value="<?= drade_h($setting($current, 'payments_currency', 'NGN')) ?>">
          </label>
          <label class="checkbox-row">
            <input type="checkbox" name="payments_display_decimals" value="1"<?= $setting($current, 'payments_display_decimals', '0') === '1' ? ' checked' : '' ?>>
            <span>Show decimals in prices</span>
          </label>
          <button class="btn" type="submit">Save payment settings</button>
        </form>
      <?php endif; ?>
      <p class="help">Gateway keys (Paystack secret/public) and SMTP credentials are stored on the server only and are never editable from this screen.</p>
    </section>
  </div>

<?php elseif ($activeTab === 'notifications'): ?>
  <div class="settings-panel">
    <section class="panel-card">
      <h2 class="panel-card-title">Notifications</h2>
      <?php if (!$isAdmin): ?>
        <p class="is-empty">Editing is admin-only.</p>
      <?php else: ?>
        <form method="post" action="settings.php?tab=notifications" class="record-settings-form">
          <?= drade_csrf_field() ?>
          <input type="hidden" name="action" value="save_notifications">
          <input type="hidden" name="tab" value="notifications">
          <label>Staff notification email
            <input type="email" name="notify_email" maxlength="150" value="<?= drade_h($setting($current, 'notify_email', '')) ?>">
          </label>
          <p class="help">Where new booking requests are sent.</p>
          <label>Booking sender email
            <input type="email" name="booking_email" maxlength="150" value="<?= drade_h($setting($current, 'booking_email', '')) ?>">
          </label>
          <p class="help">From address for outgoing booking emails.</p>
          <label class="checkbox-row">
            <input type="checkbox" name="whatsapp_enabled" value="1"<?= $setting($current, 'whatsapp_enabled', '0') === '1' ? ' checked' : '' ?>>
            <span>WhatsApp click-to-chat enabled</span>
          </label>
          <label>WhatsApp number
            <input type="text" name="whatsapp_number" inputmode="numeric" value="<?= drade_h($setting($current, 'whatsapp_number', '')) ?>">
          </label>
          <p class="help">Digits only, with country code (e.g. 2347055555987).</p>
          <button class="btn" type="submit">Save notification settings</button>
        </form>
      <?php endif; ?>
    </section>
  </div>

<?php elseif ($activeTab === 'staff'): ?>
  <div class="settings-panel">
    <section class="panel-card">
      <h2 class="panel-card-title">Staff accounts</h2>
      <?php if ($staff === []): ?>
        <div class="empty"><i aria-hidden="true">&#9633;</i><strong>No staff accounts</strong><span>Create the first account on the right.</span></div>
      <?php else: ?>
        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th></th></tr>
            </thead>
            <tbody>
              <?php foreach ($staff as $s): ?>
                <?php
                  $sId     = (int) $s['id'];
                  $sRole   = (string) $s['role'];
                  $sActive = (int) $s['active'] === 1;
                  $isLastActiveAdmin = $sRole === 'admin' && $sActive && $lastAdmin;
                ?>
                <tr>
                  <td><?= drade_h((string) $s['name']) ?></td>
                  <td><?= drade_h((string) $s['email']) ?></td>
                  <td><span class="badge<?= $sRole === 'admin' ? ' badge-gold' : '' ?>"><?= drade_h($sRole) ?></span></td>
                  <td><span class="status-pill <?= $sActive ? 'status-confirmed' : 'status-declined' ?>"><?= $sActive ? 'Active' : 'Disabled' ?></span></td>
                  <td>
                    <?php if ($isAdmin): ?>
                      <div class="cell-actions">
                        <form method="post" action="settings.php?tab=staff" class="record-simple-form">
                          <?= drade_csrf_field() ?>
                          <input type="hidden" name="action" value="toggle_staff">
                          <input type="hidden" name="tab" value="staff">
                          <input type="hidden" name="staff_id" value="<?= $sId ?>">
                          <input type="hidden" name="active" value="<?= $sActive ? '0' : '1' ?>">
                          <button class="btn btn-outline" type="submit"<?= ($sActive && $isLastActiveAdmin) ? ' disabled title="Cannot deactivate the last active admin"' : '' ?>>
                            <?= $sActive ? 'Deactivate' : 'Activate' ?>
                          </button>
                        </form>
                        <form method="post" action="settings.php?tab=staff" class="record-simple-form">
                          <?= drade_csrf_field() ?>
                          <input type="hidden" name="action" value="change_staff_role">
                          <input type="hidden" name="tab" value="staff">
                          <input type="hidden" name="staff_id" value="<?= $sId ?>">
                          <input type="hidden" name="role" value="<?= $sRole === 'admin' ? 'staff' : 'admin' ?>">
                          <button class="btn btn-outline" type="submit"<?= ($sRole === 'admin' && $isLastActiveAdmin) ? ' disabled title="Cannot demote the last active admin"' : '' ?>>
                            <?= $sRole === 'admin' ? 'Make staff' : 'Make admin' ?>
                          </button>
                        </form>
                      </div>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
      <?php if ($lastAdmin && $isAdmin): ?>
        <p class="help">At least one active admin must remain. The last active admin cannot be deactivated or demoted.</p>
      <?php endif; ?>
    </section>

    <section class="panel-card record-detail">
      <h2 class="panel-card-title">Create a staff account</h2>
      <?php if (!$isAdmin): ?>
        <p class="is-empty">Creating staff accounts is admin-only.</p>
      <?php else: ?>
        <form method="post" action="settings.php?tab=staff" class="record-settings-form space-editor">
          <?= drade_csrf_field() ?>
          <input type="hidden" name="action" value="create_staff">
          <input type="hidden" name="tab" value="staff">
          <label>Name
            <input type="text" name="name" maxlength="120" required>
          </label>
          <label>Email
            <input type="email" name="email" maxlength="150" required>
          </label>
          <label>Role
            <select name="role">
              <option value="staff" selected>Staff</option>
              <option value="admin">Admin</option>
            </select>
          </label>
          <label>Temporary password
            <input type="password" name="password" minlength="8" autocomplete="new-password" required placeholder="At least 8 characters">
          </label>
          <p class="help">Share this temporary password securely; the user should change it after first login.</p>
          <button class="btn" type="submit">Create account</button>
        </form>
      <?php endif; ?>
    </section>
  </div>
<?php endif; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
