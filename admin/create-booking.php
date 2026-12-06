<?php
/**
 * Drade Consulting - admin "Create discounted booking" page.
 *
 * Admin-only creation of a booking on a customer's behalf: the narrow return of
 * "Confirm" (Q6). Staff never see this page. It validates the same fields as the
 * public endpoint, checks the day with drade_venue_day_state(), stamps the
 * venue's fixed price, applies a discount (percent or fixed naira) and inserts
 * the booking as confirmed with a payment hold, so the existing generate_link
 * action can issue the payment link. Pricing is never typed by hand here - only
 * the discount is entered.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';

// Creating a discounted booking is admin-only; staff get the branded 403.
drade_require_admin_role('admin');

$adminTitle  = 'Create discounted booking';
$adminActive = 'bookings';

$pdo = drade_db();

$staffId   = null;
$adminUser = drade_admin_user();
if (is_array($adminUser) && isset($adminUser['id'])) {
    $staffId = (int) $adminUser['id'];
}

/**
 * Apply the discount to a fixed base amount. Percent is capped at 0-100; fixed
 * naira is capped at the base. Returns discount in kobo and the net amount.
 *
 * @return array{v_percent:?int,v_fixed:?int,invalid:bool,discount_kobo:int,amount_kobo:int}
 */
$computeDiscount = static function (string $type, string $valueRaw, int $baseKobo): array {
    $out = ['discount_kobo' => 0, 'amount_kobo' => $baseKobo, 'invalid' => false];

    if ($type === 'none' || $valueRaw === '') {
        return $out;
    }

    if ($type === 'percent') {
        $pct = is_numeric($valueRaw) ? (float) $valueRaw : -1.0;
        if ($pct < 0 || $pct > 100) {
            $out['invalid'] = true;
            return $out;
        }
        $out['discount_kobo'] = (int) round($baseKobo * $pct / 100);
    } elseif ($type === 'fixed') {
        $ngn = is_numeric($valueRaw) ? (float) $valueRaw : -1.0;
        if ($ngn < 0) {
            $out['invalid'] = true;
            return $out;
        }
        $out['discount_kobo'] = min((int) round($ngn * 100), $baseKobo);
    } else {
        // Unknown type: reject rather than silently ignore a mistyped discount.
        $out['invalid'] = true;
        return $out;
    }

    if ($out['discount_kobo'] > $baseKobo) {
        $out['discount_kobo'] = $baseKobo;
    }
    $out['amount_kobo'] = max(0, $baseKobo - $out['discount_kobo']);

    return $out;
};

