<?php
/**
 * Drade Consulting - POST api/create-booking.php
 *
 * Public checkout endpoint: creates a short payment hold and returns a payment link.
 * Validates input, checks day availability, inserts a status='confirmed' booking
 * stamped with the venue's fixed price, and notifies staff + acknowledges the
 * customer. Only server-verified payment marks the booking paid.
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
if ($venue === null) {
    drade_json(['ok' => false, 'error' => 'Please choose a valid space.'], 422);
}

$date = isset($input['date']) ? trim((string) $input['date']) : '';
// drade_valid_date() also rejects past dates.
if (!drade_valid_date($date)) {
    drade_json(['ok' => false, 'error' => 'Please choose a valid date.'], 422);
}

$start = isset($input['start']) ? trim((string) $input['start']) : '';
$end   = isset($input['end']) ? trim((string) $input['end']) : '';
if (!drade_valid_time($start)) {
    drade_json(['ok' => false, 'error' => 'Please choose a valid start time.'], 422);
}
if (!drade_valid_time($end)) {
    drade_json(['ok' => false, 'error' => 'Please choose a valid end time.'], 422);
}
if (!drade_time_lt($start, $end)) {
    drade_json(['ok' => false, 'error' => 'The end time must be after the start time.'], 422);
}

$guests = isset($input['guests']) ? (int) $input['guests'] : 0;
if ($guests < 1 || $guests > 500) {
    drade_json(['ok' => false, 'error' => 'Number of guests must be between 1 and 500.'], 422);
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

// Price comes from the venue's fixed rate, not from staff per booking.
$amountKobo = drade_venue_amount_kobo($venue, $guests);
if ($amountKobo <= 0) {
    drade_json(['ok' => false, 'error' => 'Pricing for this space is not set yet.'], 422);
}

// Serialize public availability checks and checkout holds per venue.
$pdo = drade_db();
$pdo->beginTransaction();
$lock = $pdo->prepare('SELECT id FROM venues WHERE id = :id FOR UPDATE');
$lock->execute([':id' => (int) $venue['id']]);

// ---- Conflict checks --------------------------------------------------------
$day = drade_venue_day_state((int) $venue['id'], $date);
if ($day['state'] === 'blocked') {
    drade_json(['ok' => false, 'error' => 'That date is not available; please choose another.'], 409);
}
if (in_array($day['state'], ['booked', 'held'], true)) {
    drade_json(['ok' => false, 'error' => 'That date is not available; please choose another.'], 409);
}
// Seat-based capacity:
if ($day['seats_total'] !== null) {
    if ($guests > ($day['seats_left'] ?? 0)) {
        drade_json(['ok' => false, 'error' => 'Only ' . max(0, (int) $day['seats_left']) . ' seat(s) left on that day.'], 409);
    }
} elseif ($venue['capacity'] !== null && $guests > (int) $venue['capacity']) {
    // Defensive headcount limit for a non-seat venue.
    drade_json(['ok' => false, 'error' => 'That exceeds the capacity for this space.'], 409);
}
// Whole-day blocks are covered above; only partial-day blocks checked here.
$partialBlock = drade_blocked_slot((int) $venue['id'], $date, $start, $end);
if ($partialBlock !== null && ($partialBlock['start_time'] !== null && $partialBlock['end_time'] !== null)) {
    drade_json(['ok' => false, 'error' => 'That time is not available; please choose another.'], 409);
}

// ---- Insert (retry once on duplicate reference) -----------------------------
$pdo = drade_db();
$sql = 'INSERT INTO bookings
        (reference, venue_id, booking_date, start_time, end_time, guests,
         customer_name, customer_email, customer_phone, purpose, notes,
         amount_kobo, currency, status, payment_token)
        VALUES
        (:reference, :venue_id, :booking_date, :start_time, :end_time, :guests,
         :customer_name, :customer_email, :customer_phone, :purpose, :notes,
         :amount_kobo, :currency, :status, :payment_token)';

$reference = '';
$inserted  = false;

for ($attempt = 0; $attempt < 2; $attempt++) {
    $reference = drade_ref();
    // Fresh unguessable token gates the public pay/thank-you links (not the API).
    $paymentToken = drade_payment_token();
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':reference'      => $reference,
            ':venue_id'       => (int) $venue['id'],
            ':booking_date'   => $date,
            ':start_time'     => $start,
            ':end_time'       => $end,
            ':guests'         => $guests,
            ':customer_name'  => $name,
            ':customer_email' => $email,
            ':customer_phone' => $phone !== '' ? $phone : null,
            ':purpose'        => $purpose !== '' ? $purpose : null,
            ':notes'          => $notes !== '' ? $notes : null,
            ':amount_kobo'    => $amountKobo,
            ':currency'       => 'NGN',
            ':status'         => 'confirmed',
            ':payment_token'  => $paymentToken,
        ]);
        $inserted = true;
        break;
    } catch (PDOException $e) {
        // 23000 = integrity constraint violation (duplicate reference). Retry once.
        if ($attempt === 0 && ($e->getCode() === '23000' || $e->getCode() === 23000)) {
            continue;
        }
        drade_log_error('create-booking insert failed: ' . $e->getMessage());
        drade_json(['ok' => false, 'error' => 'We could not save your request. Please try again.'], 500);
    }
}

if (!$inserted) {
    drade_json(['ok' => false, 'error' => 'We could not save your request. Please try again.'], 500);
}

// Unpaid checkout holds expire after fifteen minutes.
$hold = $pdo->prepare('UPDATE bookings SET hold_expires_at = DATE_ADD(NOW(), INTERVAL 15 MINUTE), price_set_at = NOW() WHERE reference = :ref');
$hold->execute([':ref' => $reference]);
$pdo->commit();
$paymentUrl = rtrim(drade_base_url(), '/') . '/pay.php?ref=' . rawurlencode($reference) . '&t=' . rawurlencode($paymentToken);

// ---- Notifications (guarded; failures must not fail the request) ------------
$venueName = (string) $venue['name'];
$dateLabel  = $date;
$timeLabel  = $start . ' - ' . $end;

$staffTo = (string) drade_setting('notify_email', drade_setting('booking_email', ''));
if ($staffTo !== '') {
    try {
        $rows = [
            'Reference' => $reference,
            'Space'     => $venueName,
            'Date'      => $dateLabel,
            'Time'      => $timeLabel,
            'Guests'    => (string) $guests,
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
    ];
    $intro = 'Your booking is awaiting payment. Complete payment within fifteen minutes to secure your space. Continue securely: ' . $paymentUrl . '';
    $html  = drade_email_template('We received your request', $rows, $intro);
    $text  = drade_email_text('We received your request', $rows, $intro);
    drade_send_mail($email, 'We received your booking request', $text, null, $html);
} catch (Throwable $e) {
    drade_log_error('create-booking customer email failed: ' . $e->getMessage());
}

drade_json([
    'ok'        => true,
    'reference' => $reference,
    'payment_url' => $paymentUrl,
    'message' => 'Continue to payment to complete your booking.',
]);
