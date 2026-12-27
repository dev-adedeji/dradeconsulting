<?php
/**
 * Drade Consulting - POST api/create-booking.php
 *
 * Public checkout endpoint: creates a short payment hold and returns a payment link.
 *
 * Accepts either a legacy single-day request (date/start/end) or a range /
 * package request (start_date/end_date/rate_id). Validation, pricing and the
 * availability gate are all server-authoritative and run UNDER a venue row
 * lock (SELECT ... FOR UPDATE) so a concurrent request cannot slip in between
 * the check and the insert. The client amount, if any, is ignored entirely.
 *
 * Only server-verified payment marks the booking paid (api/payment/webhook.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/mailer.php';
require_once __DIR__ . '/../inc/db.php';

require_once __DIR__ . '/../inc/rate-limit.php';

drade_require_method('POST');

// ---- CSRF -------------------------------------------------------------------
// Accept JSON body or classic form POST. drade_read_json_input() returns [] for
// non-JSON bodies (including form-encoded), so fall back to $_POST.
$input = drade_read_json_input();
if ($input === []) {
    $input = $_POST;
}

$csrf = '';
if (isset($input['csrf']) && is_string($input['csrf'])) {
    $csrf = $input['csrf'];
} elseif (isset($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN'])) {
    $csrf = (string) $_SERVER['HTTP_X_CSRF_TOKEN'];
}
if (!drade_csrf_check($csrf)) {
    drade_json(['ok' => false, 'error' => 'Your session expired. Please reload and try again.'], 419);
}

// ---- Honeypot ---------------------------------------------------------------
$honeypot = isset($input['website']) ? trim((string) $input['website']) : '';
if ($honeypot !== '') {
    // Silently accept: bots get a benign 200 and nothing is stored.
    drade_json(['ok' => true, 'reference' => '', 'message' => 'Thank you.']);
}

// ---- Rate limit (per IP, before any work) -----------------------------------
drade_require_rate_limit('rate-booking', 5, 600);

// ---- Validation -------------------------------------------------------------
$venueKey = isset($input['venue']) ? strtolower(trim((string) $input['venue'])) : '';
$venue    = drade_venue_by_key($venueKey);
if ($venue === null || (int) ($venue['active'] ?? 0) !== 1) {
    drade_json(['ok' => false, 'error' => 'Please choose a valid space.'], 422);
}

// Range inputs (new) fall back to the legacy single-day "date".
$startDate = '';
if (isset($input['start_date']) && is_string($input['start_date'])) {
    $startDate = trim($input['start_date']);
}
if ($startDate === '' && isset($input['date'])) {
    $startDate = trim((string) $input['date']);
}
$endDate = '';
if (isset($input['end_date']) && is_string($input['end_date'])) {
    $endDate = trim($input['end_date']);
}

if (!drade_valid_date($startDate)) {
    drade_json(['ok' => false, 'error' => 'Please choose a valid date.'], 422);
}
if ($endDate !== '' && !drade_valid_date($endDate)) {
    drade_json(['ok' => false, 'error' => 'Please choose a valid end date.'], 422);
}

$rateId = null;
if (isset($input['rate_id']) && (is_string($input['rate_id']) || is_int($input['rate_id']))) {
    $rawRate = trim((string) $input['rate_id']);
    if ($rawRate !== '') {
        $rateId = $rawRate;
    }
}
if ($rateId === null && isset($input['package']) && is_string($input['package']) && trim($input['package']) !== '') {
    $rateId = trim($input['package']);
}

// Legacy slot times; ignored for full-day/packaged bookings.
$start = isset($input['start']) ? trim((string) $input['start']) : '';
$end   = isset($input['end']) ? trim((string) $input['end']) : '';
if ($start !== '' && !drade_valid_time($start)) {
    drade_json(['ok' => false, 'error' => 'Please choose a valid start time.'], 422);
}
if ($end !== '' && !drade_valid_time($end)) {
    drade_json(['ok' => false, 'error' => 'Please choose a valid end time.'], 422);
}
if ($start !== '' && $end !== '' && !drade_time_lt($start, $end)) {
    drade_json(['ok' => false, 'error' => 'The end time must be after the start time.'], 422);
}

// Range sanity before any DB work (fail fast, no lock held).
$requestedEnd = $endDate !== '' ? $endDate : $startDate;
$spanDays     = drade_range_days($startDate, $requestedEnd);
if ($spanDays === null) {
    drade_json(['ok' => false, 'error' => 'The end date must be on or after the start date.'], 422);
}
$venueIsSeatBased = strtolower((string) ($venue['key'] ?? '')) === 'workspace';
$maxDays = DRADE_MAX_RANGE_DAYS;
if ((string) ($venue['key'] ?? '') !== 'workspace' && count($spanDays) > $maxDays) {
    // Enforced again after the package duration is known (below).
    drade_json(['ok' => false, 'error' => 'A booking can span at most ' . $maxDays . ' days.'], 422);
}

$guests = isset($input['guests']) ? (int) $input['guests'] : 0;
$maxGuests = 500;
if ($venueIsSeatBased) {
    $cap = isset($venue['capacity']) && $venue['capacity'] !== null ? (int) $venue['capacity'] : 0;
    $maxGuests = min(500, $cap > 0 ? $cap : DRADE_DEFAULT_WORKSPACE_SEATS);
}
if ($guests < 1 || $guests > $maxGuests) {
    drade_json(['ok' => false, 'error' => 'Number of guests must be between 1 and ' . $maxGuests . '.'], 422);
}

$name = drade_sanitize_text((string) ($input['name'] ?? ''), 100);
if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
    drade_json(['ok' => false, 'error' => 'Please enter your full name.'], 422);
}

$email = trim((string) ($input['email'] ?? ''));
if ($email === '' || strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    drade_json(['ok' => false, 'error' => 'Please enter a valid email address.'], 422);
}

$phone = drade_sanitize_text((string) ($input['phone'] ?? ''), 35);
if ($phone !== '' && (mb_strlen($phone) < 7 || !preg_match('/^[0-9+()\-\s]{7,35}$/', $phone))) {
    drade_json(['ok' => false, 'error' => 'Please enter a valid phone number.'], 422);
}

$consent = $input['consent'] ?? null;
$consentOk = ($consent === true || $consent === 1 || $consent === '1' || $consent === 'true' || $consent === 'on');
if (!$consentOk) {
    drade_json(['ok' => false, 'error' => 'Please accept the privacy terms to continue.'], 422);
}

$purpose = drade_sanitize_text((string) ($input['purpose'] ?? ''), 120);
$notes   = drade_sanitize_text((string) ($input['notes'] ?? ''), 2000);

// ---- Authoritative quote + availability UNDER a venue row lock --------------
// The lock serialises every public booking/quote for this venue so the
// availability check and the insert cannot race. Any early exit MUST roll back.
$pdo = drade_db();
$pdo->beginTransaction();

$lock = $pdo->prepare('SELECT id FROM venues WHERE id = :id FOR UPDATE');
$lock->execute([':id' => (int) $venue['id']]);

try {
    $quote = drade_quote(
        $venue,
        $startDate,
        $endDate !== '' ? $endDate : null,
        $guests,
        $rateId,
        $start !== '' ? $start . ':00' : DRADE_FULL_DAY_START,
        $end !== '' ? $end . ':00' : DRADE_FULL_DAY_END
    );
} catch (Throwable $e) {
    $pdo->rollBack();
    drade_log_error('create-booking quote failed: ' . $e->getMessage());
    drade_json(['ok' => false, 'error' => 'We could not check availability. Please try again.'], 503);
}

if (empty($quote['ok'])) {
    $pdo->rollBack();
    $code   = (string) ($quote['code'] ?? 'error');
    $status = ($code === 'unavailable') ? 503 : 422;
    drade_json(['ok' => false, 'error' => (string) ($quote['error'] ?? 'That request is not valid.')], $status);
}

if (empty($quote['available'])) {
    $pdo->rollBack();
    $reason = (string) ($quote['reason'] ?? '');
    if ($reason === 'seats') {
        $left = (int) ($quote['seats_min_left'] ?? 0);
        drade_json(['ok' => false, 'error' => 'Only ' . max(0, $left) . ' seat(s) remain on one or more of those days.'], 409);
    }
    drade_json(['ok' => false, 'error' => 'Those dates are not available; please choose another range.'], 409);
}

// Server-computed snapshots (client cannot influence any of these).
$amountKobo      = (int) $quote['total_kobo'];
$bookingStart    = (string) $quote['start_date'];
$bookingEnd      = (string) $quote['end_date'];
$packageDays     = $quote['package_days'] !== null ? (int) $quote['package_days'] : null;
$billingBasis    = in_array($quote['billing_basis'], ['per_seat', 'flat'], true)
    ? (string) $quote['billing_basis']
    : null;
$packagePrice    = $quote['package_price_kobo'] !== null ? (int) $quote['package_price_kobo'] : null;
$packageKey      = $quote['package_key'] !== null ? (string) $quote['package_key'] : null;
$packageLabel    = $quote['package_label'] !== null ? (string) $quote['package_label'] : null;
$rateIdSave      = $quote['rate_id'] !== null ? (int) $quote['rate_id'] : null;
$startTime       = (string) $quote['start_time'];
$endTime         = (string) $quote['end_time'];

if ($amountKobo <= 0) {
    $pdo->rollBack();
    drade_json(['ok' => false, 'error' => 'Pricing for this space is not set yet.'], 422);
}

// ---- Insert (retry once on duplicate reference) -----------------------------
$sql = 'INSERT INTO bookings
        (reference, venue_id, booking_date, booking_end_date, rate_id,
         package_key, package_label, package_days, billing_basis, package_price_kobo,
         start_time, end_time, guests,
         customer_name, customer_email, customer_phone, purpose, notes,
         amount_kobo, currency, status, payment_token)
        VALUES
        (:reference, :venue_id, :booking_date, :booking_end_date, :rate_id,
         :package_key, :package_label, :package_days, :billing_basis, :package_price_kobo,
         :start_time, :end_time, :guests,
         :customer_name, :customer_email, :customer_phone, :purpose, :notes,
         :amount_kobo, :currency, :status, :payment_token)';

$reference    = '';
$paymentToken = '';
$inserted     = false;

for ($attempt = 0; $attempt < 2; $attempt++) {
    $reference = drade_ref();
    // Fresh unguessable token gates the public pay/thank-you links (not the API).
    $paymentToken = drade_payment_token();
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':reference'          => $reference,
            ':venue_id'           => (int) $venue['id'],
            ':booking_date'       => $bookingStart,
            ':booking_end_date'   => $bookingEnd,
            ':rate_id'            => $rateIdSave,
            ':package_key'        => $packageKey,
            ':package_label'      => $packageLabel,
            ':package_days'       => $packageDays,
            ':billing_basis'      => $billingBasis,
            ':package_price_kobo' => $packagePrice,
            ':start_time'         => $startTime,
            ':end_time'           => $endTime,
            ':guests'             => $guests,
            ':customer_name'      => $name,
            ':customer_email'     => $email,
            ':customer_phone'     => $phone !== '' ? $phone : null,
            ':purpose'            => $purpose !== '' ? $purpose : null,
            ':notes'              => $notes !== '' ? $notes : null,
            ':amount_kobo'        => $amountKobo,
            ':currency'           => 'NGN',
            ':status'             => 'confirmed',
            ':payment_token'      => $paymentToken,
        ]);
        $inserted = true;
        break;
    } catch (PDOException $e) {
        // 23000 = integrity constraint violation (duplicate reference). Retry once.
        if ($attempt === 0 && ($e->getCode() === '23000' || $e->getCode() === 23000)) {
            continue;
        }
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        drade_log_error('create-booking insert failed: ' . $e->getMessage());
        drade_json(['ok' => false, 'error' => 'We could not save your request. Please try again.'], 500);
    }
}

if (!$inserted) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    drade_json(['ok' => false, 'error' => 'We could not save your request. Please try again.'], 500);
}

// Unpaid checkout holds expire after fifteen minutes.
$hold = $pdo->prepare('UPDATE bookings SET hold_expires_at = DATE_ADD(NOW(), INTERVAL 15 MINUTE), price_set_at = NOW() WHERE reference = :ref');
$hold->execute([':ref' => $reference]);
$pdo->commit();
$paymentUrl = rtrim(drade_base_url(), '/') . '/pay.php?ref=' . rawurlencode($reference) . '&t=' . rawurlencode($paymentToken);

// ---- Notifications (guarded; failures must not fail the request) ------------
$venueName = (string) $venue['name'];
$dateLabel = $bookingStart === $bookingEnd ? $bookingStart : ($bookingStart . ' to ' . $bookingEnd);
$timeLabel = $startTime . ' - ' . $endTime;

$staffTo = (string) drade_setting('notify_email', drade_setting('booking_email', ''));
if ($staffTo !== '') {
    try {
        $rows = [
            'Reference' => $reference,
            'Space'     => $venueName,
            'Date'      => $dateLabel,
            'Time'      => $timeLabel,
            'Guests'    => (string) $guests,
            'Package'   => $packageLabel !== null ? $packageLabel : '-',
            'Amount'    => drade_money($amountKobo),
            'Name'      => $name,
            'Email'     => $email,
            'Phone'     => $phone !== '' ? $phone : '-',
            'Purpose'   => $purpose !== '' ? $purpose : '-',
            'Notes'     => $notes !== '' ? $notes : '-',
        ];
        $html = drade_email_template('New booking request', $rows, 'A customer has started checkout. Payment is pending with a fifteen-minute hold.');
        $text = drade_email_text('New booking request', $rows, 'A customer has started checkout. Payment is pending with a fifteen-minute hold.');
        drade_send_mail($staffTo, 'New booking request ' . $reference, $text, $email, $html);
    } catch (Throwable $e) {
        drade_log_error('create-booking staff email failed: ' . $e->getMessage());
    }
}

try {
    $rows = [
        'Reference' => $reference,
        'Space'     => $venueName,
        'Date'      => $dateLabel,
        'Time'      => $timeLabel,
        'Guests'    => (string) $guests,
        'Amount'    => drade_money($amountKobo),
    ];
    $intro = 'Your booking is awaiting payment. Complete payment within fifteen minutes to secure your space. Continue securely: ' . $paymentUrl . '';
    $html  = drade_email_template('We received your request', $rows, $intro);
    $text  = drade_email_text('We received your request', $rows, $intro);
    drade_send_mail($email, 'We received your booking request', $text, null, $html);
} catch (Throwable $e) {
    drade_log_error('create-booking customer email failed: ' . $e->getMessage());
}

drade_json([
    'ok'          => true,
    'reference'   => $reference,
    'payment_url' => $paymentUrl,
    'amount_kobo' => $amountKobo,
    'currency'    => 'NGN',
    'start_date'  => $bookingStart,
    'end_date'    => $bookingEnd,
    'days'        => (int) $quote['days'],
    'rate_id'     => $rateIdSave,
    'package_key' => $packageKey,
    'message'     => 'Continue to payment to complete your booking.',
]);