// ---- POST: validate, insert, redirect (PRG) ---------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!drade_csrf_check()) {
        $_SESSION['flash_error'] = 'Your session expired. Please try again.';
        header('Location: create-booking.php');
        exit;
    }

    // Keep submitted values so the form can be re-shown with the error.
    $old = [
        'venue'    => isset($_POST['venue']) ? strtolower(trim((string) $_POST['venue'])) : '',
        'date'     => isset($_POST['date']) ? trim((string) $_POST['date']) : '',
        'start'    => isset($_POST['start']) ? trim((string) $_POST['start']) : '',
        'end'      => isset($_POST['end']) ? trim((string) $_POST['end']) : '',
        'guests'   => isset($_POST['guests']) ? (int) $_POST['guests'] : 0,
        'name'     => isset($_POST['name']) ? drade_sanitize_text((string) $_POST['name'], 100) : '',
        'email'    => isset($_POST['email']) ? trim((string) $_POST['email']) : '',
        'phone'    => isset($_POST['phone']) ? drade_sanitize_text((string) $_POST['phone'], 35) : '',
        'purpose'  => isset($_POST['purpose']) ? drade_sanitize_text((string) $_POST['purpose'], 120) : '',
        'notes'    => isset($_POST['notes']) ? drade_sanitize_text((string) $_POST['notes'], 2000) : '',
        'd_type'   => isset($_POST['discount_type']) ? strtolower(trim((string) $_POST['discount_type'])) : 'none',
        'd_value'  => isset($_POST['discount_value']) ? trim((string) $_POST['discount_value']) : '',
        'd_reason' => isset($_POST['discount_reason']) ? drade_sanitize_text((string) $_POST['discount_reason'], 160) : '',
    ];

    $err = static function (string $message) use ($old): void {
        // Stash the form so the GET re-renders it with the message.
        $_SESSION['create_booking_old']     = $old;
        $_SESSION['create_booking_error']   = $message;
        header('Location: create-booking.php');
        exit;
    };

    // ---- Same validation rules as api/create-booking.php:116-168 -----------
    $venue = drade_venue_by_key($old['venue']);
    if ($venue === null) {
        $err('Please choose a valid space.');
    }

    // drade_valid_date() also rejects past dates.
    if (!drade_valid_date($old['date'])) {
        $err('Please choose a valid date.');
    }
    if (!drade_valid_time($old['start'])) {
        $err('Please enter a valid start time.');
    }
    if (!drade_valid_time($old['end'])) {
        $err('Please enter a valid end time.');
    }
    if (!drade_time_lt($old['start'], $old['end'])) {
        $err('The end time must be after the start time.');
    }
    if ($old['guests'] < 1 || $old['guests'] > 500) {
        $err('Number of guests must be between 1 and 500.');
    }
    if (mb_strlen($old['name']) < 2 || mb_strlen($old['name']) > 100) {
        $err('Please enter the customer full name.');
    }
    if ($old['email'] === '' || strlen($old['email']) > 150 || !filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
        $err('Please enter a valid email address.');
    }
    if ($old['phone'] !== '' && (mb_strlen($old['phone']) < 7 || !preg_match('/^[0-9+()\-\s]{7,35}$/', $old['phone']))) {
        $err('Please enter a valid phone number.');
    }

    // ---- Fixed price from the venue (never typed) --------------------------
    $baseKobo = drade_venue_amount_kobo($venue, $old['guests']);
    if ($baseKobo <= 0) {
        $err('Pricing for this space is not set yet.');
    }

    // ---- Day-state check (same messages as the public endpoint) ------------
    $date = $old['date'];
    $day  = drade_venue_day_state((int) $venue['id'], $date);
    if ($day['state'] === 'blocked' || $day['state'] === 'booked') {
        $err('That date is not available; please choose another.');
    }
    if ($day['seats_total'] !== null) {
        if ($old['guests'] > ($day['seats_left'] ?? 0)) {
            $err('Only ' . max(0, (int) $day['seats_left']) . ' seat(s) left on that day.');
        }
    } elseif ($venue['capacity'] !== null && $old['guests'] > (int) $venue['capacity']) {
        $err('That exceeds the capacity for this space.');
    }
    $partialBlock = drade_blocked_slot((int) $venue['id'], $date, $old['start'], $old['end']);
    if ($partialBlock !== null && ($partialBlock['start_time'] !== null && $partialBlock['end_time'] !== null)) {
        $err('That time is not available; please choose another.');
    }

    // ---- Discount (the only new pricing input) -----------------------------
    $disc = $computeDiscount($old['d_type'], $old['d_value'], $baseKobo);
    if ($disc['invalid']) {
        $err('Enter a discount between 0 and 100% or a naira amount.');
    }
    $discountKobo = (int) $disc['discount_kobo'];
    $amountKobo   = (int) $disc['amount_kobo'];
    $reason       = $discountKobo > 0 ? $old['d_reason'] : '';

    // ---- Insert (retry once on duplicate reference) ------------------------
    $holdHours = max(1, (int) drade_setting('payments_hold_expiry_hours', '24'));
    $sql = 'INSERT INTO bookings
            (reference, venue_id, booking_date, start_time, end_time, guests,
             customer_name, customer_email, customer_phone, purpose, notes,
             amount_kobo, discount_kobo, discount_reason, currency, status,
             payment_token, hold_expires_at)
            VALUES
            (:reference, :venue_id, :booking_date, :start_time, :end_time, :guests,
             :customer_name, :customer_email, :customer_phone, :purpose, :notes,
             :amount_kobo, :discount_kobo, :discount_reason, :currency, :status,
             :payment_token, DATE_ADD(NOW(), INTERVAL :hours HOUR))';

    $reference = '';
    $newId     = 0;
    $inserted  = false;

    for ($attempt = 0; $attempt < 2; $attempt++) {
        $reference    = drade_ref();
        $paymentToken = drade_payment_token();
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(':reference', $reference, PDO::PARAM_STR);
            $stmt->bindValue(':venue_id', (int) $venue['id'], PDO::PARAM_INT);
            $stmt->bindValue(':booking_date', $date, PDO::PARAM_STR);
            $stmt->bindValue(':start_time', $old['start'], PDO::PARAM_STR);
            $stmt->bindValue(':end_time', $old['end'], PDO::PARAM_STR);
            $stmt->bindValue(':guests', $old['guests'], PDO::PARAM_INT);
            $stmt->bindValue(':customer_name', $old['name'], PDO::PARAM_STR);
            $stmt->bindValue(':customer_email', $old['email'], PDO::PARAM_STR);
            $stmt->bindValue(':customer_phone', $old['phone'] !== '' ? $old['phone'] : null, PDO::PARAM_STR);
            $stmt->bindValue(':purpose', $old['purpose'] !== '' ? $old['purpose'] : null, PDO::PARAM_STR);
            $stmt->bindValue(':notes', $old['notes'] !== '' ? $old['notes'] : null, PDO::PARAM_STR);
            $stmt->bindValue(':amount_kobo', $amountKobo, PDO::PARAM_INT);
            $stmt->bindValue(':discount_kobo', $discountKobo, PDO::PARAM_INT);
            $stmt->bindValue(':discount_reason', $reason !== '' ? $reason : null, PDO::PARAM_STR);
            $stmt->bindValue(':currency', 'NGN', PDO::PARAM_STR);
            $stmt->bindValue(':status', 'confirmed', PDO::PARAM_STR);
            $stmt->bindValue(':payment_token', $paymentToken, PDO::PARAM_STR);
            // Bind :hours as a real int so it is never interpolated into SQL.
            $stmt->bindValue(':hours', $holdHours, PDO::PARAM_INT);
            $stmt->execute();
            $newId    = (int) $pdo->lastInsertId();
            $inserted = true;
            break;
        } catch (PDOException $e) {
            // 23000 = integrity constraint violation (duplicate reference). Retry once.
            if ($attempt === 0 && ((string) $e->getCode() === '23000' || $e->getCode() === 23000)) {
                continue;
            }
            drade_log_error('create-booking (admin) insert failed: ' . $e->getMessage());
            $err('We could not save the booking. Please try again.');
        }
    }

    if (!$inserted || $newId <= 0) {
        $err('We could not save the booking. Please try again.');
    }

    // ---- Audit + activity (fail-safe helpers; never block) ----------------
    drade_audit('booking_status', 'booking', $newId, 'confirmed');
    if ($discountKobo > 0) {
        $discDetail = 'discount=' . drade_money_display($discountKobo) . ' ' . $reason;
        drade_audit('discount_applied', 'booking', $newId, $discDetail);
    }
    drade_log_activity($newId, $staffId, 'created', $reference);
    drade_log_activity($newId, $staffId, 'status_confirmed');

    $_SESSION['flash_success'] = 'Booking ' . $reference . ' created as confirmed at '
        . drade_money_display($amountKobo) . '. Generate the payment link below.';
    header('Location: booking.php?id=' . $newId);
    exit;
}

