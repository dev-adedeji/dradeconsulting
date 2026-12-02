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

$booking    = null;
$venueName  = '';
$amountLabel = '';
$dateTime   = '';
$state      = 'missing'; // missing | invalid | notfound | paid | awaiting | ready | error
$errorMsg   = '';

if ($reference === '' || !preg_match('/^[A-Za-z0-9._-]{4,80}$/', $reference)) {
    $state = 'invalid';
} else {
    try {
        $pdo  = drade_db();
        $stmt = $pdo->prepare(
            'SELECT b.*, v.name AS venue_name
             FROM bookings b
             JOIN venues v ON v.id = b.venue_id
             WHERE b.reference = :reference LIMIT 1'
        );
        $stmt->execute([':reference' => $reference]);
        $booking = $stmt->fetch();

        if ($booking) {
            $venueName   = (string) ($booking['venue_name'] ?? '');
            $amountLabel = drade_money((int) $booking['amount_kobo']);
            $dateTime    = (string) $booking['booking_date'] . ' at ' . (string) $booking['start_time']
                         . ' - ' . (string) $booking['end_time'];
            $status      = (string) $booking['status'];

            if ($status === 'paid') {
                $state = 'paid';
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
            $state = 'notfound';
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
<link rel="stylesheet" href="assets/site.css?v=1" />
</head>
<body>
<header class="site-header" id="top">
  <div class="nav-shell container">
    <a class="brand" href="index.html" aria-label="Drade Consulting, home"><img src="assets/images/drade-logo-transparent.png" alt="Drade Consulting" width="153" height="85" /></a>
    <div class="nav-actions"><a class="button button-gold button-small" href="index.html">Back to home <span aria-hidden="true">&#8599;</span></a></div>
  </div>
</header>
<main>
  <section class="section" style="padding-top:70px;">
    <div class="container" style="max-width:680px;">
      <span class="section-kicker">SECURE PAYMENT</span>
      <h1 style="font-size:clamp(28px,5vw,42px);letter-spacing:-.05em;margin:16px 0 20px;"><?= drade_h($heading) ?></h1>

      <?php if ($state === 'paid'): ?>
        <p style="color:#b9bab9;line-height:1.85;">This booking has already been paid. Thank you.</p>
      <?php elseif ($state === 'awaiting'): ?>
        <p style="color:#b9bab9;line-height:1.85;">Your booking is awaiting confirmation. Our team will contact you with availability and pricing. You will be able to pay once it is confirmed.</p>
      <?php elseif ($state === 'notfound'): ?>
        <p style="color:#b9bab9;line-height:1.85;">We could not find a booking with that reference. Please check the link in your email, or contact us and we will help.</p>
      <?php elseif ($state === 'invalid'): ?>
        <p style="color:#b9bab9;line-height:1.85;">This payment link is incomplete. Please use the link provided in your booking email, or contact us.</p>
      <?php else: ?>
        <p style="color:#b9bab9;line-height:1.85;"><?= drade_h($errorMsg !== '' ? $errorMsg : 'We could not start the payment right now. Please try again later.') ?></p>
      <?php endif; ?>

      <?php if ($booking && $state !== 'invalid' && $state !== 'notfound'): ?>
      <div style="border:1px solid var(--line);padding:22px;margin:26px 0;background:#111317;">
        <div style="display:flex;justify-content:space-between;gap:12px;padding:6px 0;"><span style="color:#8e9197;">Reference</span><strong><?= drade_h($reference) ?></strong></div>
        <?php if ($venueName !== ''): ?>
        <div style="display:flex;justify-content:space-between;gap:12px;padding:6px 0;"><span style="color:#8e9197;">Space</span><strong><?= drade_h($venueName) ?></strong></div>
        <?php endif; ?>
        <?php if ($dateTime !== ''): ?>
        <div style="display:flex;justify-content:space-between;gap:12px;padding:6px 0;"><span style="color:#8e9197;">When</span><strong><?= drade_h($dateTime) ?></strong></div>
        <?php endif; ?>
        <?php if ($amountLabel !== '' && (int) $booking['amount_kobo'] > 0): ?>
        <div style="display:flex;justify-content:space-between;gap:12px;padding:6px 0;"><span style="color:#8e9197;">Amount</span><strong><?= drade_h($amountLabel) ?></strong></div>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php if ($state === 'paid'): ?>
        <p><a class="button button-gold" href="booking-thank-you.php?ref=<?= drade_h(rawurlencode($reference)) ?>">View booking details <span aria-hidden="true">&#8599;</span></a></p>
      <?php elseif ($state === 'ready'): ?>
        <p><a class="button button-gold" href="<?= drade_h($url ?? '#') ?>">Continue to payment <span aria-hidden="true">&#8599;</span></a></p>
      <?php endif; ?>

      <?php if ($whatsappLink !== '' && $state !== 'invalid'): ?>
        <p style="margin-top:18px;"><a class="underline-link" href="<?= drade_h($whatsappLink) ?>" target="_blank" rel="noopener">Chat with us on WhatsApp &#8599;</a></p>
      <?php endif; ?>
      <p style="margin-top:14px;"><a class="underline-link" href="booking-thank-you.php?ref=<?= drade_h(rawurlencode($reference)) ?>">Booking status &#8599;</a> &nbsp; <a class="underline-link" href="index.html">Return home &#8599;</a></p>
    </div>
  </section>
</main>
</body>
</html>
