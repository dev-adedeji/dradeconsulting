<?php
/**
 * Drade Consulting - admin operational settings.
 *
 * Edits the five operational settings stored in the `settings` table
 * (setting_key / setting_value). Secrets (gateway keys, SMTP credentials) are
 * deliberately NOT editable here; they live in the server-only config file.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';

drade_require_admin();
$pdo = drade_db();

// key => [label, input type, help text]
$settingFields = [
    'cancellation_policy' => ['Cancellation &amp; refund policy', 'textarea', 'Shown to customers and used in confirmation emails.'],
    'whatsapp_enabled'    => ['WhatsApp click-to-chat enabled', 'select', 'Allow staff to open a prefilled WhatsApp message.'],
    'whatsapp_number'     => ['WhatsApp number', 'text', 'Digits only, with country code (e.g. 2347055555987).'],
    'booking_email'       => ['Booking sender email', 'email', 'From address for outgoing booking emails.'],
    'notify_email'        => ['Staff notification email', 'email', 'Where new booking requests are sent.'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!drade_csrf_check()) {
        $_SESSION['flash_error'] = 'Your session expired. Please try again.';
        header('Location: settings.php');
        exit;
    }

    $errors = [];

    // Normalise + validate each submitted value.
    $values = [];

    $policy = isset($_POST['cancellation_policy']) && is_string($_POST['cancellation_policy'])
        ? drade_sanitize_text($_POST['cancellation_policy'], 5000) : '';
    $values['cancellation_policy'] = $policy;

    $waEnabled = isset($_POST['whatsapp_enabled']) && (string) $_POST['whatsapp_enabled'] === '1' ? '1' : '0';
    $values['whatsapp_enabled'] = $waEnabled;

    $waNumber = isset($_POST['whatsapp_number']) && is_string($_POST['whatsapp_number'])
        ? preg_replace('/[^0-9]/', '', $_POST['whatsapp_number']) : '';
    $waNumber = is_string($waNumber) ? $waNumber : '';
    if ($waEnabled === '1' && $waNumber === '') {
        $errors[] = 'A WhatsApp number is required when click-to-chat is enabled.';
    }
    $values['whatsapp_number'] = $waNumber;

    $bookingEmail = isset($_POST['booking_email']) && is_string($_POST['booking_email']) ? trim($_POST['booking_email']) : '';
    if ($bookingEmail !== '' && !filter_var($bookingEmail, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid booking sender email.';
    }
    $values['booking_email'] = $bookingEmail;

    $notifyEmail = isset($_POST['notify_email']) && is_string($_POST['notify_email']) ? trim($_POST['notify_email']) : '';
    if ($notifyEmail !== '' && !filter_var($notifyEmail, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid staff notification email.';
    }
    $values['notify_email'] = $notifyEmail;

    if ($errors !== []) {
        $_SESSION['flash_error'] = implode(' ', $errors);
    } else {
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES (:k, :v)'
                . ' ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)'
            );
            foreach ($values as $key => $value) {
                $stmt->execute([':k' => $key, ':v' => $value]);
            }
            $_SESSION['flash_success'] = 'Settings saved.';
        } catch (Throwable $e) {
            drade_log_error('settings save failed: ' . $e->getMessage());
            $_SESSION['flash_error'] = 'Settings could not be saved. Please try again.';
        }
    }

    header('Location: settings.php');
    exit;
}

// ---- GET: load current values ----------------------------------------------
$flashSuccess = isset($_SESSION['flash_success']) && is_string($_SESSION['flash_success']) ? $_SESSION['flash_success'] : '';
$flashError   = isset($_SESSION['flash_error']) && is_string($_SESSION['flash_error']) ? $_SESSION['flash_error'] : '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$current = [];
try {
    $stmt = $pdo->query('SELECT `setting_key`, `setting_value` FROM `settings`');
    foreach ($stmt->fetchAll() as $row) {
        $current[(string) $row['setting_key']] = (string) ($row['setting_value'] ?? '');
    }
} catch (Throwable $e) {
    drade_log_error('settings load failed: ' . $e->getMessage());
}

$adminTitle  = 'Settings';
$adminActive = 'settings';
require __DIR__ . '/partials/header.php';
?>

<?php if ($flashSuccess !== ''): ?>
  <div class="notice success" role="status"><?= drade_h($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="notice error" role="alert"><?= drade_h($flashError) ?></div>
<?php endif; ?>

<div class="record-detail">
  <form method="post" action="settings.php" style="grid-template-columns:1fr;max-width:640px">
    <?= drade_csrf_field() ?>

    <label><?= $settingFields['cancellation_policy'][0] ?>
      <textarea name="cancellation_policy" rows="5" maxlength="5000"><?= drade_h($current['cancellation_policy'] ?? '') ?></textarea>
    </label>
    <p class="smallprint"><?= drade_h($settingFields['cancellation_policy'][2]) ?></p>

    <label><?= $settingFields['whatsapp_enabled'][0] ?>
      <select name="whatsapp_enabled">
        <option value="1"<?= ($current['whatsapp_enabled'] ?? '0') === '1' ? ' selected' : '' ?>>Enabled</option>
        <option value="0"<?= ($current['whatsapp_enabled'] ?? '0') !== '1' ? ' selected' : '' ?>>Disabled</option>
      </select>
    </label>
    <p class="smallprint"><?= drade_h($settingFields['whatsapp_enabled'][2]) ?></p>

    <label><?= $settingFields['whatsapp_number'][0] ?>
      <input type="text" name="whatsapp_number" inputmode="numeric" value="<?= drade_h($current['whatsapp_number'] ?? '') ?>">
    </label>
    <p class="smallprint"><?= drade_h($settingFields['whatsapp_number'][2]) ?></p>

    <label><?= $settingFields['booking_email'][0] ?>
      <input type="email" name="booking_email" value="<?= drade_h($current['booking_email'] ?? '') ?>">
    </label>
    <p class="smallprint"><?= drade_h($settingFields['booking_email'][2]) ?></p>

    <label><?= $settingFields['notify_email'][0] ?>
      <input type="email" name="notify_email" value="<?= drade_h($current['notify_email'] ?? '') ?>">
    </label>
    <p class="smallprint"><?= drade_h($settingFields['notify_email'][2]) ?></p>

    <button class="btn" type="submit">Save settings</button>
  </form>
</div>

<p class="dashboard-footnote">
  Gateway keys and SMTP credentials are stored on the server only and are never
  editable from this screen.
</p>

<?php require __DIR__ . '/partials/footer.php'; ?>
