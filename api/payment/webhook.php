<?php
/**
 * Drade Consulting - POST api/payment/webhook.php
 *
 * Paystack webhook receiver. Authoritative confirmation path:
 *   1. Read the RAW body first (before any parsing) and verify the
 *      x-paystack-signature HMAC-SHA512.
 *   2. Verify the transaction server-side and match amount, currency and reference.
 *   3. Record the event and paid state in one transaction.
 *
 * Returns 200 for handled events and 503 for retryable processing failures.
 * Never trusts the webhook payload alone.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../inc/bootstrap.php';
require_once __DIR__ . '/../../inc/helpers.php';
require_once __DIR__ . '/../../inc/paystack.php';
require_once __DIR__ . '/../../inc/mailer.php';
require_once __DIR__ . '/../../inc/db.php';

// ---- Raw body + signature ---------------------------------------------------
$rawBody   = file_get_contents('php://input');
if (!is_string($rawBody)) {
    $rawBody = '';
}

$signature = null;
if (isset($_SERVER['HTTP_X_PAYSTACK_SIGNATURE']) && is_string($_SERVER['HTTP_X_PAYSTACK_SIGNATURE'])) {
    $signature = (string) $_SERVER['HTTP_X_PAYSTACK_SIGNATURE'];
}

if (!drade_paystack_webhook_valid($rawBody, $signature)) {
    http_response_code(401);
    echo 'Invalid signature';
    exit;
}

$event = json_decode($rawBody, true);
if (!is_array($event)) {
    // Verified but unparseable: acknowledge so Paystack stops retrying.
    http_response_code(200);
    echo 'ok';
    exit;
}

$gateway = 'paystack';
$eventId = (string) ($event['data']['id'] ?? ($event['id'] ?? ''));
if ($eventId === '') {
    // Fall back to a hash so the idempotency row still has a stable key.
    $eventId = hash('sha256', $rawBody);
}

$payloadSha = hash('sha256', $rawBody);

// ---- Handle event -----------------------------------------------------------
$eventType = (string) ($event['event'] ?? '');
$reference = (string) ($event['data']['reference'] ?? '');

if ($eventType !== 'charge.success' || $reference === '') {
    http_response_code(200);
    echo 'ok';
    exit;
}

try {
    // Server-side verification: never trust the webhook payload amount/status.
    $verify = drade_paystack_verify($reference);
    if (empty($verify['ok']) || empty($verify['data'])) {
        drade_log_error('webhook verify failed for ' . $reference . ': ' . (string) ($verify['error'] ?? 'no data'));
        http_response_code(503);
        echo 'Verification temporarily unavailable';
        exit;
    }

    $data = $verify['data'];
    $status   = (string) ($data['status'] ?? '');
    $amount   = (int) ($data['amount'] ?? 0);
    $currency = strtoupper((string) ($data['currency'] ?? ''));
    $vRef     = (string) ($data['reference'] ?? '');

    // Currency is compared inside the shared paid helper so a non-NGN charge is
    // recorded as an audited reconciliation event (never silently dropped).
    if ($status !== 'success' || $vRef !== $reference) {
        drade_log_error('webhook verify mismatch for ' . $reference);
        http_response_code(200);
        echo 'ok';
        exit;
    }

    // Shared, locked paid transition. Both the webhook and pay-return call this
    // so the protections cannot diverge: booking+venue FOR UPDATE, verified
    // amount/currency, range re-check, pre-paid state guard, guarded UPDATE.
    $result  = drade_mark_booking_paid($reference, [
        'amount'    => $amount,
        'currency'  => $currency,
        'reference' => $vRef,
    ], $gateway);
    $outcome = (string) ($result['outcome'] ?? 'error');
    $booking = is_array($result['booking'] ?? null) ? $result['booking'] : null;

    if ($outcome === 'mismatch') {
        // Audited + staff-notified by the helper; booking NOT marked paid.
        // Non-2xx so Paystack retries (amount/currency could be corrected).
        http_response_code(503);
        echo 'Payment requires reconciliation';
        exit;
    }

    if ($outcome === 'not_found') {
        drade_log_error('webhook booking not found: ' . $reference);
        http_response_code(200);
        echo 'ok';
        exit;
    }

    if ($outcome === 'conflict' || $outcome === 'invalid_state') {
        // Already audited + staff-notified by the helper. Terminal for this
        // delivery: a conflicting range or a cancelled/refunded/declined row
        // will never become payable on a retry.
        http_response_code(200);
        echo 'ok';
        exit;
    }

    if ($outcome === 'error') {
        http_response_code(503);
        echo 'Payment processing temporarily unavailable';
        exit;
    }

    // 'paid' (flipped now) or 'already_paid' (idempotent replay).
    $pdo = drade_db();
    try {
        $eventInsert = $pdo->prepare(
            'INSERT IGNORE INTO webhook_events (gateway, event_id, payload_sha256) VALUES (:gateway, :event_id, :payload)'
        );
        $eventInsert->execute([':gateway' => $gateway, ':event_id' => $eventId, ':payload' => $payloadSha]);
    } catch (Throwable $e) {
        drade_log_error('webhook event record failed: ' . $e->getMessage());
    }

    if ($outcome === 'paid' && $booking !== null) {
        // Payment resolves the hold: record the verified flip for the audit trail.
        drade_audit('payment_verified', 'booking', (int) $booking['id'], $reference);

        // Log the paid flip and raise an admin notification; both fail safe.
        drade_log_activity((int) $booking['id'], null, 'paid', drade_money_display($amount) . ' · ' . $reference);
        drade_notify('booking_paid', 'Payment received', $reference, (int) $booking['id']);

        // Confirmation email (guarded; must not break the webhook).
        try {
            $rangeEnd = isset($booking['booking_end_date']) && $booking['booking_end_date'] !== null && $booking['booking_end_date'] !== ''
                ? (string) $booking['booking_end_date']
                : (string) $booking['booking_date'];
            $to = (string) ($booking['customer_email'] ?? '');
            if ($to !== '') {
                $dateLabel = ((string) $booking['booking_date'] === $rangeEnd)
                    ? (string) $booking['booking_date']
                    : ((string) $booking['booking_date'] . ' to ' . $rangeEnd);
                $rows = [
                    'Reference' => $reference,
                    'Date'      => $dateLabel,
                    'Time'      => (string) $booking['start_time'] . ' - ' . (string) $booking['end_time'],
                    'Amount'    => drade_money((int) $booking['amount_kobo']),
                ];
                $intro = 'We have received your payment. Your booking is confirmed.';
                $html  = drade_email_template('Payment received', $rows, $intro);
                $text  = drade_email_text('Payment received', $rows, $intro);
                drade_send_mail($to, 'Payment received - ' . $reference, $text, null, $html);
            }
        } catch (Throwable $e) {
            drade_log_error('webhook confirmation email failed: ' . $e->getMessage());
        }
    }
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    drade_log_error('webhook processing error: ' . $e->getMessage());
    http_response_code(503);
    echo 'Payment processing temporarily unavailable';
    exit;
}

http_response_code(200);
echo 'ok';
