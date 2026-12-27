<?php
/**
 * Drade Consulting - admin settings console (Admin v2).
 *
 * Four visible tabbed panels driven by ?tab= (no-JS links):
 *   spaces        - list + edit venues (name/capacity/price/description/image/active)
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

// This page is admin-only now; staff get the branded 403.
drade_require_admin_role('admin');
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
            $priceRaw = $postString('price_ngn', 20);
            $priceUnit = $postString('price_unit', 10);
            if (!in_array($priceUnit, ['day', 'flat'], true)) {
                $priceUnit = 'day';
            }
            // Accept formatted NGN (e.g. "150,000") and store kobo.
            $priceClean = str_replace([',', ' '], '', $priceRaw);
            $priceKobo  = 0;

            if ($venueId <= 0) {
                $errors[] = 'Choose a space to save.';
            }
            if ($name === '') {
                $errors[] = 'A space name is required.';
            }
            if ($priceClean !== '' && !is_numeric($priceClean)) {
                $errors[] = 'Enter the price as a number (e.g. 150000).';
            } elseif ($priceClean !== '') {
                $priceKobo = (int) round(((float) $priceClean) * 100);
                if ($priceKobo < 0) {
                    $priceKobo = 0;
                }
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
                    . ' `image_url` = :i, `active` = :a, `price_kobo` = :p, `price_unit` = :u WHERE `id` = :id'
                );
                $stmt->execute([
                    ':n'  => $name,
                    ':c'  => $capacity,
                    ':d'  => $descr,
                    ':i'  => $image,
                    ':a'  => $active,
                    ':p'  => $priceKobo, // fixed price stored in kobo
                    ':u'  => $priceUnit,
                    ':id' => $venueId,
                ]);
                drade_audit('space_update', 'venue', $venueId); // audit each space write
                $_SESSION['flash_success'] = 'Space saved.';
            }
        } elseif ($action === 'save_rules') {
            $minNotice = $postInt('booking_rules_min_notice_hours', 0, 8760);
            $maxAdv    = $postInt('booking_rules_max_advance_days', 1, 3650);
            $minHours  = $postInt('booking_rules_min_hours', 1, 720);
            $rulesText = $postString('booking_rules_text', 5000);

            if ($errors === []) {
                $saveSettings($pdo, [
                    'booking_rules_min_notice_hours' => (string) $minNotice,
                    'booking_rules_max_advance_days' => (string) $maxAdv,
                    'booking_rules_min_hours'        => (string) $minHours,
                    'booking_rules_text'             => $rulesText,
                ]);
                drade_audit('settings_save', 'settings', null, 'booking_rules_*'); // keys only, no values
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
                drade_audit('settings_save', 'settings', null, 'payments_*'); // keys only, secrets never logged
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
                drade_audit('settings_save', 'settings', null, 'notifications_*'); // keys only, no values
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
                drade_audit('rate_add', 'rate', (int) $pdo->lastInsertId(), $label); // audit new rate
                $_SESSION['flash_success'] = 'Rate added.';
            }
        } elseif ($action === 'delete_rate') {
            $rateId = $postInt('rate_id', 0);
            if ($rateId <= 0) {
                $errors[] = 'That rate no longer exists.';
            }
            if ($errors === []) {
                // Read the label before any change so the audit row can name it.
                $rateLabel = '';
                $probe = $pdo->prepare('SELECT `label` FROM `rates` WHERE `id` = :id LIMIT 1');
                $probe->execute([':id' => $rateId]);
                $rateRow = $probe->fetch();
                if (!is_array($rateRow)) {
                    $errors[] = 'That rate no longer exists.';
                } else {
                    $rateLabel = (string) ($rateRow['label'] ?? '');
                }

                // Never delete a rate a booking already references (FK RESTRICT
                // would fail anyway): deactivate it so history stays intact.
                if ($errors === []) {
                    $ref = $pdo->prepare('SELECT COUNT(*) FROM `bookings` WHERE `rate_id` = :id');
                    $ref->execute([':id' => $rateId]);
                    if ((int) $ref->fetchColumn() > 0) {
                        $pdo->prepare('UPDATE `rates` SET `active` = 0, `bookable` = 0 WHERE `id` = :id')
                            ->execute([':id' => $rateId]);
                        drade_audit('rate_deactivate', 'rate', $rateId, $rateLabel . ' (referenced by bookings)');
                        $_SESSION['flash_success'] = 'This rate is used by existing bookings, so it was deactivated (hidden from new bookings) instead of deleted.';
                        $redirectTab($tab);
                    }

                    $stmt = $pdo->prepare('DELETE FROM `rates` WHERE `id` = :id');
                    $stmt->execute([':id' => $rateId]);
                    if ($stmt->rowCount() === 0) {
                        $errors[] = 'That rate no longer exists.';
                    } else {
                        drade_audit('rate_delete', 'rate', $rateId, $rateLabel); // audit deleted rate
                        $_SESSION['flash_success'] = 'Rate deleted.';
                    }
                }
            }
        } elseif ($action === 'update_rate') {
            // Package-aware rate editor: label/price, plus package bookable /
            // duration / billing basis for rates that carry a package_key.
            $rateId = $postInt('rate_id', 0);
            $probe = $pdo->prepare(
                'SELECT `id`, `venue_id`, `label`, `package_key`, `duration_days`,'
                . ' `billing_basis`, `bookable` FROM `rates` WHERE `id` = :id LIMIT 1'
            );
            $probe->execute([':id' => $rateId]);
            $rateNow = $probe->fetch();
            if (!is_array($rateNow)) {
                $errors[] = 'That rate no longer exists.';
            }

            if ($errors === []) {
                $label     = $postString('label', 120);
                $priceRaw  = str_replace([',', ' '], '', $postString('price_ngn', 20));
                $priceKobo = (int) round(((float) $priceRaw) * 100);
                if ($label === '') {
                    $errors[] = 'A rate label is required.';
                }
                if ($priceRaw === '' || !is_numeric($priceRaw) || $priceKobo < 0) {
                    $errors[] = 'Enter the price as a number (e.g. 150000).';
                }

                $hasPackage = isset($rateNow['package_key']) && $rateNow['package_key'] !== null && (string) $rateNow['package_key'] !== '';
                $bookable   = null;
                $days       = null;
                $basis      = null;
                if ($hasPackage) {
                    $bookable = $postFlag('bookable');
                    $days     = $postInt('duration_days', 0, (int) DRADE_MAX_RANGE_DAYS);
                    $basisIn  = $postString('billing_basis', 12);
                    if (!in_array($basisIn, ['per_seat', 'flat'], true)) {
                        $basisIn = 'flat';
                    }
                    $basis = $basisIn;
                    if ($bookable === '1' && ($days < 1 || $priceKobo <= 0)) {
                        $errors[] = 'A bookable package needs a positive price and a duration of at least 1 day.';
                    }
                }

                if ($errors === []) {
                    if ($hasPackage) {
                        $stmt = $pdo->prepare(
                            'UPDATE `rates` SET `label` = :l, `price_kobo` = :p, `bookable` = :b,'
                            . ' `duration_days` = :d, `billing_basis` = :basis WHERE `id` = :id'
                        );
                        $stmt->execute([
                            ':l' => $label, ':p' => $priceKobo, ':b' => $bookable,
                            ':d' => $days, ':basis' => $basis, ':id' => $rateId,
                        ]);
                    } else {
                        $stmt = $pdo->prepare(
                            'UPDATE `rates` SET `label` = :l, `price_kobo` = :p WHERE `id` = :id'
                        );
                        $stmt->execute([':l' => $label, ':p' => $priceKobo, ':id' => $rateId]);
                    }
                    // Changing basis/duration never re-prices existing bookings:
                    // their snapshot columns are frozen at booking time.
                    drade_audit('rate_update', 'rate', $rateId, $label);
                    $_SESSION['flash_success'] = 'Rate updated. Existing bookings keep their recorded price.';
                }
            }
        } elseif ($action === 'toggle_rate') {
            // Quick activate/deactivate without deleting (safe for referenced rates).
            $rateId   = $postInt('rate_id', 0);
            $toActive = $postFlag('active');
            $label    = '';
            $probe = $pdo->prepare('SELECT `label` FROM `rates` WHERE `id` = :id LIMIT 1');
            $probe->execute([':id' => $rateId]);
            $row = $probe->fetch();
            if (!is_array($row)) {
                $errors[] = 'That rate no longer exists.';
            } else {
                $label = (string) ($row['label'] ?? '');
            }
            if ($errors === []) {
                $pdo->prepare('UPDATE `rates` SET `active` = :a WHERE `id` = :id')
                    ->execute([':a' => $toActive, ':id' => $rateId]);
                drade_audit('rate_toggle', 'rate', $rateId, $label . ' active=' . $toActive);
                $_SESSION['flash_success'] = $toActive === '1' ? 'Rate activated.' : 'Rate deactivated.';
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
                $newId = (int) $pdo->lastInsertId();
                drade_audit('staff_create', 'staff', $newId, 'role ' . $role . ' ' . $email); // audit new account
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
                            drade_audit('staff_deactivate', 'staff', $staffId); // audit deactivation
                            $_SESSION['flash_success'] = 'Account deactivated.';
                        }
                    } else {
                        drade_audit('staff_deactivate', 'staff', $staffId); // audit deactivation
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
                            drade_audit('staff_role_change', 'staff', $staffId, (string) $target['role'] . '->' . $newRole); // audit role change
                            $_SESSION['flash_success'] = 'Role updated.';
                        }
                    } else {
                        drade_audit('staff_role_change', 'staff', $staffId, (string) $target['role'] . '->' . $newRole); // audit role change
                        $_SESSION['flash_success'] = 'Role updated.';
                    }
                } else {
                    $stmt = $pdo->prepare('UPDATE `staff_users` SET `role` = :r WHERE `id` = :id');
                    $stmt->execute([':r' => $newRole, ':id' => $staffId]);
                    drade_audit('staff_role_change', 'staff', $staffId, (string) $target['role'] . '->' . $newRole); // audit role change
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
if (in_array($activeTab, ['rules'], true)) {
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
            'SELECT `id`, `key`, `name`, `capacity`, `description`, `image_url`, `active`,'
            . ' `price_kobo`, `price_unit`'
            . ' FROM `venues` ORDER BY `id` ASC'
        )->fetchAll() ?: [];
    }
    if ($activeTab === 'rates') {
        $rates = $pdo->query(
            'SELECT r.`id`, r.`venue_id`, r.`label`, r.`price_kobo`, r.`unit`, r.`active`,'
            . ' r.`package_key`, r.`duration_days`, r.`billing_basis`, r.`bookable`,'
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

/** Format a venue's fixed price for the spaces list (e.g. "₦150,000 / day"). */
$venuePriceLabel = static function (array $v): string {
    $kobo = (int) ($v['price_kobo'] ?? 0);
    if ($kobo <= 0) {
        return 'Not set';
    }
    $unit = (string) ($v['price_unit'] ?? 'day');
    $suffix = $unit === 'flat' ? ' flat' : ' / ' . ($unit === 'hour' ? 'hour' : 'day');

    return drade_money_display($kobo, 'NGN') . $suffix;
};

