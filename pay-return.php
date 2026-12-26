<?php
/**
 * Drade Consulting - pay-return.php
 *
 * Customer returns here from Paystack checkout. We verify the transaction
 * server-side (never trusting the redirect), mark the booking paid if valid,
 * and render a branded result page. On failure we show a friendly "not
 * completed" page with a retry link. No internals are ever exposed.
 *
 * Idempotent: if the booking is already paid (webhook may have beaten us),
 * we skip re-processing and just show the confirmation.
 */

declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/helpers.php';
require_once __DIR__ . '/inc/paystack.php';
require_once __DIR__ . '/inc/mailer.php';
require_once __DIR__ . '/inc/db.php';

$reference = '';
if (isset($_GET['reference']) && is_string($_GET['reference'])) {
    $reference = trim((string) $_GET['reference']);
} elseif (isset($_GET['trxref']) && is_string($_GET['trxref'])) {
    $reference = trim((string) $_GET['trxref']);
}

// Optional token: the gateway return only carries the reference, so keep
// resolving by reference, but enforce the token when the link supplies one.
$token = '';
if (isset($_GET['t']) && is_string($_GET['t'])) {
    $token = trim((string) $_GET['t']);
} elseif (isset($_GET['token']) && is_string($_GET['token'])) {
    $token = trim((string) $_GET['token']);
}

$success     = false;
$booking     = null;
$amountLabel = '';
$dateTime    = '';
$venueName   = '';
$showRetry   = false;
// Summary data is only shown when the caller proved the token (anti-enumeration).
$showSummary = false;

if ($reference !== '' && preg_match('/^[A-Za-z0-9._-]{4,80}$/', $reference)) {
    try {
        $pdo  = drade_db();
        // Reference-only for the gateway return; add the token when present.
        $useToken = $token !== '' && preg_match('/^[A-Fa-f0-9]{16,64}$/', $token) === 1;
        $sql = 'SELECT b.*, v.name AS venue_name
             FROM bookings b
             JOIN venues v ON v.id = b.venue_id
             WHERE b.reference = :reference';
        if ($useToken) {
            $sql .= ' AND b.payment_token = :token';
        }
        $stmt = $pdo->prepare($sql . ' LIMIT 1');
        $params = [':reference' => $reference];
        if ($useToken) {
            $params[':token'] = $token;
        }
        $stmt->execute($params);
        $booking = $stmt->fetch();

        if ($booking) {
            $venueName = (string) ($booking['venue_name'] ?? '');
            $dateTime  = (string) $booking['booking_date'] . ' at ' . (string) $booking['start_time']
                       . ' - ' . (string) $booking['end_time'];
            $amountLabel = drade_money((int) $booking['amount_kobo']);
            // Only reveal booking details when the caller presented a valid token.
            $showSummary = $useToken;

            if ((string) $booking['status'] === 'paid' && $booking['payment_verified_at'] !== null) {
                // Already processed (likely by the webhook).
                $success = true;
            } else {
                $verify = drade_paystack_verify($reference);
                if (!empty($verify['ok']) && !empty($verify['data'])) {
                    $data     = $verify['data'];
                    $status   = (string) ($data['status'] ?? '');
                    $amount   = (int) ($data['amount'] ?? 0);
                    $currency = strtoupper((string) ($data['currency'] ?? ''));
                    $vRef     = (string) ($data['reference'] ?? '');

                    if ($status === 'success'
                        && $vRef === $reference
                        && $currency === 'NGN'
                        && $amount === (int) $booking['amount_kobo']
                    ) {
                        // Re-check the day excluding this booking; a second payment
                        // for the same day must not auto-flip to paid.
                        $conflict = drade_day_consuming_conflict(
                            (int) $booking['venue_id'],
                            (string) $booking['booking_date'],
                            (int) $booking['guests'],
                            $reference
                        );
                        if ($conflict !== []) {
                            $detail = isset($conflict['error'])
                                ? 'day-state check failed: ' . $conflict['error']
                                : 'day conflict: ' . (string) ($conflict['reference'] ?? 'seats');
                            drade_log_error('pay-return paid-flip blocked for ' . $reference . ' (' . $detail . ')');
                            // Leave confirmed + hold intact; flag for manual action.
                            drade_audit('payment_verified', 'booking', (int) $booking['id'], 'NOT flipped: ' . $detail);
                            $showRetry = true;
                        } else {
                        $upd = $pdo->prepare(
                            'UPDATE bookings
                             SET status = :status,
                                 gateway = :gateway,
                                 gateway_ref = :gateway_ref,
                                 payment_verified_at = NOW(),
                                 hold_expires_at = NULL
                             WHERE id = :id AND status <> :paid'
                        );
                        $upd->execute([
                            ':status'      => 'paid',
                            ':gateway'     => 'paystack',
                            ':gateway_ref' => $reference,
                            ':id'          => (int) $booking['id'],
                            ':paid'        => 'paid',
                        ]);

                        // Mirror the webhook: payment resolves the hold; record audit.
                        drade_audit('payment_verified', 'booking', (int) $booking['id'], $reference);

                        // Mirror webhook activity + admin notice; must not break page.
                        try {
                            drade_log_activity((int) $booking['id'], null, 'paid', $amountLabel . ' - ' . $reference);
                            drade_notify('booking_paid', 'Payment received', $reference, (int) $booking['id']);
                        } catch (Throwable $e) {
                            drade_log_error('pay-return activity/notify failed: ' . $e->getMessage());
                        }

                        try {
                            $to = (string) ($booking['customer_email'] ?? '');
                            if ($to !== '') {
                                $rows = [
                                    'Reference' => $reference,
                                    'Venue'     => $venueName,
                                    'Date'      => (string) $booking['booking_date'],
                                    'Time'      => (string) $booking['start_time'] . ' - ' . (string) $booking['end_time'],
                                    'Amount'    => $amountLabel,
                                ];
                                $intro = 'We have received your payment. Your booking is confirmed.';
                                $html  = drade_email_template('Payment received', $rows, $intro);
                                $text  = drade_email_text('Payment received', $rows, $intro);
                                drade_send_mail($to, 'Payment received - ' . $reference, $text, null, $html);
                            }
                        } catch (Throwable $e) {
                            drade_log_error('pay-return confirmation email failed: ' . $e->getMessage());
                        }

                        $success = true;
                        } // end conflict-free paid flip
                    } else {
                        $showRetry = true;
                    }
                } else {
                    $showRetry = true;
                }
            }
        }
    } catch (Throwable $e) {
        drade_log_error('pay-return error: ' . $e->getMessage());
        $showRetry = true;
    }
} else {
    $showRetry = true;
}

