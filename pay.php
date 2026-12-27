<?php
/**
 * Drade Consulting - pay.php
 *
 * Public "pay for a confirmed booking" page. Reached from a payment link the
 * team sends once a booking is confirmed. For a confirmed booking with an
 * amount we re-initialise a Paystack checkout server-side and redirect to the
 * authorization URL. Otherwise we show a friendly status page.
 *
 * No secret is ever exposed to the browser: the secret key stays server-side.
 */

declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/helpers.php';
require_once __DIR__ . '/inc/paystack.php';
require_once __DIR__ . '/inc/db.php';

$reference = '';
if (isset($_GET['ref']) && is_string($_GET['ref'])) {
    $reference = trim((string) $_GET['ref']);
} elseif (isset($_GET['reference']) && is_string($_GET['reference'])) {
    $reference = trim((string) $_GET['reference']);
}

// Shareable links carry the unguessable token; it must match the booking row.
$token = '';
if (isset($_GET['t']) && is_string($_GET['t'])) {
    $token = trim((string) $_GET['t']);
} elseif (isset($_GET['token']) && is_string($_GET['token'])) {
    $token = trim((string) $_GET['token']);
}

$booking    = null;
$venueName  = '';
$amountLabel = '';
$dateTime   = '';
$state      = 'missing'; // missing | invalid | notfound | paid | awaiting | ready | error
$errorMsg   = '';
$holdLapsed = false;

if ($reference === '' || !preg_match('/^[A-Za-z0-9._-]{4,80}$/', $reference)
    || $token === '' || !preg_match('/^[A-Fa-f0-9]{16,64}$/', $token)) {
    // A missing/malformed link is treated the same as not-found: no booking data.
    $state = 'invalid';
} else {
    try {
        $pdo  = drade_db();
        // Reference alone is enumerable; the token is required to resolve the row.
        $stmt = $pdo->prepare(
            'SELECT b.*, v.name AS venue_name
             FROM bookings b
             JOIN venues v ON v.id = b.venue_id
             WHERE b.reference = :reference AND b.payment_token = :token LIMIT 1'
        );
        $stmt->execute([':reference' => $reference, ':token' => $token]);
        $booking = $stmt->fetch();

        if ($booking) {
            $venueName   = (string) ($booking['venue_name'] ?? '');
            $amountLabel = drade_money((int) $booking['amount_kobo']);
            $dateTime    = (string) $booking['booking_date'] . ' at ' . (string) $booking['start_time']
                         . ' - ' . (string) $booking['end_time'];
            $status      = (string) $booking['status'];

            if ($status === 'paid') {
                $state = 'paid';
            } elseif ($status === 'confirmed'
                && $booking['hold_expires_at'] !== null
                && strtotime((string) $booking['hold_expires_at']) < time()) {
                // Hold lapsed: never take money on an expired link.
                $holdLapsed = true;
                $state = 'awaiting';
            } elseif ($status === 'confirmed' && (int) $booking['amount_kobo'] > 0) {
                // Re-initialise a fresh checkout server-side and redirect.
                $init = drade_paystack_init($booking);
                if (!empty($init['ok']) && !empty($init['data']['authorization_url'])) {
                    try {
                        $upd = $pdo->prepare(
                            'UPDATE bookings SET gateway = :g, gateway_ref = :gr WHERE id = :id'
                        );
                        $upd->execute([':g' => 'paystack', ':gr' => $reference, ':id' => (int) $booking['id']]);
                    } catch (Throwable $e) {
                        drade_log_error('pay.php gateway update failed: ' . $e->getMessage());
                    }
                    $url = (string) $init['data']['authorization_url'];
                    if (!headers_sent()) {
                        header('Location: ' . $url, true, 302);
                        exit;
                    }
                    $state = 'ready';
                } else {
                    $state = 'error';
                    // Log gateway detail; show a generic message to the public.
                    drade_log_error('pay.php init failed: ' . (string) ($init['error'] ?? 'unknown'));
                    $errorMsg = 'We could not start the payment right now. Please try again later.';
                }
            } else {
                // Not confirmed yet, or no price set.
                $state = 'awaiting';
            }
        } else {
            // No row for this reference+token: hide which half failed.
            $state = 'invalid';
        }
    } catch (Throwable $e) {
        drade_log_error('pay.php error: ' . $e->getMessage());
        $state    = 'error';
        $errorMsg = 'Something went wrong loading your booking. Please try again later.';
    }
}