// Spaces editor is server-driven: ?edit=ID prefills (and opens) the dialog.
$editVenue    = null;
$editVenueId  = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
if ($activeTab === 'spaces' && $editVenueId > 0) {
    foreach ($venues as $v) {
        if ((int) $v['id'] === $editVenueId) {
            $editVenue = $v;
            break;
        }
    }
}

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
    // Payments + Notifications tabs removed from the UI; backends stay intact.
    $tabLabels = [
        'spaces' => 'Spaces',
        'rates'  => 'Rates',
        'staff'  => 'Staff Access',
    ];
  ?>
  <?php foreach ($tabLabels as $key => $label): ?>
    <a href="settings.php?tab=<?= drade_h($key) ?>"<?= $activeTab === $key ? ' class="active" aria-current="page"' : '' ?>><?= drade_h($label) ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($isAdmin): ?>
  <p class="settings-note">You can view and edit every section.</p>
<?php else: ?>
  <p class="settings-note">You have read-only access. Saving changes requires the admin role.</p>
<?php endif; ?>

<?php if ($activeTab === 'spaces'): ?>
  <div class="settings-panel">
    <section class="panel-card">
      <div class="panel-head">
        <h2 class="panel-card-title">Spaces</h2>
        <p class="help">Pick &ldquo;Edit&rdquo; on a space to update its details.</p>
      </div>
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
                  &middot; <?= drade_h($venuePriceLabel($v)) ?>
                </div>
              </div>
              <div class="space-item-side">
                <span class="badge<?= (int) $v['active'] === 1 ? ' badge-gold' : '' ?>"><?= (int) $v['active'] === 1 ? 'Active' : 'Hidden' ?></span>
                <!-- Deep link prefills the editor dialog; works without JS too -->
                <a class="btn btn-outline btn-sm" href="settings.php?tab=spaces&amp;edit=<?= (int) $v['id'] ?>">Edit</a>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>

    <!-- Editor dialog: opens prefilled via ?edit=ID (server-rendered open state) -->
    <div class="modal<?= $editVenue !== null ? ' is-open' : '' ?>" id="modal-edit-space">
      <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="modal-edit-space-title">
        <div class="modal-head">
          <h2 class="modal-title" id="modal-edit-space-title">Edit a space</h2>
          <button class="modal-close" type="button" data-modal-close aria-label="Close dialog"><?= drade_icon('x', 16) ?></button>
        </div>
        <?php if (!$isAdmin): ?>
          <p class="is-empty">Editing is admin-only.</p>
        <?php else: ?>
          <p class="modal-intro">Update the name, capacity and photo shown to customers. Changes apply to new booking requests.</p>
          <div class="modal-body">
            <form method="post" action="settings.php?tab=spaces" class="space-editor">
              <?= drade_csrf_field() ?>
              <input type="hidden" name="action" value="save_space">
              <input type="hidden" name="tab" value="spaces">
              <label>Space
                <select name="venue_id" required>
                  <?php foreach ($venues as $v): ?>
                    <option value="<?= (int) $v['id'] ?>"<?= $editVenue !== null && (int) $editVenue['id'] === (int) $v['id'] ? ' selected' : '' ?>><?= drade_h((string) $v['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label>Name
                <input type="text" name="name" maxlength="120" required value="<?= $editVenue !== null ? drade_h((string) $editVenue['name']) : '' ?>">
              </label>
              <label>Capacity (guests)
                <input type="number" name="capacity" min="0" step="1" inputmode="numeric" placeholder="Leave blank if unlimited" value="<?= $editVenue !== null && $editVenue['capacity'] !== null ? (int) $editVenue['capacity'] : '' ?>">
              </label>
              <?php
                // Price shown in naira; stored as kobo. 0 means "not set".
                $editPriceKobo = $editVenue !== null ? (int) ($editVenue['price_kobo'] ?? 0) : 0;
                $editPriceNgn  = $editPriceKobo > 0 ? number_format($editPriceKobo / 100, 2, '.', '') : '';
                $editPriceUnit = $editVenue !== null ? (string) ($editVenue['price_unit'] ?? 'day') : 'day';
                if (!in_array($editPriceUnit, ['day', 'flat'], true)) {
                    $editPriceUnit = 'day';
                }
              ?>
              <label>Price (NGN)
                <input type="text" name="price_ngn" inputmode="decimal" placeholder="e.g. 150000 (blank = not set)" value="<?= drade_h($editPriceNgn) ?>">
              </label>
              <p class="help">Workspace charges this per guest; other spaces charge it per booking day.</p>
              <label>Price unit
                <select name="price_unit">
                  <option value="day"<?= $editPriceUnit === 'day' ? ' selected' : '' ?>>Per day</option>
                  <option value="flat"<?= $editPriceUnit === 'flat' ? ' selected' : '' ?>>Flat</option>
                </select>
              </label>
              <label>Description
                <textarea name="description" rows="4" maxlength="5000"><?= $editVenue !== null ? drade_h((string) ($editVenue['description'] ?? '')) : '' ?></textarea>
              </label>
              <label>Image URL
                <input type="text" name="image_url" maxlength="255" placeholder="/assets/images/... or https://..." value="<?= $editVenue !== null ? drade_h((string) ($editVenue['image_url'] ?? '')) : '' ?>">
              </label>
              <label class="checkbox-row">
                <input type="checkbox" name="active" value="1"<?= ($editVenue === null || (int) $editVenue['active'] === 1) ? ' checked' : '' ?>>
                <span>Active (visible to customers)</span>
              </label>
              <div class="modal-actions">
                <button class="btn" type="submit">Save space</button>
              </div>
            </form>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

<?php elseif ($activeTab === 'rates'): ?>
  <div class="settings-panel">
    <section class="panel-card">
      <div class="panel-head">
        <h2 class="panel-card-title">Current rates</h2>
        <?php if ($isAdmin): ?>
          <!-- Add-rate form now lives in a modal; button opens it (works with or without JS) -->
          <button class="btn btn-sm" type="button" data-modal-open="#modal-add-rate">Add rate</button>
        <?php endif; ?>
      </div>
      <?php if ($rates === []): ?>
        <div class="empty"><i aria-hidden="true">&#9633;</i><strong>No rates yet</strong><span>Use &ldquo;Add rate&rdquo; to create the first one.</span></div>
      <?php else: ?>
        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr><th>Venue</th><th>Label</th><th>Price</th><th>Unit</th><th>Package</th><th>Status</th><th></th></tr>
            </thead>
            <tbody>
              <?php foreach ($rates as $r): ?>
                <?php
                  $rHasPkg  = isset($r['package_key']) && $r['package_key'] !== null && (string) $r['package_key'] !== '';
                  $rDays    = isset($r['duration_days']) && $r['duration_days'] !== null ? (int) $r['duration_days'] : null;
                  $rBasis   = isset($r['billing_basis']) && $r['billing_basis'] !== null ? (string) $r['billing_basis'] : '';
                  $rBook    = isset($r['bookable']) ? (int) $r['bookable'] : 0;
                  $rPriceNgn = number_format(((int) $r['price_kobo']) / 100, 2, '.', '');
                ?>
                <tr>
                  <td><?= drade_h((string) $r['venue_name']) ?></td>
                  <td><?= drade_h((string) $r['label']) ?></td>
                  <td class="cell-amount"><?= drade_h(drade_money_display((int) $r['price_kobo'], 'NGN')) ?></td>
                  <td><?= drade_h(ucfirst((string) $r['unit'])) ?></td>
                  <td>
                    <?php if ($rHasPkg): ?>
                      <span class="badge badge-gold"><?= drade_h((string) $r['package_key']) ?></span><br>
                      <span class="is-empty"><?= $rDays !== null ? (int) $rDays . ' days' : 'no duration' ?><?= $rBasis !== '' ? ' · ' . drade_h($rBasis === 'per_seat' ? 'per seat' : 'flat') : '' ?><?= $rBook === 1 ? ' · bookable' : ' · not bookable' ?></span>
                    <?php else: ?>
                      <span class="is-empty">&mdash;</span>
                    <?php endif; ?>
                  </td>
                  <td><span class="badge<?= (int) $r['active'] === 1 ? ' badge-gold' : '' ?>"><?= (int) $r['active'] === 1 ? 'Active' : 'Off' ?></span></td>
                  <td>
                    <?php if ($isAdmin): ?>
                      <details class="rate-edit">
                        <summary class="btn btn-outline btn-sm">Edit</summary>
                        <form method="post" action="settings.php?tab=rates" class="record-simple-form rate-edit-form">
                          <?= drade_csrf_field() ?>
                          <input type="hidden" name="action" value="update_rate">
                          <input type="hidden" name="tab" value="rates">
                          <input type="hidden" name="rate_id" value="<?= (int) $r['id'] ?>">
                          <label>Label
                            <input type="text" name="label" maxlength="120" required value="<?= drade_h((string) $r['label']) ?>">
                          </label>
                          <label>Price (NGN)
                            <input type="text" name="price_ngn" inputmode="decimal" required value="<?= drade_h($rPriceNgn) ?>">
                          </label>
                          <?php if ($rHasPkg): ?>
                            <label>Duration (days)
                              <input type="number" name="duration_days" min="1" max="<?= (int) DRADE_MAX_RANGE_DAYS ?>" step="1" value="<?= $rDays !== null ? (int) $rDays : 1 ?>">
                            </label>
                            <label>Billing basis
                              <select name="billing_basis">
                                <option value="per_seat"<?= $rBasis === 'per_seat' ? ' selected' : '' ?>>Per seat</option>
                                <option value="flat"<?= $rBasis === 'flat' ? ' selected' : '' ?>>Flat (whole venue)</option>
                              </select>
                            </label>
                            <label class="checkbox-row">
                              <input type="checkbox" name="bookable" value="1"<?= $rBook === 1 ? ' checked' : '' ?>>
                              <span>Bookable (selectable as a package)</span>
                            </label>
                          <?php endif; ?>
                          <button class="btn btn-sm" type="submit">Save rate</button>
                        </form>
                      </details>
                      <div class="cell-actions">
                        <form method="post" action="settings.php?tab=rates" class="record-simple-form">
                          <?= drade_csrf_field() ?>
                          <input type="hidden" name="action" value="toggle_rate">
                          <input type="hidden" name="tab" value="rates">
                          <input type="hidden" name="rate_id" value="<?= (int) $r['id'] ?>">
                          <input type="hidden" name="active" value="<?= (int) $r['active'] === 1 ? '0' : '1' ?>">
                          <button class="btn btn-outline btn-sm" type="submit"><?= (int) $r['active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
                        </form>
                        <form method="post" action="settings.php?tab=rates" class="record-simple-form">
                          <?= drade_csrf_field() ?>
                          <input type="hidden" name="action" value="delete_rate">
                          <input type="hidden" name="tab" value="rates">
                          <input type="hidden" name="rate_id" value="<?= (int) $r['id'] ?>">
                          <button class="btn btn-outline btn-sm" type="submit" title="Rates used by bookings are deactivated instead of deleted">Delete</button>
                        </form>
                      </div>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <p class="help">Packages carry a fixed duration and billing basis. Changing a rate never re-prices existing bookings: each booking keeps its recorded package snapshot. Rates referenced by a booking are deactivated rather than deleted.</p>
    </section>

    <!-- Add-rate dialog: same form fields/action/CSRF, now opened from the panel head -->
    <div class="modal" id="modal-add-rate">
      <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="modal-add-rate-title">
        <div class="modal-head">
          <h2 class="modal-title" id="modal-add-rate-title">Add a rate</h2>
          <button class="modal-close" type="button" data-modal-close aria-label="Close dialog"><?= drade_icon('x', 16) ?></button>
        </div>
        <?php if (!$isAdmin): ?>
          <p class="is-empty">Editing rates is admin-only.</p>
        <?php else: ?>
          <p class="modal-intro">Set the price for a space. The unit controls how the price is applied to a booking. Workspace package rows are per-seat totals (for example &ldquo;Workstation 1-week package (per seat)&rdquo;); online booking still charges the published daily rate unless a package booking flow is added.</p>
          <div class="modal-body">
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
              <div class="modal-actions">
                <button class="btn" type="submit">Add rate</button>
              </div>
            </form>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
<?php endif; ?>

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
          <label>Customer-facing rules text
            <textarea name="booking_rules_text" rows="5" maxlength="5000"><?= drade_h($setting($current, 'booking_rules_text', '')) ?></textarea>
          </label>
          <button class="btn" type="submit">Save booking rules</button>
        </form>
      <?php endif; ?>
    </section>
  </div>

<?php elseif ($activeTab === 'payments'): ?>
  <!-- Legacy ?tab=payments links land here: quiet notice, server-side config only -->
  <div class="settings-panel">
    <section class="panel-card">
      <h2 class="panel-card-title">Payments</h2>
      <p class="settings-note">Payments are configured on the server.</p>
    </section>
  </div>

<?php elseif ($activeTab === 'notifications'): ?>
  <!-- Legacy ?tab=notifications links land here: quiet notice, server-side config only -->
  <div class="settings-panel">
    <section class="panel-card">
      <h2 class="panel-card-title">Notifications</h2>
      <p class="settings-note">Notifications are configured on the server.</p>
    </section>
  </div>

<?php elseif ($activeTab === 'staff'): ?>
  <div class="settings-panel">
    <section class="panel-card">
      <div class="panel-head">
        <h2 class="panel-card-title">Staff accounts</h2>
        <?php if ($isAdmin): ?>
          <!-- Create-staff form now lives in a modal; button opens it (works with or without JS) -->
          <button class="btn btn-sm" type="button" data-modal-open="#modal-add-staff">Add staff</button>
        <?php endif; ?>
      </div>
      <!-- Plain-language role explainer so the role buttons make sense at a glance -->
      <p class="settings-note">
        <strong>Staff</strong> can view bookings, confirm them, generate payment links and manage availability.
        <strong>Admin</strong> can also refund, edit settings and manage staff. &ldquo;Make staff&rdquo; / &ldquo;Make admin&rdquo;
        changes a user&rsquo;s role. The last active admin can&rsquo;t be demoted or deactivated.
      </p>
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
                          <?php $roleTip = ($sRole === 'admin' && $isLastActiveAdmin)
                              ? 'Cannot demote the last active admin'
                              : "Change this user\u{2019}s role between Staff and Admin"; ?>
                          <button class="btn btn-outline" type="submit" title="<?= drade_h($roleTip) ?>"<?= ($sRole === 'admin' && $isLastActiveAdmin) ? ' disabled' : '' ?>>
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

    <!-- Create-staff dialog: same form fields/action/CSRF, now opened from the panel head -->
    <div class="modal" id="modal-add-staff">
      <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="modal-add-staff-title">
        <div class="modal-head">
          <h2 class="modal-title" id="modal-add-staff-title">Create a staff account</h2>
          <button class="modal-close" type="button" data-modal-close aria-label="Close dialog"><?= drade_icon('x', 16) ?></button>
        </div>
        <?php if (!$isAdmin): ?>
          <p class="is-empty">Creating staff accounts is admin-only.</p>
        <?php else: ?>
          <p class="modal-intro">The new user signs in with this email and temporary password, and should change the password after first login.</p>
          <div class="modal-body">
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
              <p class="help">Choose Admin to give full access (settings, refunds, staff).</p>
              <label>Temporary password
                <input type="password" name="password" minlength="8" autocomplete="new-password" required placeholder="At least 8 characters">
              </label>
              <p class="help">Share this temporary password securely; the user should change it after first login.</p>
              <div class="modal-actions">
                <button class="btn" type="submit">Create account</button>
              </div>
            </form>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
<?php endif; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
