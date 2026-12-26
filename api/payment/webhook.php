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

    if ($status !== 'success' || $vRef !== $reference || $currency !== 'NGN') {
        drade_log_error('webhook verify mismatch for ' . $reference);
        http_response_code(200);
        echo 'ok';
        exit;
    }

    $pdo = drade_db();
    $pdo->beginTransaction();
    $stmt = $pdo->prepare(
        'SELECT id, reference, status, amount_kobo, currency, customer_email,
                customer_name, venue_id, booking_date, start_time, end_time,
                guests, payment_verified_at
         FROM bookings WHERE reference = :reference LIMIT 1 FOR UPDATE'
    );
    $stmt->execute([':reference' => $reference]);
    $booking = $stmt->fetch();

    if (!$booking) {
        $pdo->rollBack();
        drade_log_error('webhook booking not found: ' . $reference);
        http_response_code(200);
        echo 'ok';
        exit;
    }

    // Amount must match exactly (both are integer kobo).
    if ($amount !== (int) $booking['amount_kobo'] || strtoupper((string) $booking['currency']) !== 'NGN') {
        $pdo->rollBack();
        drade_log_error('webhook amount/currency mismatch for ' . $reference);
        http_response_code(200);
        echo 'ok';
        exit;
    }

    // Re-check the day excluding this booking: a second payment for the same
    // hall day (or seats a workspace no longer has) must not auto-flip to paid.
    $conflict = drade_day_consuming_conflict(
        (int) $booking['venue_id'],
        (string) $booking['booking_date'],
        (int) $booking['guests'],
        $reference
    );
    if ($conflict !== []) {
        $pdo->rollBack();
        $detail = isset($conflict['error'])
            ? 'day-state check failed: ' . $conflict['error']
            : 'day conflict: ' . (string) ($conflict['reference'] ?? 'seats');
        drade_log_error('webhook paid-flip blocked for ' . $reference . ' (' . $detail . ')');
        // Leave confirmed + hold intact; flag for manual action via the audit row.
        drade_audit('payment_verified', 'booking', (int) $booking['id'], 'NOT flipped: ' . $detail);
        http_response_code(200);
        echo 'ok';
        exit;
    }

    $eventInsert = $pdo->prepare(
        'INSERT IGNORE INTO webhook_events (gateway, event_id, payload_sha256) VALUES (:gateway, :event_id, :payload)'
    );
    $eventInsert->execute([':gateway' => $gateway, ':event_id' => $eventId, ':payload' => $payloadSha]);
    if ($eventInsert->rowCount() === 0) {
        $pdo->rollBack();
        http_response_code(200);
        echo 'ok';
        exit;
    }

    if ((string) $booking['status'] !== 'paid' || $booking['payment_verified_at'] === null) {
        $upd = $pdo->prepare(
            'UPDATE bookings
             SET status = :status,
                 gateway = :gateway,
                 gateway_ref = :gateway_ref,
                 payment_verified_at = NOW(),
                 hold_expires_at = NULL
             WHERE id = :id'
        );
        $upd->execute([
            ':status'      => 'paid',
            ':gateway'     => $gateway,
            ':gateway_ref' => $reference,
            ':id'          => (int) $booking['id'],
        ]);
        $pdo->commit();

        // Payment resolves the hold: record the verified flip for the audit trail.
        drade_audit('payment_verified', 'booking', (int) $booking['id'], $reference);

        // Log the paid flip and raise an admin notification; both fail safe.
        drade_log_activity((int) $booking['id'], null, 'paid', drade_money_display($amount) . ' · ' . $reference);
        drade_notify('booking_paid', 'Payment received', $reference, (int) $booking['id']);

        // Confirmation email (guarded; must not break the webhook).
        try {
            $to = (string) ($booking['customer_email'] ?? '');
            if ($to !== '') {
                $rows = [
                    'Reference' => $reference,
                    'Date'      => (string) $booking['booking_date'],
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
    } else {
        $pdo->commit();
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
