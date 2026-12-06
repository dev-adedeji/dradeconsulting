<?php
/**
 * Drade Consulting - admin single booking record.
 *
 * Shows full booking details and exposes the state-changing staff actions
 * (confirm/decline/cancel/refund, staff note, generate payment link,
 * WhatsApp message). All actions POST with CSRF then redirect back (PRG) with a
 * flash notice. Pricing is fixed per venue; confirm stamps the amount. Payment
 * links are created through the frozen Paystack adapter.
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
        'SELECT b.*, v.`name` AS venue_name, v.`key` AS venue_key, v.`price_kobo`, v.`capacity`'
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

    // Current staff id for activity logging; null when the session lacks it.
    $staffId = null;
    $adminUser = drade_admin_user();
    if (is_array($adminUser) && isset($adminUser['id'])) {
        $staffId = (int) $adminUser['id'];
    }

    // Re-load for validation within the same request.
    $current = $loadBooking($pdo, $id);
    if ($current === null) {
        http_response_code(404);
        $adminTitle  = 'Booking not found';
        $adminActive = 'bookings';
        require __DIR__ . '/partials/header.php';
        echo '<div class="empty">That booking no longer exists.</div>';
        require __DIR__ . '/partials/footer.php';
        exit;
    }

    try {
        switch ($action) {
            case 'confirm':
                // Status guard: paid/declined/cancelled/refunded cannot be confirmed.
                if (in_array((string) ($current['status'] ?? ''), ['paid', 'declined', 'cancelled', 'refunded'], true)) {
                    $_SESSION['flash_error'] = 'This booking can no longer be confirmed.';
                    break;
                }
                // Fixed pricing: stamp the venue price at confirm time (§4.3).
                $venueRow = ['key' => (string) ($current['venue_key'] ?? ''), 'id' => (int) $current['venue_id'], 'price_kobo' => (int) ($current['price_kobo'] ?? 0), 'capacity' => $current['capacity']];
                $confirmAmount = 0;
                try {
                    if (function_exists('drade_venue_amount_kobo')) {
                        $confirmAmount = (int) drade_venue_amount_kobo($venueRow, (int) ($current['guests'] ?? 0));
                    }
                } catch (Throwable $e) {
                    drade_log_error('confirm amount failed: ' . $e->getMessage());
                    $confirmAmount = 0;
                }
                if ($confirmAmount <= 0) {
                    // Never confirm at zero: the space needs a fixed price first.
                    $_SESSION['flash_error'] = 'Set a price for this space first';
                    break;
                }
                // Hold window in hours from setting; clamped to at least one hour.
                $holdHours = max(1, (int) drade_setting('payments_hold_expiry_hours', '24'));
                $stmt = $pdo->prepare(
                    'UPDATE `bookings` SET `status` = :s, `amount_kobo` = :amount,'
                    . ' `hold_expires_at` = DATE_ADD(NOW(), INTERVAL :hours HOUR) WHERE `id` = :id'
                );
                // Bind :hours as a real int so it is never interpolated into SQL.
                $stmt->bindValue(':s', 'confirmed', PDO::PARAM_STR);
                $stmt->bindValue(':amount', $confirmAmount, PDO::PARAM_INT);
                $stmt->bindValue(':hours', $holdHours, PDO::PARAM_INT);
                $stmt->bindValue(':id', $id, PDO::PARAM_INT);
                $stmt->execute();
                // Audit-log the state change (fail-safe; never blocks the action).
                drade_log_activity($id, $staffId, 'status_confirmed');
                drade_audit('booking_status', 'booking', $id, 'confirmed');
                $_SESSION['flash_success'] = 'Booking marked as confirmed.';
                break;

            case 'decline':
                // Paid bookings cannot be declined; use refund instead.
                if ((string) ($current['status'] ?? '') === 'paid') {
                    $_SESSION['flash_error'] = 'A paid booking cannot be declined. Use refund instead.';
                    break;
                }
                // Releasing the hold clears hold_expires_at with the status change.
                $stmt = $pdo->prepare(
                    'UPDATE `bookings` SET `status` = :s, `hold_expires_at` = NULL WHERE `id` = :id'
                );
                $stmt->execute([':s' => 'declined', ':id' => $id]);
                // Audit-log the state change (fail-safe; never blocks the action).
                drade_log_activity($id, $staffId, 'status_declined');
                drade_audit('booking_status', 'booking', $id, 'declined');
                $_SESSION['flash_success'] = 'Booking marked as declined.';
                break;

            case 'cancel':
                // Only a paid booking can be cancelled (then refunded).
                if ((string) ($current['status'] ?? '') !== 'paid') {
                    $_SESSION['flash_error'] = 'Only a paid booking can be cancelled.';
                    break;
                }
                // Releasing the hold clears hold_expires_at with the status change.
                $stmt = $pdo->prepare(
                    'UPDATE `bookings` SET `status` = :s, `hold_expires_at` = NULL WHERE `id` = :id'
                );
                $stmt->execute([':s' => 'cancelled', ':id' => $id]);
                // Audit-log the state change (fail-safe; never blocks the action).
                drade_log_activity($id, $staffId, 'status_cancelled');
                drade_audit('booking_status', 'booking', $id, 'cancelled');
                $_SESSION['flash_success'] = 'Booking marked as cancelled.';
                break;

            case 'refund':
                // Refunds are admin-only; staff role cannot refund (SPEC 2.4/2.3).
                drade_require_admin_role('admin');
                // Only a paid booking can be refunded.
                if ((string) ($current['status'] ?? '') !== 'paid') {
                    $_SESSION['flash_error'] = 'Only a paid booking can be refunded.';
                    break;
                }
                // Releasing the hold clears hold_expires_at with the status change.
                $stmt = $pdo->prepare(
                    'UPDATE `bookings` SET `status` = :s, `hold_expires_at` = NULL WHERE `id` = :id'
                );
                $stmt->execute([':s' => 'refunded', ':id' => $id]);
                // Audit-log the state change (fail-safe; never blocks the action).
                drade_log_activity($id, $staffId, 'status_refunded');
                // Record the refunded amount in the audit detail when known.
                $refundDetail = (int) ($current['amount_kobo'] ?? 0) > 0
                    ? drade_money_display((int) $current['amount_kobo'], (string) ($current['currency'] ?? 'NGN'))
                    : null;
                drade_audit('refund', 'booking', $id, $refundDetail);
                $_SESSION['flash_success'] = 'Booking marked as refunded.';
                break;

            case 'discount':
                // Discounting is admin-only; staff role cannot price a booking.
                drade_require_admin_role('admin');
                // Only an unpaid request still in the queue can be re-priced.
                if (!in_array((string) ($current['status'] ?? ''), ['new', 'reviewing'], true)) {
                    $_SESSION['flash_error'] = 'A discount can only be applied to a new or reviewing booking.';
                    break;
                }
                // Base price is always the venue fixed price, never typed by staff.
                $venueRow = ['key' => (string) ($current['venue_key'] ?? ''), 'id' => (int) $current['venue_id'], 'price_kobo' => (int) ($current['price_kobo'] ?? 0), 'capacity' => $current['capacity']];
                $baseKobo = (int) drade_venue_amount_kobo($venueRow, (int) ($current['guests'] ?? 0));
                if ($baseKobo <= 0) {
                    $_SESSION['flash_error'] = 'Pricing for this space is not set yet.';
                    break;
                }
                $dType   = isset($_POST['discount_type']) && is_string($_POST['discount_type']) ? strtolower(trim($_POST['discount_type'])) : 'none';
                $dValue  = isset($_POST['discount_value']) && is_string($_POST['discount_value']) ? trim($_POST['discount_value']) : '';
                $dReason = isset($_POST['discount_reason']) && is_string($_POST['discount_reason']) ? drade_sanitize_text($_POST['discount_reason'], 160) : '';
                // Percent capped 0-100; fixed naira capped at the base; net never < 0.
                $discountKobo = 0;
                if ($dType === 'percent' && is_numeric($dValue)) {
                    $pct = (float) $dValue;
                    if ($pct < 0 || $pct > 100) {
                        $_SESSION['flash_error'] = 'Enter a discount between 0 and 100%.';
                        break;
                    }
                    $discountKobo = (int) round($baseKobo * $pct / 100);
                } elseif ($dType === 'fixed' && is_numeric($dValue)) {
                    if ((float) $dValue < 0) {
                        $_SESSION['flash_error'] = 'Enter a discount of zero or more naira.';
                        break;
                    }
                    $discountKobo = min((int) round((float) $dValue * 100), $baseKobo);
                } elseif ($dType !== 'none') {
                    $_SESSION['flash_error'] = 'Choose a valid discount type and value.';
                    break;
                }
                if ($discountKobo > 0 && $dReason === '') {
                    $_SESSION['flash_error'] = 'Please give a reason for the discount.';
                    break;
                }
                $netKobo = max(0, $baseKobo - $discountKobo);
                // Status is not changed here; only the amount and discount columns.
                $stmt = $pdo->prepare(
                    'UPDATE `bookings` SET `amount_kobo` = :amount, `discount_kobo` = :disc, `discount_reason` = :reason WHERE `id` = :id'
                );
                $stmt->execute([
                    ':amount' => $netKobo,
                    ':disc'   => $discountKobo,
                    ':reason' => $discountKobo > 0 && $dReason !== '' ? $dReason : null,
                    ':id'     => $id,
                ]);
                $discDetail = 'discount=' . drade_money_display($discountKobo) . ' ' . $dReason;
                drade_audit('discount_applied', 'booking', $id, $discDetail);
                drade_log_activity($id, $staffId, 'discount_applied', drade_money_display($netKobo));
                $_SESSION['flash_success'] = 'Discount applied. Amount is now ' . drade_money_display($netKobo) . '.';
                break;

            case 'staff_note':
                $note = isset($_POST['staff_note']) && is_string($_POST['staff_note'])
                    ? drade_sanitize_text($_POST['staff_note'], 2000)
                    : '';
                $stmt = $pdo->prepare('UPDATE `bookings` SET `staff_note` = :note WHERE `id` = :id');
                $stmt->execute([':note' => $note !== '' ? $note : null, ':id' => $id]);
                // Audit-log the note with a short excerpt (fail-safe; never blocks).
                $excerpt = $note === '' ? null : mb_substr($note, 0, 120);
                drade_log_activity($id, $staffId, 'note_added', $excerpt);
                drade_audit('booking_status', 'booking', $id, 'note_added');
                $_SESSION['flash_success'] = 'Staff note saved.';
                break;

            case 'generate_link':
                if ((string) $current['status'] !== 'confirmed') {
                    $_SESSION['flash_error'] = 'Confirm the booking before generating a payment link.';
                    break;
                }
                // Price is fixed and stamped at confirm; no manual price guard remains.

                $result = drade_paystack_init($current);
                if (empty($result['ok']) || empty($result['data']['authorization_url'])) {
                    // Log the raw Paystack error; flash a generic message only.
                    drade_log_error('payment link failed: ' . (string) ($result['error'] ?? 'unknown'));
                    $_SESSION['flash_error'] = 'Could not start payment. Please try again.';
                    break;
                }

                $authUrl    = (string) $result['data']['authorization_url'];
                $reference  = (string) $current['reference'];
                // Refresh the hold so it covers the new link's lifetime; extend only.
                $linkHours = max(1, (int) drade_setting('payments_hold_expiry_hours', '24'));
                $upd = $pdo->prepare(
                    'UPDATE `bookings` SET `gateway` = :gateway, `gateway_ref` = :ref,'
                    . ' `hold_expires_at` = GREATEST(COALESCE(`hold_expires_at`, NOW()),'
                    . ' DATE_ADD(NOW(), INTERVAL :hours HOUR)) WHERE `id` = :id'
                );
                $upd->bindValue(':gateway', 'paystack', PDO::PARAM_STR);
                $upd->bindValue(':ref', $reference, PDO::PARAM_STR);
                $upd->bindValue(':hours', $linkHours, PDO::PARAM_INT);
                $upd->bindValue(':id', $id, PDO::PARAM_INT);
                $upd->execute();

                // Legacy rows may predate payment_token: issue+store one on demand.
                $token = (string) ($current['payment_token'] ?? '');
                if ($token === '') {
                    $token = drade_payment_token();
                    $tokStmt = $pdo->prepare('UPDATE `bookings` SET `payment_token` = :t WHERE `id` = :id');
                    $tokStmt->execute([':t' => $token, ':id' => $id]);
                }

                // Shareable customer link goes through pay.php, gated by the token.
                $offerLink = 'pay.php?ref=' . rawurlencode($reference) . '&t=' . rawurlencode($token);

                // Audit-log the generated link with its gateway reference (fail-safe).
                drade_log_activity($id, $staffId, 'payment_link_generated', $reference);
                drade_audit('payment_link_generated', 'booking', $id, $reference);

                $_SESSION['flash_link']    = $offerLink;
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
    $adminActive = 'bookings';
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

// A confirmed booking whose hold lapsed is still "confirmed" but no longer blocking.
$holdExpired = $status === 'confirmed'
    && isset($booking['hold_expires_at'])
    && $booking['hold_expires_at'] !== null
    && strtotime((string) $booking['hold_expires_at']) < time();

// Legacy rows may predate payment_token: issue+store one on demand for shareable links.
$payToken = (string) ($booking['payment_token'] ?? '');
if ($payToken === '' && in_array($status, ['confirmed', 'paid'], true)) {
    try {
        $payToken = drade_payment_token();
        $tokUpd = $pdo->prepare('UPDATE `bookings` SET `payment_token` = :t WHERE `id` = :id AND `payment_token` IS NULL');
        $tokUpd->execute([':t' => $payToken, ':id' => $id]);
        if ($tokUpd->rowCount() === 0) {
            // Another request won the race; re-read the stored token.
            $booking = $loadBooking($pdo, $id) ?? $booking;
            $payToken = (string) ($booking['payment_token'] ?? '');
        }
    } catch (Throwable $e) {
        drade_log_error('payment token issue failed: ' . $e->getMessage());
        $payToken = '';
    }
}

// Shareable pay.php link (token-gated) for the copy card + WhatsApp prefilled text.
$payLink = $payToken !== ''
    ? 'pay.php?ref=' . rawurlencode((string) $booking['reference']) . '&t=' . rawurlencode($payToken)
    : '';

// Advisory day-state conflict check (does not block); only booked/held days warn.
$conflictState = 'open';
try {
    $dayState = drade_venue_day_state((int) $booking['venue_id'], (string) $booking['booking_date']);
    $conflictState = (string) ($dayState['state'] ?? 'open');
} catch (Throwable $e) {
    drade_log_error('booking day_state failed: ' . $e->getMessage());
}
// A confirmed/paid booking is itself the day consumer: not a conflict.
$conflict = ($conflictState === 'booked' || $conflictState === 'held')
    && !in_array($status, ['confirmed', 'paid'], true);

// WhatsApp click-to-chat (only when enabled and a number is configured).
$whatsappEnabled = (string) drade_setting('whatsapp_enabled', '0') === '1';
$whatsappNumber  = (string) drade_setting('whatsapp_number', '');
$whatsappLink    = '';
if ($whatsappEnabled && $whatsappNumber !== '') {
    $waText = 'Hello ' . (string) $booking['customer_name'] . ', this is Drade Consulting '
        . 'about your booking request ' . (string) $booking['reference'] . '.';
    // Include the token-gated pay link so the customer can pay straight from chat.
    if ($payLink !== '') {
        $waText .= ' You can pay securely here: ' . drade_base_url() . '/' . $payLink;
    }
    $whatsappLink = 'https://wa.me/' . rawurlencode($whatsappNumber) . '?text=' . rawurlencode($waText);
}

// Every status now has its own pill style in admin.css.
$pillClass = 'status-' . $status;

// ---- Activity History: load recent log rows + resolve actor names ------------
// Map raw action codes to friendly labels for the timeline (DESIGN 2.9).
$activityLabels = [
    'created'                => 'Booking request created',
    'status_confirmed'       => 'Booking confirmed',
    'status_declined'        => 'Booking declined',
    'status_cancelled'       => 'Booking cancelled',
    'status_refunded'        => 'Booking refunded',
    'payment_link_generated' => 'Payment link generated',
    'paid'                   => 'Payment received',
    'note_added'             => 'Staff note added',
];

$activity = [];
try {
    $actStmt = $pdo->prepare(
        'SELECT `staff_id`, `action`, `detail`, `created_at`'
        . ' FROM `booking_activity` WHERE `booking_id` = :id'
        . ' ORDER BY `created_at` DESC, `id` DESC LIMIT 20'
    );
    $actStmt->execute([':id' => $id]);
    $rows = $actStmt->fetchAll();
    if (is_array($rows)) {
        $activity = $rows;
    }

    // Resolve distinct staff ids to names in one query.
    $staffIds = [];
    foreach ($activity as $act) {
        if ($act['staff_id'] !== null) {
            $staffIds[(int) $act['staff_id']] = true;
        }
    }
    $staffNames = [];
    if ($staffIds !== []) {
        $ids   = array_keys($staffIds);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $nameStmt = $pdo->prepare(
            'SELECT `id`, `name`, `email` FROM `staff_users` WHERE `id` IN (' . $marks . ')'
        );
        $nameStmt->execute($ids);
        foreach ($nameStmt->fetchAll() as $sr) {
            $nm = trim((string) ($sr['name'] ?? ''));
            $staffNames[(int) $sr['id']] = $nm !== '' ? $nm : (string) ($sr['email'] ?? '');
        }
    }
} catch (Throwable $e) {
    // Table may be missing on an un-migrated database; show the empty state.
    drade_log_error('activity load failed: ' . $e->getMessage());
    $activity   = [];
    $staffNames = [];
}

$adminTitle  = 'Booking ' . (string) ($booking['reference'] ?? '');
$adminActive = 'bookings';
// Hero band already shows the identity; suppress the duplicate header title.
$adminHideTitle = true;
require __DIR__ . '/partials/header.php';

// Presentation-only helpers for the workspace layout below (no data changes).
$amountKobo     = (int) ($booking['amount_kobo'] ?? 0);
$priceSet       = $amountKobo > 0;
$discountKobo   = (int) ($booking['discount_kobo'] ?? 0);
$discountReason = (string) ($booking['discount_reason'] ?? '');
// Fixed base price for this space, used to show "was" and the discount card.
$baseKobo = 0;
if (function_exists('drade_venue_amount_kobo')) {
    $baseKobo = (int) drade_venue_amount_kobo(
        ['key' => (string) ($booking['venue_key'] ?? ''), 'id' => (int) ($booking['venue_id'] ?? 0), 'price_kobo' => (int) ($booking['price_kobo'] ?? 0), 'capacity' => $booking['capacity'] ?? null],
        (int) ($booking['guests'] ?? 0)
    );
}
$canDiscount    = in_array($status, ['new', 'reviewing'], true) && $baseKobo > 0;
// Admin-only discount UI; mirrors the header's role flag from the session.
$isAdmin = ((string) (drade_admin_user()['role'] ?? 'staff')) === 'admin';
$bookingPrimary = null; // which action the rail emphasises for this status
if ($status === 'new' || $status === 'reviewing') {
    $bookingPrimary = 'confirm';
} elseif ($status === 'confirmed') {
    // 'price' can no longer occur: pricing is fixed and stamped at confirm.
    $bookingPrimary = 'link';
}

// Stepper state: furthest stage reached (0 requested, 1 confirmed, 2 paid).
$reached = 0;
if ($status === 'confirmed') {
    $reached = 1;
}
if ($status === 'paid' || $status === 'refunded') {
    $reached = 2;
}
$bookingStepState = static function (int $i) use ($status, $reached): string {
    if ($status === 'refunded') {
        return 'done';
    }
    if ($i < $reached) {
        return 'done';
    }
    return $i === $reached ? 'current' : '';
};

// Renders a value, or a quiet dash placeholder when the field is empty.
$disp = static function (string $v): string {
    return $v !== '' ? drade_h($v) : '<span class="is-empty">&mdash;</span>';
};

$guestsCount = (int) ($booking['guests'] ?? 0);
$guestsLabel = $guestsCount === 1 ? 'guest' : 'guests';
$startTime   = drade_h(substr((string) ($booking['start_time'] ?? ''), 0, 5));
$endTime     = drade_h(substr((string) ($booking['end_time'] ?? ''), 0, 5));
?>

<p class="booking-back"><a href="dashboard.php">&larr; Back to all bookings</a></p>

<?php if ($flashSuccess !== ''): ?>
  <div class="notice success" role="status"><?= drade_h($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="notice error" role="alert"><?= drade_h($flashError) ?></div>
<?php endif; ?>

<?php
// Show the freshly generated link, else fall back to the persistent token link.
$shareLink = $flashLink !== '' ? $flashLink : $payLink;
?>
<?php if ($shareLink !== ''): ?>
  <div class="record-detail booking-link-card">
    <h3 class="booking-card-title"><?= $flashLink !== '' ? 'Payment link ready' : 'Customer payment link' ?></h3>
    <label for="paymentLink">Secure payment link (includes access token)
      <input id="paymentLink" type="text" readonly value="<?= drade_h(drade_base_url() . '/' . $shareLink) ?>">
    </label>
    <div class="action-row">
      <button class="btn" type="button" data-copy="#paymentLink">Copy link</button>
      <a class="btn btn-outline" href="<?= drade_h(drade_base_url() . '/' . $shareLink) ?>" target="_blank" rel="noopener">Open payment page</a>
    </div>
  </div>
<?php endif; ?>

<div class="booking-layout">
  <div class="booking-main">

    <!-- Header band anchors the page: who, where, when, and current state. -->
    <section class="record booking-hero">
      <div class="booking-hero-row">
        <div class="booking-identity">
          <div class="reference"><?= drade_h((string) ($booking['reference'] ?? '')) ?></div>
          <h2><?= drade_h((string) ($booking['customer_name'] ?? '')) ?></h2>
          <p class="booking-when">
            <?= drade_h((string) ($booking['venue_name'] ?? '')) ?>
            <span class="booking-when-sep" aria-hidden="true">&middot;</span>
            <?= drade_h((string) ($booking['booking_date'] ?? '')) ?>
            <span class="booking-when-sep" aria-hidden="true">&middot;</span>
            <?= $startTime ?>&ndash;<?= $endTime ?>
            <span class="booking-when-sep" aria-hidden="true">&middot;</span>
            <?= $guestsCount ?> <?= $guestsLabel ?>
          </p>
        </div>
        <div class="booking-state">
          <span class="status-pill <?= drade_h($pillClass) ?>"><?= drade_h($status) ?></span>
          <?php if ($holdExpired): ?>
            <!-- Presentation only: flag a confirmed booking whose hold has lapsed. -->
            <span class="status-pill status-hold-expired">Hold expired</span>
          <?php endif; ?>
          <ol class="booking-stepper" aria-label="Booking progress">
            <?php foreach (['Requested', 'Confirmed', 'Paid'] as $stepIndex => $stepLabel): $stepState = $bookingStepState($stepIndex); ?>
              <li class="booking-step<?= $stepState !== '' ? ' is-' . $stepState : '' ?>"<?= $stepState === 'current' ? ' aria-current="step"' : '' ?>><?= drade_h($stepLabel) ?></li>
            <?php endforeach; ?>
          </ol>
        </div>
      </div>
    </section>

    <?php if ($conflict): ?>
      <!-- Day-state warning stays prominent, directly under the header band. -->
      <div class="conflict">
        Heads up: another booking already <?= $conflictState === 'held' ? 'holds' : 'takes' ?> this whole day
        for this space, so confirming would double-book it.
      </div>
    <?php endif; ?>

    <section class="record booking-facts">
      <!-- Facts grouped for scanning instead of one flat fifteen-row grid. -->
      <div class="booking-group">
        <h3 class="booking-group-title">Guest &amp; event</h3>
        <div class="record-info booking-info">
          <div><b>Email</b><?= $disp((string) ($booking['customer_email'] ?? '')) ?></div>
          <div><b>Phone</b><?= $disp((string) ($booking['customer_phone'] ?? '')) ?></div>
          <div><b>Guests</b><?= $guestsCount ?></div>
          <div><b>Purpose</b><?= $disp((string) ($booking['purpose'] ?? '')) ?></div>
        </div>
        <?php if (!empty($booking['notes'])): ?>
          <div class="visitor-message booking-note"><b>Customer notes:</b> <?= drade_h((string) $booking['notes']) ?></div>
        <?php endif; ?>
      </div>

      <div class="booking-group">
        <h3 class="booking-group-title">Schedule</h3>
        <div class="record-info booking-info">
          <div><b>Date</b><?= drade_h((string) ($booking['booking_date'] ?? '')) ?></div>
          <div><b>Time</b><?= $startTime ?>&ndash;<?= $endTime ?></div>
          <div><b>Created</b><?= drade_h((string) ($booking['created_at'] ?? '')) ?></div>
          <div><b>Updated</b><?= drade_h((string) ($booking['updated_at'] ?? '')) ?></div>
        </div>
      </div>

      <div class="booking-group">
        <h3 class="booking-group-title">Payment</h3>
        <p class="booking-amount">
          <span class="booking-amount-value<?= $priceSet ? '' : ' is-empty' ?>"><?= $priceSet ? drade_h(drade_money($amountKobo, $currency)) : 'Not set yet' ?></span>
        </p>
        <div class="record-info booking-info">
          <div><b>Gateway</b><?= $disp((string) ($booking['gateway'] ?? '')) ?></div>
          <div><b>Gateway ref</b><?= $disp((string) ($booking['gateway_ref'] ?? '')) ?></div>
          <div><b>Payment verified</b><?= $disp((string) ($booking['payment_verified_at'] ?? '')) ?></div>
          <!-- Fixed price and any discount applied for the payment link. -->
          <div><b>Fixed price</b><?= $baseKobo > 0 ? drade_h(drade_money_display($baseKobo, $currency)) : '<span class="is-empty">&mdash;</span>' ?></div>
          <?php if ($discountKobo > 0): ?>
          <div><b>Discount</b>&minus;<?= drade_h(drade_money_display($discountKobo, $currency)) ?><?= $discountReason !== '' ? ' (' . drade_h($discountReason) . ')' : '' ?></div>
          <?php endif; ?>
        </div>
      </div>
    </section>
  </div>

  <aside class="booking-side" aria-label="Booking actions">
    <!-- Activity History timeline sits above the quick-action rail (DESIGN 2.9). -->
    <section class="record-detail booking-activity">
      <h3 class="booking-card-title">Activity History</h3>
      <?php if ($activity === []): ?>
        <p class="is-empty">No activity yet.</p>
      <?php else: ?>
        <ol class="timeline">
          <?php foreach ($activity as $act): ?>
            <?php
              $actCode   = (string) ($act['action'] ?? '');
              $actLabel  = $activityLabels[$actCode] ?? ucwords(str_replace('_', ' ', $actCode));
              $actDetail = isset($act['detail']) && $act['detail'] !== null ? (string) $act['detail'] : '';
              $whoId   = $act['staff_id'] !== null ? (int) $act['staff_id'] : null;
              $whoName = $whoId !== null && isset($staffNames[$whoId]) && $staffNames[$whoId] !== ''
                  ? $staffNames[$whoId]
                  : ($whoId !== null ? 'Staff #' . $whoId : 'System');
              $whenRaw = (string) ($act['created_at'] ?? '');
            ?>
            <li class="timeline-item">
              <span class="timeline-dot" aria-hidden="true"></span>
              <span class="timeline-when"><?= drade_h($whenRaw) ?></span>
              <span class="timeline-what">
                <?= drade_h($actLabel) ?><?= $actDetail !== '' ? ' — ' . drade_h($actDetail) : '' ?>
              </span>
              <span class="timeline-who"><?= drade_h($whoName) ?></span>
            </li>
          <?php endforeach; ?>
        </ol>
      <?php endif; ?>
    </section>

    <section class="record-detail booking-actions">
      <h3 class="booking-card-title">Actions</h3>
      <?php if ($bookingPrimary === 'confirm' || $bookingPrimary === 'link'): ?>
        <p class="booking-card-kicker">Suggested next step</p>
      <?php endif; ?>

      <?php if ($bookingPrimary === 'link'): ?>
        <!-- Payment link is the next step once the booking is confirmed. -->
        <form method="post" action="booking.php?id=<?= drade_h((string) $id) ?>" class="record-simple-form">
          <?= drade_csrf_field() ?>
          <input type="hidden" name="action" value="generate_link">
          <div class="smallprint">
            Creates a Paystack checkout for the customer. Requires status confirmed.
          </div>
          <button class="btn" type="submit">Generate payment link</button>
        </form>
      <?php endif; ?>

      <div class="action-row">
        <form method="post" action="booking.php?id=<?= drade_h((string) $id) ?>">
          <?= drade_csrf_field() ?>
          <input type="hidden" name="action" value="confirm">
          <button class="btn<?= $bookingPrimary === 'confirm' ? '' : ' btn-outline' ?>" type="submit">Confirm</button>
        </form>
        <?php if ($whatsappLink !== ''): ?>
          <a class="btn btn-outline" href="<?= drade_h($whatsappLink) ?>" target="_blank" rel="noopener">Message customer (WhatsApp)</a>
        <?php endif; ?>
      </div>

      <?php if ($bookingPrimary !== 'link'): ?>
        <form method="post" action="booking.php?id=<?= drade_h((string) $id) ?>" class="record-simple-form booking-genform">
          <?= drade_csrf_field() ?>
          <input type="hidden" name="action" value="generate_link">
          <div class="smallprint">
            Creates a Paystack checkout for the customer. Requires status confirmed.
          </div>
          <button class="btn btn-outline" type="submit">Generate payment link</button>
        </form>
      <?php endif; ?>

      <?php if ($canDiscount): ?>
        <!-- Discount is the only pricing input; the fixed price below cannot change. -->
        <section class="record-detail booking-discount-card">
          <h4 class="booking-card-title">Apply discount</h4>
          <p class="smallprint">Fixed price for this space: <strong><?= drade_h(drade_money_display($baseKobo, $currency)) ?></strong>. Admin only.</p>
          <?php if ($discountKobo > 0): ?>
            <p class="smallprint">Current discount: &minus;<?= drade_h(drade_money_display($discountKobo, $currency)) ?><?= $discountReason !== '' ? ' (' . drade_h($discountReason) . ')' : '' ?></p>
          <?php endif; ?>
          <?php if ($isAdmin): ?>
            <form method="post" action="booking.php?id=<?= drade_h((string) $id) ?>" class="record-simple-form">
              <?= drade_csrf_field() ?>
              <input type="hidden" name="action" value="discount">
              <label>Discount type
                <select name="discount_type">
                  <option value="none">No discount (full price)</option>
                  <option value="percent">Percent off</option>
                  <option value="fixed">Fixed amount off (NGN)</option>
                </select>
              </label>
              <label>Discount value
                <input type="text" name="discount_value" inputmode="decimal" maxlength="12" placeholder="e.g. 10 or 5000">
              </label>
              <label>Reason
                <input type="text" name="discount_reason" maxlength="160">
              </label>
              <button class="btn btn-outline" type="submit">Apply discount</button>
            </form>
          <?php else: ?>
            <p class="smallprint">Applying a discount is admin-only.</p>
          <?php endif; ?>
        </section>
      <?php endif; ?>

      <!-- Destructive actions sit apart, quieter, each behind a JS confirm. -->
      <div class="booking-danger">
        <h4 class="booking-danger-title">Destructive</h4>
        <form method="post" action="booking.php?id=<?= drade_h((string) $id) ?>" data-confirm="Decline this booking request?">
          <?= drade_csrf_field() ?>
          <input type="hidden" name="action" value="decline">
          <button class="btn btn-quiet" type="submit">Decline</button>
        </form>
        <form method="post" action="booking.php?id=<?= drade_h((string) $id) ?>" data-confirm="Mark this booking as cancelled?">
          <?= drade_csrf_field() ?>
          <input type="hidden" name="action" value="cancel">
          <button class="btn btn-quiet" type="submit">Mark cancelled</button>
        </form>
        <form method="post" action="booking.php?id=<?= drade_h((string) $id) ?>" data-confirm="Mark this booking as refunded?">
          <?= drade_csrf_field() ?>
          <input type="hidden" name="action" value="refund">
          <button class="btn btn-quiet" type="submit">Mark refunded</button>
        </form>
      </div>
    </section>

    <section class="record-detail booking-notecard">
      <h3 class="booking-card-title">Staff note</h3>
      <?php if (!empty($booking['staff_note'])): ?>
        <div class="visitor-message booking-note"><b>Current note:</b> <?= drade_h((string) $booking['staff_note']) ?></div>
      <?php endif; ?>
      <form method="post" action="booking.php?id=<?= drade_h((string) $id) ?>" class="record-note-form">
        <?= drade_csrf_field() ?>
        <input type="hidden" name="action" value="staff_note">
        <label>Internal note
          <textarea name="staff_note" rows="3" maxlength="2000"><?= drade_h((string) ($booking['staff_note'] ?? '')) ?></textarea>
        </label>
        <button class="btn btn-outline" type="submit">Save note</button>
      </form>
    </section>
  </aside>
</div>

<p class="dashboard-footnote">
  <a href="dashboard.php">Back to all bookings</a>
</p>

<?php require __DIR__ . '/partials/footer.php'; ?>