// WhatsApp fallback for any state that offers help.
$waEnabled = (string) drade_setting('whatsapp_enabled', '0') === '1';
$waNumber  = preg_replace('/[^0-9]/', '', (string) drade_setting('whatsapp_number', ''));
$whatsappLink = '';
if ($waEnabled && $waNumber !== '') {
    $waText = rawurlencode('Hello Drade Consulting, I have a question about my booking ' . $reference . '.');
    $whatsappLink = 'https://wa.me/' . $waNumber . '?text=' . $waText;
}

$heading = 'Pay for your booking';
if ($state === 'awaiting') { $heading = 'Awaiting confirmation'; }
if ($state === 'paid')     { $heading = 'Already paid'; }
if ($state === 'notfound') { $heading = 'Booking not found'; }
if ($state === 'invalid')  { $heading = 'Invalid link'; }
if ($state === 'error')    { $heading = 'Payment unavailable'; }
if ($holdLapsed)           { $heading = 'Payment link expired'; }

// Presentation only: status chip + friendlier date label for the summary card.
$chipClass = 'neutral';
$chipIcon  = '&#9432;';
$chipLabel = 'Booking status';
if ($state === 'paid')          { $chipClass = 'paid';        $chipIcon = '&#10003;'; $chipLabel = 'Paid'; }
elseif ($state === 'awaiting')  { $chipClass = 'awaiting';    $chipIcon = '&#9201;';  $chipLabel = 'Awaiting confirmation'; }
elseif ($state === 'ready')     { $chipClass = 'awaiting';    $chipIcon = '&#9201;';  $chipLabel = 'Ready for payment'; }
elseif ($state === 'error')     { $chipClass = 'unavailable'; $chipIcon = '&#9888;';  $chipLabel = 'Payment unavailable'; }
elseif ($state === 'notfound')  { $chipClass = 'unavailable'; $chipIcon = '&#9432;';  $chipLabel = 'Not found'; }
elseif ($state === 'invalid')   { $chipClass = 'unavailable'; $chipIcon = '&#9432;';  $chipLabel = 'Invalid link'; }

$dateLabel = '';
if ($booking) {
    $ts = strtotime((string) $booking['booking_date']);
    $datePrefix = $ts !== false ? date('D, j M Y', $ts) : (string) $booking['booking_date'];
    $dateLabel = drade_h($datePrefix) . ' &middot; ' . drade_h(substr((string) $booking['start_time'], 0, 5))
               . ' &ndash; ' . drade_h(substr((string) $booking['end_time'], 0, 5));
}
?>
<!DOCTYPE html>
<html lang="en-NG">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#080a0c" />
<title><?= drade_h($heading) ?> &mdash; Drade Consulting</title>
<link rel="icon" type="image/jpeg" href="assets/images/drade-logo.jpeg" />
<!-- Perf: cache-bust after booking UI refresh -->
<link rel="stylesheet" href="assets/site.css?v=18" />
  <link rel="stylesheet" href="assets/modern.css?v=47" />
  <script src="assets/modern.js?v=2" defer></script>
</head>
<body class="transaction-page">
<header class="site-header" id="top">
  <div class="nav-shell container">
    <a class="brand" href="index.html" aria-label="Drade Consulting, home"><img src="assets/images/drade-logo-neon-gold.png?v=2" alt="Drade Consulting" width="720" height="342" /></a>
    <div class="nav-actions"><a class="button button-gold button-small" href="index.html">Back to home <span aria-hidden="true"><svg class="site-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></span></a></div>
  </div>