$whatsappLink = '';
$waEnabled = (string) drade_setting('whatsapp_enabled', '0') === '1';
$waNumber  = preg_replace('/[^0-9]/', '', (string) drade_setting('whatsapp_number', ''));
if ($waEnabled && $waNumber !== '') {
    $waText = rawurlencode('Hello Drade Consulting, I have a question about my booking ' . $reference . '.');
    $whatsappLink = 'https://wa.me/' . $waNumber . '?text=' . $waText;
}

$retryLink = 'pay.php?ref=' . rawurlencode($reference);
if ($token !== '' && preg_match('/^[A-Fa-f0-9]{16,64}$/', $token) === 1) {
    // Carry the token so the retry link isn't the generic invalid page.
    $retryLink .= '&t=' . rawurlencode($token);
}

$heading = $success ? 'Payment confirmed' : 'Payment not completed';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#080a0c" />
<title><?= drade_h($heading) ?> &mdash; Drade Consulting</title>
<!-- Perf: cache-bust after booking UI refresh -->
<link rel="stylesheet" href="assets/site.css?v=17" />
  <link rel="stylesheet" href="assets/modern.css?v=42" />
  <script src="assets/modern.js?v=2" defer></script>
</head>
<body class="transaction-page">
<main class="section return-panel">
  <div class="container" style="width:100%;">
    <p class="eyebrow"><i></i> Drade Consulting</p>
    <h1 style="font-size:clamp(30px,5vw,46px);margin:18px 0 20px;">
      <?= drade_h($heading) ?>
    </h1>
    <p class="pay-status <?= $success ? 'paid' : 'unavailable' ?>"><i aria-hidden="true"><?= $success ? '&#10003;' : '&#9888;' ?></i><?= $success ? 'Paid' : 'Not completed' ?></p>

    <?php if ($success): ?>
      <p style="color:var(--muted);line-height:1.8;margin:0;">
        Thank you. Your payment has been received and your booking is confirmed.
        A confirmation email is on its way.
      </p>
      <!-- Summary card only when the caller proved the token (no PII by ref alone) -->
      <?php if ($showSummary): ?>
      <div class="pay-panel">
        <div class="pay-row"><span>Reference</span><strong><?= drade_h($reference) ?></strong></div>
        <?php if ($venueName !== ''): ?>
        <div class="pay-row"><span>Space</span><strong><?= drade_h($venueName) ?></strong></div>
        <?php endif; ?>
        <?php if ($dateTime !== ''): ?>
        <div class="pay-row"><span>When</span><strong><?= drade_h($dateTime) ?></strong></div>
        <?php endif; ?>
        <?php if ($amountLabel !== ''): ?>
        <div class="pay-row pay-amount"><span>Amount</span><strong><?= drade_h($amountLabel) ?></strong></div>
        <?php endif; ?>
      </div>
      <?php endif; ?>
      <div class="pay-actions">
        <?php if ($whatsappLink !== ''): ?>
          <a class="button button-gold" href="<?= drade_h($whatsappLink) ?>" rel="noopener" target="_blank">Chat with us on WhatsApp</a>
        <?php endif; ?>
        <a class="underline-link" href="index.html">Return to home</a>
      </div>
    <?php else: ?>
      <p style="color:var(--muted);line-height:1.8;margin:0;">
        We could not confirm your payment. No charge was applied if the transaction
        did not complete. If money left your account, it is typically reversed
        automatically by the bank &mdash; please contact us if it is not.
      </p>
      <?php if ($reference !== ''): ?>
        <div class="pay-panel"><div class="pay-row"><span>Reference</span><strong><?= drade_h($reference) ?></strong></div></div>
      <?php endif; ?>
      <div class="pay-actions">
        <?php if ($reference !== ''): ?>
          <a class="button button-gold" href="<?= drade_h($retryLink) ?>">Try payment again</a>
        <?php endif; ?>
        <?php if ($whatsappLink !== ''): ?>
          <a class="underline-link" href="<?= drade_h($whatsappLink) ?>" rel="noopener" target="_blank">Chat with us on WhatsApp</a>
        <?php endif; ?>
        <a class="underline-link" href="index.html">Return to home</a>
      </div>
    <?php endif; ?>
  </div>
</main>
</body>
</html>
