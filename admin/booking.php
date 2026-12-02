<?php
/**
 * Drade Consulting - admin single booking record.
 *
 * Shows full booking details and exposes the state-changing staff actions
 * (confirm/decline/cancel/refund, set price, staff note, generate payment link,
 * WhatsApp message). All actions POST with CSRF then redirect back (PRG) with a
 * flash notice. Payment links are created through the frozen Paystack adapter.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/paystack.php';
require_once __DIR__ . '/../inc/db.php';

drade_require_admin();

$pdo = drade_db();

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

/** Load a booking row (with venue name) by id, or null. */
$loadBooking = static function (PDO $pdo, int $id): ?array {
    $stmt = $pdo->prepare(
        'SELECT b.*, v.`name` AS venue_name, v.`key` AS venue_key'
        . ' FROM `bookings` b INNER JOIN `venues` v ON v.`id` = b.`venue_id`'
        . ' WHERE b.`id` = :id LIMIT 1'
    );
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!drade_csrf_check()) {
        $_SESSION['flash_error'] = 'Your session expired. Please try again.';
        header('Location: booking.php?id=' . $id);
        exit;
    }

    $action   = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
    $redirect = 'booking.php?id=' . $id;

    // Re-load for validation within the same request.
    $current = $loadBooking($pdo, $id);
    if ($current === null) {
        http_response_code(404);
        $adminTitle  = 'Booking not found';
        $adminActive = 'dashboard';
        require __DIR__ . '/partials/header.php';
        echo '<div class="empty">That booking no longer exists.</div>';
        require __DIR__ . '/partials/footer.php';
        exit;
    }

    try {
        switch ($action) {
            case 'confirm':
                $stmt = $pdo->prepare('UPDATE `bookings` SET `status` = :s WHERE `id` = :id');
                $stmt->execute([':s' => 'confirmed', ':id' => $id]);
                $_SESSION['flash_success'] = 'Booking marked as confirmed.';
                break;

            case 'decline':
                $stmt = $pdo->prepare('UPDATE `bookings` SET `status` = :s WHERE `id` = :id');
                $stmt->execute([':s' => 'declined', ':id' => $id]);
                $_SESSION['flash_success'] = 'Booking marked as declined.';
                break;

            case 'cancel':
                $stmt = $pdo->prepare('UPDATE `bookings` SET `status` = :s WHERE `id` = :id');
                $stmt->execute([':s' => 'cancelled', ':id' => $id]);
                $_SESSION['flash_success'] = 'Booking marked as cancelled.';
                break;

            case 'refund':
                $stmt = $pdo->prepare('UPDATE `bookings` SET `status` = :s WHERE `id` = :id');
                $stmt->execute([':s' => 'refunded', ':id' => $id]);
                $_SESSION['flash_success'] = 'Booking marked as refunded.';
                break;

            case 'set_price':
                $rawPrice = isset($_POST['amount']) && is_string($_POST['amount']) ? trim($_POST['amount']) : '';
                // Accept major units (NGN); strip common formatting characters.
                $rawPrice = str_replace([',', ' '], '', $rawPrice);
                $amountMajor = is_numeric($rawPrice) ? (float) $rawPrice : 0.0;
                $amountKobo  = (int) round($amountMajor * 100);

                if ($amountKobo <= 0) {
                    $_SESSION['flash_error'] = 'Enter a price greater than zero.';
                    break;
                }

                $newStatus = (string) ($current['status'] ?? '');
                $setConfirmed = in_array($newStatus, ['new', 'reviewing'], true);

                $sql = 'UPDATE `bookings` SET `amount_kobo` = :amount, `price_set_at` = NOW()';
                $params = [':amount' => $amountKobo, ':id' => $id];
                if ($setConfirmed) {
                    $sql .= ', `status` = :status';
                    $params[':status'] = 'confirmed';
                }
                $sql .= ' WHERE `id` = :id';
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);

                $conflict = drade_overlapping_booking(
                    (int) $current['venue_id'],
                    (string) $current['booking_date'],
                    substr((string) $current['start_time'], 0, 5),
                    substr((string) $current['end_time'], 0, 5),
                    (string) $current['reference']
                );

                if ($conflict !== null) {
                    $otherRef = (string) ($conflict['reference'] ?? '');
                    $_SESSION['flash_error'] = 'Price saved, but another confirmed booking '
                        . $otherRef . ' overlaps this slot. Please review before collecting payment.';
                } else {
                    $_SESSION['flash_success'] = 'Price set to ' . drade_money($amountKobo, (string) ($current['currency'] ?? 'NGN')) . '.';
                    if ($setConfirmed) {
                        $_SESSION['flash_success'] = 'Price set and booking confirmed.';
                    }
                }
                break;

            case 'staff_note':
                $note = isset($_POST['staff_note']) && is_string($_POST['staff_note'])
                    ? drade_sanitize_text($_POST['staff_note'], 2000)
                    : '';
                $stmt = $pdo->prepare('UPDATE `bookings` SET `staff_note` = :note WHERE `id` = :id');
                $stmt->execute([':note' => $note !== '' ? $note : null, ':id' => $id]);
                $_SESSION['flash_success'] = 'Staff note saved.';
                break;

            case 'generate_link':
                if ((string) $current['status'] !== 'confirmed') {
                    $_SESSION['flash_error'] = 'Confirm the booking before generating a payment link.';
                    break;
                }
                if ((int) $current['amount_kobo'] <= 0) {
                    $_SESSION['flash_error'] = 'Set a price first.';
                    break;
                }

                $result = drade_paystack_init($current);
                if (empty($result['ok']) || empty($result['data']['authorization_url'])) {
                    // Log the raw Paystack error; flash a generic message only.
                    drade_log_error('payment link failed: ' . (string) ($result['error'] ?? 'unknown'));
                    $_SESSION['flash_error'] = 'Could not start payment. Please try again.';
                    break;
                }

                $authUrl    = (string) $result['data']['authorization_url'];
                $reference  = (string) $current['reference'];
                $upd = $pdo->prepare(
                    'UPDATE `bookings` SET `gateway` = :gateway, `gateway_ref` = :ref WHERE `id` = :id'
                );
                $upd->execute([':gateway' => 'paystack', ':ref' => $reference, ':id' => $id]);

                $_SESSION['flash_link']    = $authUrl;
                $_SESSION['flash_success'] = 'Payment link generated.';
                break;

            default:
                $_SESSION['flash_error'] = 'Unknown action.';
                break;
        }
    } catch (Throwable $e) {
        drade_log_error('booking action failed: ' . $e->getMessage());
        $_SESSION['flash_error'] = 'That action could not be completed. Please try again.';
    }

    header('Location: ' . $redirect);
    exit;
}

