<?php
/**
 * Drade Consulting - POST api/payment/init.php
 *
 * Staff/admin-triggered: create a Paystack checkout for a confirmed booking.
 * The admin booking screen calls this once availability is confirmed and a
 * price has been set. Returns the Paystack authorization_url for redirect.
 *
 * Requires an authenticated admin session (drade_require_admin_role('admin')).
 */

declare(strict_types=1);

require_once __DIR__ . '/../../inc/bootstrap.php';
require_once __DIR__ . '/../../inc/csrf.php';
require_once __DIR__ . '/../../inc/auth.php';
require_once __DIR__ . '/../../inc/helpers.php';
require_once __DIR__ . '/../../inc/paystack.php';
require_once __DIR__ . '/../../inc/db.php';

drade_require_method('POST');
// Admin role only; file is currently unused but kept gated.
drade_require_admin_role('admin');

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
    drade_json(['ok' => false, 'error' => 'Invalid or expired CSRF token.'], 419);
}

// ---- Input ------------------------------------------------------------------
$reference = isset($input['reference']) ? trim((string) $input['reference']) : '';
if ($reference === '' || !preg_match('/^[A-Za-z0-9._-]{4,80}$/', $reference)) {
    drade_json(['ok' => false, 'error' => 'A valid booking reference is required.'], 422);
}

$pdo = drade_db();
$stmt = $pdo->prepare(
    'SELECT id, reference, status, amount_kobo, currency, customer_email
     FROM bookings WHERE reference = :reference LIMIT 1'
);
$stmt->execute([':reference' => $reference]);
$booking = $stmt->fetch();

if (!$booking) {
    drade_json(['ok' => false, 'error' => 'Booking not found.'], 404);
}

if ((string) $booking['status'] !== 'confirmed') {
    drade_json(['ok' => false, 'error' => 'This booking is not confirmed yet.'], 409);
}

if ((int) $booking['amount_kobo'] <= 0) {
    drade_json(['ok' => false, 'error' => 'Pricing for this space is not set.'], 422);
}

// ---- Create Paystack transaction -------------------------------------------
$result = drade_paystack_init($booking);

if (empty($result['ok']) || empty($result['data']['authorization_url'])) {
    // Log the real Paystack error; show the admin a generic message only.
    drade_log_error('payment init failed: ' . (string) ($result['error'] ?? 'unknown'));
    drade_json(['ok' => false, 'error' => 'Could not start payment. Please try again.'], 502);
}

$authorizationUrl = (string) $result['data']['authorization_url'];

// Record the gateway choice; gateway_ref mirrors our own reference (Paystack
// echoes it back on verify/webhook), so no second identifier is needed.
try {
    $upd = $pdo->prepare(
        'UPDATE bookings
         SET gateway = :gateway, gateway_ref = :gateway_ref
         WHERE id = :id'
    );
    $upd->execute([
        ':gateway'     => 'paystack',
        ':gateway_ref' => $reference,
        ':id'          => (int) $booking['id'],
    ]);
} catch (Throwable $e) {
    drade_log_error('payment init gateway update failed: ' . $e->getMessage());
    // Non-fatal: the payment can still proceed; the webhook will set gateway_ref.
}

drade_json([
    'ok'                => true,
    'authorization_url' => $authorizationUrl,
    'reference'         => $reference,
]);