</header>
<main>
  <section class="section">
    <div class="container" style="max-width:680px;">
      <span class="section-kicker">SECURE PAYMENT</span>
      <h1><?= drade_h($heading) ?></h1>
      <p class="pay-status <?= $chipClass ?>"><i aria-hidden="true"><?= $chipIcon ?></i><?= drade_h($chipLabel) ?></p>

      <?php if ($state === 'paid'): ?>
        <p style="color:var(--muted);line-height:1.85;margin:0;">This booking has already been paid. Thank you.</p>
      <?php elseif ($state === 'awaiting' && $holdLapsed): ?>
        <p style="color:var(--muted);line-height:1.85;margin:0;">This payment link has expired. Please contact Drade to reissue it.</p>
      <?php elseif ($state === 'awaiting'): ?>
        <p style="color:var(--muted);line-height:1.85;margin:0;">Your booking is awaiting confirmation. Our team will contact you with availability and pricing. You will be able to pay once it is confirmed.</p>
      <?php elseif ($state === 'notfound'): ?>
        <p style="color:var(--muted);line-height:1.85;margin:0;">We could not find a booking with that reference. Please check the link in your email, or contact us and we will help.</p>
      <?php elseif ($state === 'invalid'): ?>
        <p style="color:var(--muted);line-height:1.85;margin:0;">This payment link is invalid or has expired. Please use the link provided in your booking email, or contact us.</p>
      <?php else: ?>
        <p style="color:var(--muted);line-height:1.85;margin:0;"><?= drade_h($errorMsg !== '' ? $errorMsg : 'We could not start the payment right now. Please try again later.') ?></p>
      <?php endif; ?>

      <?php if ($booking && $state !== 'invalid' && $state !== 'notfound'): ?>
      <!-- Shared summary card -->
      <div class="pay-panel">
        <div class="pay-row"><span>Reference</span><strong><?= drade_h($reference) ?></strong></div>
        <?php if ($venueName !== ''): ?>
        <div class="pay-row"><span>Space</span><strong><?= drade_h($venueName) ?></strong></div>
        <?php endif; ?>
        <?php if ($dateTime !== ''): ?>
        <div class="pay-row"><span>When</span><strong><?= $dateLabel ?></strong></div>
        <?php endif; ?>
        <?php if ($amountLabel !== '' && (int) $booking['amount_kobo'] > 0): ?>
        <div class="pay-row pay-amount"><span>Amount</span><strong><?= drade_h($amountLabel) ?></strong></div>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php if ($state === 'paid'): ?>
        <p class="pay-actions"><a class="button button-gold" href="booking-thank-you.php?ref=<?= drade_h(rawurlencode($reference)) ?>&amp;t=<?= drade_h(rawurlencode($token)) ?>">View booking details <span aria-hidden="true"><svg class="site-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></span></a></p>
      <?php elseif ($state === 'ready'): ?>
        <p class="pay-actions"><a class="button button-gold" href="<?= drade_h($url ?? '#') ?>">Continue to payment <span aria-hidden="true"><svg class="site-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></span></a></p>
      <?php endif; ?>

      <?php if ($whatsappLink !== '' && $state !== 'invalid'): ?>
        <p class="pay-note"><i aria-hidden="true">&#128172;</i><span>Questions about this booking? <a class="underline-link" style="font-size:inherit" href="<?= drade_h($whatsappLink) ?>" target="_blank" rel="noopener">Chat with us on WhatsApp <svg class="site-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></a></span></p>
      <?php endif; ?>
      <p class="pay-note"><i aria-hidden="true">&#128274;</i><span>Payments are processed securely by Paystack. Your card details are never seen or stored by us.</span></p>
      <div class="pay-actions">
        <?php if ($booking): ?>
          <a class="underline-link" href="booking-thank-you.php?ref=<?= drade_h(rawurlencode($reference)) ?>&amp;t=<?= drade_h(rawurlencode($token)) ?>">Booking status <svg class="site-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></a>
        <?php endif; ?>
        <a class="underline-link" href="index.html">Return home <svg class="site-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></a>
      </div>
    </div>
  </section>
</main>
</body>
</html>