// ---- GET: load + render -----------------------------------------------------
$booking = $loadBooking($pdo, $id);

if ($booking === null) {
    http_response_code(404);
    $adminTitle  = 'Booking not found';
    $adminActive = 'dashboard';
    require __DIR__ . '/partials/header.php';
    echo '<div class="empty">That booking does not exist. <a href="dashboard.php">Back to bookings</a>.</div>';
    require __DIR__ . '/partials/footer.php';
    exit;
}

$flashSuccess = isset($_SESSION['flash_success']) && is_string($_SESSION['flash_success']) ? $_SESSION['flash_success'] : '';
$flashError   = isset($_SESSION['flash_error']) && is_string($_SESSION['flash_error']) ? $_SESSION['flash_error'] : '';
$flashLink    = isset($_SESSION['flash_link']) && is_string($_SESSION['flash_link']) ? $_SESSION['flash_link'] : '';
unset($_SESSION['flash_success'], $_SESSION['flash_error'], $_SESSION['flash_link']);

$status   = (string) ($booking['status'] ?? 'new');
$currency = (string) ($booking['currency'] ?? 'NGN');

// Advisory conflict check for display (does not block).
$conflict = drade_overlapping_booking(
    (int) $booking['venue_id'],
    (string) $booking['booking_date'],
    substr((string) $booking['start_time'], 0, 5),
    substr((string) $booking['end_time'], 0, 5),
    (string) $booking['reference']
);

