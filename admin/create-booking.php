<?php
/**
 * Drade Consulting - admin "Create booking" page.
 *
 * Staff and admin creation of a booking on a customer's behalf (the narrow
 * return of "Confirm"). Both authenticated roles may use this page. The engine
 * is the same one the public checkout uses:
 *
 *   - drade_quote() is the ONLY source of dates, duration, package snapshot and
 *     money. Client amounts, prices, bases and end dates are never trusted.
 *   - The quote (and therefore the range-availability check over every
 *     inclusive date) runs while holding a venue row lock (SELECT ... FOR UPDATE)
 *     in the same transaction as the insert, exactly like api/create-booking.php,
 *     so a concurrent public booking cannot slip in between check and insert.
 *   - Non-workspace venues are full-day exclusive bookings (00:00:00-23:59:59);
 *     workspace is per-seat per day. Package rates DERIVE the end date from the
 *     package duration and are always stored as full-day spans.
 *   - A selected package carries a catalogue discount: stacking a manual
 *     discretionary discount on top is refused (clear error). Manual discounts
 *     remain available for day/range bookings and require a reason.
 *
 * After the booking is saved, the customer receives its payment link by email.
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/booking-mail.php';

// Both staff and admins may create bookings with discounts.
drade_require_admin_role('admin', 'staff');

$adminTitle  = 'Create booking';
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
 * @return array{discount_kobo:int,amount_kobo:int,invalid:bool}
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

// ---- POST: validate, quote under lock, insert, redirect (PRG) ----------------
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!drade_csrf_check()) {
        $_SESSION['flash_error'] = 'Your session expired. Please try again.';
        header('Location: dashboard.php?create=1');
        exit;
    }

    // Keep submitted values so the form can be re-shown with the error. The
    // slot times exist only for a legacy enquiry flow; new bookings are
    // always full-day and the engine sets start_time/end_time authoritatively.
    $old = [
        'venue'    => isset($_POST['venue']) && is_string($_POST['venue']) ? strtolower(trim($_POST['venue'])) : '',
        'start_date' => isset($_POST['start_date']) && is_string($_POST['start_date']) ? trim($_POST['start_date']) : '',
        'end_date' => isset($_POST['end_date']) && is_string($_POST['end_date']) ? trim($_POST['end_date']) : '',
        'package'  => isset($_POST['package']) && is_string($_POST['package']) ? trim($_POST['package']) : '',
        'start'    => isset($_POST['start']) && is_string($_POST['start']) ? trim($_POST['start']) : '',
        'end'      => isset($_POST['end']) && is_string($_POST['end']) ? trim($_POST['end']) : '',
        'guests'   => isset($_POST['guests']) ? (int) $_POST['guests'] : 0,
        'name'     => isset($_POST['name']) && is_string($_POST['name']) ? drade_sanitize_text($_POST['name'], 100) : '',
        'email'    => isset($_POST['email']) && is_string($_POST['email']) ? trim($_POST['email']) : '',
        'phone'    => isset($_POST['phone']) && is_string($_POST['phone']) ? drade_sanitize_text($_POST['phone'], 35) : '',
        'purpose'  => isset($_POST['purpose']) && is_string($_POST['purpose']) ? drade_sanitize_text($_POST['purpose'], 120) : '',
        'notes'    => isset($_POST['notes']) && is_string($_POST['notes']) ? drade_sanitize_text($_POST['notes'], 2000) : '',
        'd_type'   => isset($_POST['discount_type']) && is_string($_POST['discount_type']) ? strtolower(trim($_POST['discount_type'])) : 'none',
        'd_value'  => isset($_POST['discount_value']) && is_string($_POST['discount_value']) ? trim($_POST['discount_value']) : '',
        'd_reason' => isset($_POST['discount_reason']) && is_string($_POST['discount_reason']) ? drade_sanitize_text($_POST['discount_reason'], 160) : '',
    ];

    $err = static function (string $message) use ($old): void {
        // Stash the form so the GET re-renders it with the message.
        $_SESSION['create_booking_old']   = $old;
        $_SESSION['create_booking_error'] = $message;
        header('Location: dashboard.php?create=1');
        exit;
    };

    // ---- Venue (must be an active, known space) -----------------------------
    $venue = drade_venue_by_key($old['venue']);
    if ($venue === null || (int) ($venue['active'] ?? 0) !== 1) {
        $err('Please choose a valid space.');
    }

    // ---- Dates: drade_valid_date() also rejects past dates ------------------
    if (!drade_valid_date($old['start_date'])) {
        $err('Please choose a valid start date.');
    }
    $requestedEnd = $old['end_date'] !== '' ? $old['end_date'] : $old['start_date'];
    if (!drade_valid_date($requestedEnd)) {
        $err('Please choose a valid end date.');
    }
    $spanCheck = drade_inclusive_range($old['start_date'], $requestedEnd);
    if ($spanCheck === null) {
        $err('The end date must be on or after the start date.');
    }

    // ---- Package selection (optional): resolve against this venue -----------
    $rateSelection = null;
    if ($old['package'] !== '') {
        $rateSelection = drade_find_bookable_rate((int) $venue['id'], $old['package']);
        if ($rateSelection === null) {
            $err('That package is not available for this space.');
        }
    }

    // ---- Guests / seats -----------------------------------------------------
    $venueKey     = strtolower((string) ($venue['key'] ?? ''));
    $seatBased    = $venueKey === 'workspace';
    $capacityRaw  = isset($venue['capacity']) && $venue['capacity'] !== null ? (int) $venue['capacity'] : 0;
    $seatTotal    = $capacityRaw > 0 ? $capacityRaw : DRADE_DEFAULT_WORKSPACE_SEATS;
    $maxGuests    = $seatBased ? min(500, $seatTotal) : 500;
    if ($old['guests'] < 1 || $old['guests'] > $maxGuests) {
        $err('Number of guests must be between 1 and ' . $maxGuests . '.');
    }

    // ---- Customer details (same rules as api/create-booking.php) -----------
    if (mb_strlen($old['name']) < 2 || mb_strlen($old['name']) > 100) {
        $err('Please enter the customer full name.');
    }
    if ($old['email'] === '' || strlen($old['email']) > 150 || !filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
        $err('Please enter a valid email address.');
    }
    if ($old['phone'] !== '' && (mb_strlen($old['phone']) < 7 || !preg_match('/^[0-9+()\-\s]{7,35}$/', $old['phone']))) {
        $err('Please enter a valid phone number.');
    }

    // ---- Authoritative quote + availability UNDER a venue row lock ---------
    // The lock serialises this create against public checkout for the same
    // venue so the availability check and the insert cannot race. Any early
    // exit MUST roll back.
    $pdo->beginTransaction();

    try {
        $lock = $pdo->prepare('SELECT `id` FROM `venues` WHERE `id` = :id FOR UPDATE');
        $lock->execute([':id' => (int) $venue['id']]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        drade_log_error('create-booking (admin) venue lock failed: ' . $e->getMessage());
        $err('We could not check availability. Please try again.');
    }

    try {
        // The engine re-checks availability for EVERY inclusive date (and the
        // package duration) internally; a package derives the end date.
        $quote = drade_quote(
            $venue,
            $old['start_date'],
            $old['end_date'] !== '' ? $old['end_date'] : null,
            $old['guests'],
            $rateSelection !== null ? (int) $rateSelection['id'] : null,
            DRADE_FULL_DAY_START,
            DRADE_FULL_DAY_END
        );
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        drade_log_error('create-booking (admin) quote failed: ' . $e->getMessage());
        $err('We could not check availability. Please try again.');
    }

    if (empty($quote['ok'])) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $err((string) ($quote['error'] ?? 'That request is not valid.'));
    }

    if (empty($quote['available'])) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $reason = (string) ($quote['reason'] ?? '');
        if ($reason === 'seats') {
            $left = (int) ($quote['seats_min_left'] ?? 0);
            $err('Only ' . max(0, $left) . ' seat(s) remain on one or more of those days. Choose fewer guests or other dates.');
        }
        if ($reason === 'blocked') {
            $conflict = (string) ($quote['conflict_date'] ?? '');
            $err('Those dates are not available (blocked' . ($conflict !== '' ? ' on ' . $conflict : '') . '). Please choose another range.');
        }
        $err('Those dates are not available; please choose another range.');
    }

    // ---- Server-computed snapshots (client cannot influence any of these) --
    $baseKobo      = (int) $quote['total_kobo'];
    $bookingStart  = (string) $quote['start_date'];
    $bookingEnd    = (string) $quote['end_date'];
    $startTime     = (string) $quote['start_time'];
    $endTime       = (string) $quote['end_time'];
    $isPackage     = $quote['package_key'] !== null;
    $packageDays   = $quote['package_days'] !== null ? (int) $quote['package_days'] : null;
    $billingBasis  = in_array($quote['billing_basis'], ['per_seat', 'flat'], true) ? (string) $quote['billing_basis'] : null;
    $packagePrice  = $quote['package_price_kobo'] !== null ? (int) $quote['package_price_kobo'] : null;
    $packageKey    = $quote['package_key'] !== null ? (string) $quote['package_key'] : null;
    $packageLabel  = $quote['package_label'] !== null ? (string) $quote['package_label'] : null;
    $rateIdSave    = $quote['rate_id'] !== null ? (int) $quote['rate_id'] : null;

    if ($baseKobo <= 0) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $err('Pricing for this space is not set yet.');
    }

    // ---- Discount: never stacked on a package ------------------------------
    if ($isPackage && ($old['d_type'] !== 'none' || $old['d_value'] !== '')) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $err('A package already includes its catalogue discount. Remove the manual discount to continue (extra discounts cannot be stacked on a package).');
    }

    $disc = $computeDiscount($isPackage ? 'none' : $old['d_type'], $isPackage ? '' : $old['d_value'], $baseKobo);
    if ($disc['invalid']) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $err('Enter a discount between 0 and 100% or a naira amount.');
    }
    $discountKobo = (int) $disc['discount_kobo'];
    $amountKobo   = (int) $disc['amount_kobo'];
    if ($discountKobo > 0 && $old['d_reason'] === '') {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $err('Please give a reason for the discount.');
    }
    $reason = $discountKobo > 0 ? $old['d_reason'] : '';

    // ---- Insert (retry once on duplicate reference) ------------------------
    $holdHours = max(1, (int) drade_setting('payments_hold_expiry_hours', '24'));
    $sql = 'INSERT INTO `bookings`
            (`reference`, `venue_id`, `booking_date`, `booking_end_date`, `rate_id`,
             `package_key`, `package_label`, `package_days`, `billing_basis`, `package_price_kobo`,
             `start_time`, `end_time`, `guests`,
             `customer_name`, `customer_email`, `customer_phone`, `purpose`, `notes`,
             `amount_kobo`, `discount_kobo`, `discount_reason`, `currency`, `status`,
             `payment_token`, `price_set_at`, `hold_expires_at`)
            VALUES
            (:reference, :venue_id, :booking_date, :booking_end_date, :rate_id,
             :package_key, :package_label, :package_days, :billing_basis, :package_price_kobo,
             :start_time, :end_time, :guests,
             :customer_name, :customer_email, :customer_phone, :purpose, :notes,
             :amount_kobo, :discount_kobo, :discount_reason, :currency, :status,
             :payment_token, NOW(), DATE_ADD(NOW(), INTERVAL :hours HOUR))';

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
            $stmt->bindValue(':booking_date', $bookingStart, PDO::PARAM_STR);
            $stmt->bindValue(':booking_end_date', $bookingEnd, PDO::PARAM_STR);
            $stmt->bindValue(':rate_id', $rateIdSave, $rateIdSave !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $stmt->bindValue(':package_key', $packageKey, $packageKey !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
            $stmt->bindValue(':package_label', $packageLabel, $packageLabel !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
            $stmt->bindValue(':package_days', $packageDays, $packageDays !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $stmt->bindValue(':billing_basis', $billingBasis, $billingBasis !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
            $stmt->bindValue(':package_price_kobo', $packagePrice, $packagePrice !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $stmt->bindValue(':start_time', $startTime, PDO::PARAM_STR);
            $stmt->bindValue(':end_time', $endTime, PDO::PARAM_STR);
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
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            drade_log_error('create-booking (admin) insert failed: ' . $e->getMessage());
            $err('We could not save the booking. Please try again.');
        }
    }

    if (!$inserted || $newId <= 0) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $err('We could not save the booking. Please try again.');
    }

    // Every inclusive date was re-checked by drade_quote() while this
    // transaction held the venue row lock, so committing here cannot admit a
    // range that overlaps another consuming booking or staff block.
    try {
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        drade_log_error('create-booking (admin) commit failed: ' . $e->getMessage());
        $err('We could not save the booking. Please try again.');
    }

    // ---- Audit + activity (fail-safe helpers; never block) ----------------
    drade_audit('booking_status', 'booking', $newId, 'confirmed');
    if ($packageKey !== null) {
        drade_audit(
            'booking_status',
            'booking',
            $newId,
            'package=' . $packageKey . ' days=' . (int) $packageDays
                . ' catalogue=' . drade_money_display((int) $packagePrice)
        );
    }
    if ($discountKobo > 0) {
        $discDetail = 'discount=' . drade_money_display($discountKobo) . ' ' . $reason;
        drade_audit('discount_applied', 'booking', $newId, $discDetail);
    }
    drade_log_activity($newId, $staffId, 'created', $reference);
    drade_log_activity($newId, $staffId, 'status_confirmed');

    $rangeLabel = $bookingStart . ' to ' . $bookingEnd;
    $packageNote = $packageLabel !== null ? ' Package: ' . $packageLabel . '.' : '';
    $_SESSION['flash_success'] = 'Booking ' . $reference . ' created as confirmed for ' . $rangeLabel
        . ' at ' . drade_money_display($amountKobo) . '.' . $packageNote;

    $paymentUrl = '';
    $intro = 'Your booking has been created. No payment is due.';
    if ($amountKobo > 0) {
        $paymentUrl = drade_base_url() . '/pay.php?ref=' . rawurlencode($reference) . '&t=' . rawurlencode($paymentToken);
        $intro = 'Your booking has been created. Please complete payment using the link below within '
            . $holdHours . ($holdHours === 1 ? ' hour.' : ' hours.');
    }
    $rows = drade_booking_mail_rows([
        'reference' => $reference,
        'venue_name' => $venue['name'],
        'venue_key' => $venue['key'],
        'booking_date' => $bookingStart,
        'booking_end_date' => $bookingEnd,
        'start_time' => $startTime,
        'end_time' => $endTime,
        'guests' => $old['guests'],
        'package_label' => $packageLabel,
        'amount_kobo' => $amountKobo,
    ]);
    $textRows = $paymentUrl !== '' ? $rows + ['Payment link' => $paymentUrl] : $rows;
    $sent = drade_send_mail(
        $old['email'],
        'Booking created - ' . $reference,
        drade_email_text('Booking created', $textRows, $intro),
        null,
        drade_email_template('Booking created', $rows, $intro, $paymentUrl)
    );
    if ($sent) {
        $_SESSION['flash_success'] .= ' Customer email sent.';
    } else {
        $_SESSION['flash_error'] = $paymentUrl !== ''
            ? 'The customer email could not be sent. Copy the payment link below to share it.'
            : 'The customer email could not be sent.';
    }
    header('Location: booking.php?id=' . $newId);
    exit;
}

header('Location: dashboard.php?create=1');
exit;