// ---- GET: load flash + old form values, render -----------------------------
$flashError = isset($_SESSION['create_booking_error']) && is_string($_SESSION['create_booking_error'])
    ? $_SESSION['create_booking_error'] : '';
$old = isset($_SESSION['create_booking_old']) && is_array($_SESSION['create_booking_old'])
    ? $_SESSION['create_booking_old'] : [];
unset($_SESSION['create_booking_error'], $_SESSION['create_booking_old']);

$val = static function (array $a, string $k, string $d = '') use ($old): string {
    return isset($old[$k]) && is_string($old[$k]) ? (string) $old[$k] : $d;
};
$oldGuests = isset($old['guests']) && is_int($old['guests']) ? max(1, (int) $old['guests']) : 1;
$oldType   = $val($old, 'd_type', 'none');
$venues    = drade_available_venues();
$today     = (new DateTimeImmutable('today'))->format('Y-m-d');

require __DIR__ . '/partials/header.php';
?>

<div class="settings-panel">
  <section class="panel-card">
    <h2 class="panel-card-title">Create discounted booking</h2>
    <p class="settings-note">
      Creates a booking on the customer&rsquo;s behalf as <strong>confirmed</strong> with a
      <?= (int) max(1, (int) drade_setting('payments_hold_expiry_hours', '24')) ?>-hour payment hold.
      The price is fixed per space; you only enter a discount. After saving you generate the payment link.
    </p>

    <?php if ($flashError !== ''): ?>
      <div class="notice error" role="alert"><?= drade_h($flashError) ?></div>
    <?php endif; ?>

    <form method="post" action="create-booking.php" class="record-settings-form">
      <?= drade_csrf_field() ?>

      <label>Space
        <select name="venue" required>
          <option value="">Choose a space</option>
          <?php foreach ($venues as $v): ?>
            <option value="<?= drade_h((string) $v['key']) ?>"<?= $val($old, 'venue') === (string) $v['key'] ? ' selected' : '' ?>>
              <?= drade_h((string) $v['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </label>

      <label>Date
        <input type="date" name="date" required min="<?= drade_h($today) ?>" value="<?= drade_h($val($old, 'date')) ?>">
      </label>

      <label>Start time
        <input type="time" name="start" required value="<?= drade_h($val($old, 'start')) ?>">
      </label>
      <label>End time
        <input type="time" name="end" required value="<?= drade_h($val($old, 'end')) ?>">
      </label>

      <label>Number of guests
        <input type="number" name="guests" min="1" max="500" step="1" inputmode="numeric" required value="<?= $oldGuests ?>">
      </label>

      <label>Customer name
        <input type="text" name="name" maxlength="100" required value="<?= drade_h($val($old, 'name')) ?>">
      </label>
      <label>Customer email
        <input type="email" name="email" maxlength="150" required value="<?= drade_h($val($old, 'email')) ?>">
      </label>
      <label>Customer phone
        <input type="text" name="phone" maxlength="35" value="<?= drade_h($val($old, 'phone')) ?>">
      </label>
      <label>Purpose
        <input type="text" name="purpose" maxlength="120" value="<?= drade_h($val($old, 'purpose')) ?>">
      </label>
      <label>Notes
        <textarea name="notes" rows="3" maxlength="2000"><?= drade_h($val($old, 'notes')) ?></textarea>
      </label>

      <h3 class="booking-card-title">Discount</h3>
      <label>Discount type
        <select name="discount_type">
          <option value="none"<?= $oldType === 'none' ? ' selected' : '' ?>>No discount (full price)</option>
          <option value="percent"<?= $oldType === 'percent' ? ' selected' : '' ?>>Percent off</option>
          <option value="fixed"<?= $oldType === 'fixed' ? ' selected' : '' ?>>Fixed amount off (NGN)</option>
        </select>
      </label>
      <label>Discount value
        <input type="text" name="discount_value" inputmode="decimal" maxlength="12" placeholder="e.g. 10 or 5000" value="<?= drade_h($val($old, 'd_value')) ?>">
      </label>
      <p class="help">Percent: 0&ndash;100. Fixed: naira off the price, capped at the price. Leave blank for full price.</p>
      <label>Discount reason
        <input type="text" name="discount_reason" maxlength="160" value="<?= drade_h($val($old, 'd_reason')) ?>">
      </label>
      <p class="help">Recorded for the audit trail; required when a discount is applied.</p>

      <button class="btn" type="submit">Create booking</button>
    </form>
  </section>
</div>

<?php require __DIR__ . '/partials/footer.php'; ?>