// WhatsApp click-to-chat (only when enabled and a number is configured).
$whatsappEnabled = (string) drade_setting('whatsapp_enabled', '0') === '1';
$whatsappNumber  = (string) drade_setting('whatsapp_number', '');
$whatsappLink    = '';
if ($whatsappEnabled && $whatsappNumber !== '') {
    $waText = 'Hello ' . (string) $booking['customer_name'] . ', this is Drade Consulting '
        . 'about your booking request ' . (string) $booking['reference'] . '.';
    $whatsappLink = 'https://wa.me/' . rawurlencode($whatsappNumber) . '?text=' . rawurlencode($waText);
}

$pillClass = 'status-' . $status;
if ($status === 'paid') {
    $pillClass = 'status-confirmed';
} elseif ($status === 'cancelled' || $status === 'refunded') {
    $pillClass = 'status-declined';
}

$adminTitle  = 'Booking ' . (string) ($booking['reference'] ?? '');
$adminActive = 'dashboard';
require __DIR__ . '/partials/header.php';
?>

<?php if ($flashSuccess !== ''): ?>
  <div class="notice success" role="status"><?= drade_h($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="notice error" role="alert"><?= drade_h($flashError) ?></div>
<?php endif; ?>

<?php if ($flashLink !== ''): ?>
  <div class="record-detail">
    <label for="paymentLink">Paystack payment link
      <input id="paymentLink" type="text" readonly value="<?= drade_h($flashLink) ?>">
    </label>
    <div style="display:flex;gap:10px;margin-top:12px">
      <button class="btn" type="button" data-copy="#paymentLink">Copy link</button>
      <a class="btn btn-outline" href="<?= drade_h($flashLink) ?>" target="_blank" rel="noopener">Open payment page</a>
    </div>
  </div>
<?php endif; ?>

<div class="record">
  <div class="record-heading">
    <div>
      <div class="reference"><?= drade_h((string) ($booking['reference'] ?? '')) ?></div>
      <h2><?= drade_h((string) ($booking['customer_name'] ?? '')) ?></h2>
    </div>
    <span class="status-pill <?= drade_h($pillClass) ?>"><?= drade_h($status) ?></span>
  </div>

  <div class="record-info">
    <div><b>Email</b><?= drade_h((string) ($booking['customer_email'] ?? '')) ?></div>
    <div><b>Phone</b><?= drade_h((string) ($booking['customer_phone'] ?? '—')) ?></div>
    <div><b>Space</b><?= drade_h((string) ($booking['venue_name'] ?? '')) ?></div>
    <div><b>Date</b><?= drade_h((string) ($booking['booking_date'] ?? '')) ?></div>
    <div><b>Start</b><?= drade_h(substr((string) ($booking['start_time'] ?? ''), 0, 5)) ?></div>
    <div><b>End</b><?= drade_h(substr((string) ($booking['end_time'] ?? ''), 0, 5)) ?></div>
    <div><b>Guests</b><?= drade_h((string) (int) ($booking['guests'] ?? 0)) ?></div>
    <div><b>Purpose</b><?= drade_h((string) ($booking['purpose'] ?? '—')) ?></div>
    <div><b>Amount</b><?= drade_h(drade_money((int) ($booking['amount_kobo'] ?? 0), $currency)) ?></div>
    <div><b>Gateway</b><?= drade_h((string) ($booking['gateway'] ?? '—')) ?></div>
    <div><b>Gateway ref</b><?= drade_h((string) ($booking['gateway_ref'] ?? '—')) ?></div>
    <div><b>Payment verified</b><?= drade_h((string) ($booking['payment_verified_at'] ?? '—')) ?></div>
    <div><b>Price set</b><?= drade_h((string) ($booking['price_set_at'] ?? '—')) ?></div>
    <div><b>Created</b><?= drade_h((string) ($booking['created_at'] ?? '')) ?></div>
    <div><b>Updated</b><?= drade_h((string) ($booking['updated_at'] ?? '')) ?></div>
  </div>

  <?php if (!empty($booking['notes'])): ?>
    <div class="visitor-message"><b>Customer notes:</b> <?= drade_h((string) $booking['notes']) ?></div>
  <?php endif; ?>

  <?php if (!empty($booking['staff_note'])): ?>
    <div class="visitor-message"><b>Staff note:</b> <?= drade_h((string) $booking['staff_note']) ?></div>
  <?php endif; ?>
</div>

<?php if ($conflict !== null): ?>
  <div class="conflict">
    Heads up: booking <?= drade_h((string) ($conflict['reference'] ?? '')) ?> already holds an
    overlapping confirmed/paid slot for this space and date.
  </div>
<?php endif; ?>

<div class="record-detail">
  <details open>
  <summary style="cursor:default">Status and actions</summary>
  <div style="display:flex;flex-wrap:wrap;gap:10px;margin-top:16px">
    <form method="post" action="booking.php?id=<?= drade_h((string) $id) ?>" style="display:inline-flex">
      <?= drade_csrf_field() ?>
      <input type="hidden" name="action" value="confirm">
      <button class="btn" type="submit">Confirm</button>
    </form>
    <form method="post" action="booking.php?id=<?= drade_h((string) $id) ?>" data-confirm="Decline this booking request?" style="display:inline-flex">
      <?= drade_csrf_field() ?>
      <input type="hidden" name="action" value="decline">
      <button class="btn btn-outline" type="submit">Decline</button>
    </form>
    <form method="post" action="booking.php?id=<?= drade_h((string) $id) ?>" data-confirm="Mark this booking as cancelled?" style="display:inline-flex">
      <?= drade_csrf_field() ?>
      <input type="hidden" name="action" value="cancel">
      <button class="btn btn-outline" type="submit">Mark cancelled</button>
    </form>
    <form method="post" action="booking.php?id=<?= drade_h((string) $id) ?>" data-confirm="Mark this booking as refunded?" style="display:inline-flex">
      <?= drade_csrf_field() ?>
      <input type="hidden" name="action" value="refund">
      <button class="btn btn-outline" type="submit">Mark refunded</button>
    </form>
    <?php if ($whatsappLink !== ''): ?>
      <a class="btn btn-outline" href="<?= drade_h($whatsappLink) ?>" target="_blank" rel="noopener">Message customer (WhatsApp)</a>
    <?php endif; ?>
  </div>
  </details>
</div>

<div class="record-detail">
  <details open>
  <summary style="cursor:default">Set price</summary>
  <form method="post" action="booking.php?id=<?= drade_h((string) $id) ?>">
    <?= drade_csrf_field() ?>
    <input type="hidden" name="action" value="set_price">
    <label>Amount (NGN)
      <input type="number" name="amount" min="0" step="0.01" inputmode="decimal"
             value="<?= (int) ($booking['amount_kobo'] ?? 0) > 0 ? drade_h(number_format(((int) $booking['amount_kobo']) / 100, 2, '.', '')) : '' ?>"
             placeholder="e.g. 150000">
    </label>
    <button class="btn" type="submit">Save price</button>
  </form>
  <p class="smallprint">Setting a price on a new/reviewing request also confirms it.</p>
  </details>
</div>

<div class="record-detail">
  <details open>
  <summary style="cursor:default">Generate payment link</summary>
  <form method="post" action="booking.php?id=<?= drade_h((string) $id) ?>">
    <?= drade_csrf_field() ?>
    <input type="hidden" name="action" value="generate_link">
    <div class="smallprint">
      Creates a Paystack checkout for the customer. Requires status confirmed and a price above zero.
    </div>
    <button class="btn" type="submit">Generate payment link</button>
  </form>
  </details>
</div>

<div class="record-detail">
  <details open>
  <summary style="cursor:default">Staff note</summary>
  <form method="post" action="booking.php?id=<?= drade_h((string) $id) ?>">
    <?= drade_csrf_field() ?>
    <input type="hidden" name="action" value="staff_note">
    <label>Internal note
      <textarea name="staff_note" rows="3" maxlength="2000"><?= drade_h((string) ($booking['staff_note'] ?? '')) ?></textarea>
    </label>
    <button class="btn" type="submit">Save note</button>
  </form>
  </details>
</div>

<p class="dashboard-footnote">
  <a href="dashboard.php">Back to all bookings</a>
</p>

<?php require __DIR__ . '/partials/footer.php'; ?>
