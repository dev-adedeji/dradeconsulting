<?php
/**
 * Drade Consulting - booking-thank-you.php
 *
 * Confirmation / status landing page after a booking request or payment.
 * Shows the reference and, when available, venue, date/time and amount.
 * noindex: this page is not meant for search engines.
 */

declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/helpers.php';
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

$booking = null;
$linkValid = $reference !== '' && preg_match('/^[A-Za-z0-9._-]{4,80}$/', $reference)
    && $token !== '' && preg_match('/^[A-Fa-f0-9]{16,64}$/', $token);
if ($linkValid) {
    try {
        $pdo  = drade_db();
        // Require the token so a guessed reference cannot expose booking data.
        $stmt = $pdo->prepare(
            'SELECT b.*, v.name AS venue_name
             FROM bookings b
             JOIN venues v ON v.id = b.venue_id
             WHERE b.reference = :reference AND b.payment_token = :token LIMIT 1'
        );
        $stmt->execute([':reference' => $reference, ':token' => $token]);
        $row = $stmt->fetch();
        $booking = $row === false ? null : $row; // fetch() returns false, not null.
    } catch (Throwable $e) {
        drade_log_error('booking-thank-you error: ' . $e->getMessage());
    }
}

$venueName   = $booking ? (string) ($booking['venue_name'] ?? '') : '';
$dateTime    = $booking ? (string) $booking['booking_date'] . ' at ' . (string) $booking['start_time'] . ' - ' . (string) $booking['end_time'] : '';
$status      = $booking ? (string) $booking['status'] : '';
$amountKobo  = $booking ? (int) $booking['amount_kobo'] : 0;
$amountLabel = ($booking && $amountKobo > 0) ? drade_money($amountKobo) : '';
$isPaid      = ($status === 'paid');

$isConfirmed = in_array($status, ['confirmed', 'paid'], true);
$message = 'Thank you. We have received your booking request and will email you to confirm availability; the price is fixed.';
if ($isPaid)        { $message = 'Thank you. Your payment has been received and your booking is confirmed.'; }
elseif ($isConfirmed){ $message = 'Your booking is confirmed. You can complete payment using the secure link we sent you.'; }

// A missing token, bad token, or unknown reference all render the generic page.
$invalidLink = (!$linkValid) || ($booking === null);

$waEnabled = (string) drade_setting('whatsapp_enabled', '0') === '1';
$waNumber  = preg_replace('/[^0-9]/', '', (string) drade_setting('whatsapp_number', ''));
$whatsappLink = '';
if ($waEnabled && $waNumber !== '') {
    $waText = rawurlencode('Hello Drade Consulting, I have a question about my booking ' . $reference . '.');
    $whatsappLink = 'https://wa.me/' . $waNumber . '?text=' . $waText;
}

// Presentation only: status chip + friendlier date label for the summary card.
$chipClass = 'neutral';
$chipIcon  = '&#9432;';
$chipLabel = $booking ? ucfirst($status) : 'No booking';
if ($isPaid)         { $chipClass = 'paid';     $chipIcon = '&#10003;'; $chipLabel = 'Paid'; }
elseif ($isConfirmed){ $chipClass = 'awaiting'; $chipIcon = '&#9201;';  $chipLabel = 'Confirmed'; }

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
<title>Booking confirmation &mdash; Drade Consulting</title>
<link rel="icon" type="image/jpeg" href="assets/images/drade-logo.jpeg" />
<!-- Perf: cache-bust after booking UI refresh -->
<link rel="stylesheet" href="assets/site.css?v=17" />
  <link rel="stylesheet" href="assets/modern.css?v=42" />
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
      <span class="section-kicker">BOOKING</span>
      <h1><?= $isPaid ? 'Payment confirmed' : 'Thank you' ?></h1>
      <p class="pay-status <?= $chipClass ?>"><i aria-hidden="true"><?= $chipIcon ?></i><?= drade_h($chipLabel) ?></p>
      <p style="color:var(--muted);line-height:1.85;margin:0;"><?= drade_h($message) ?></p>

      <?php if ($invalidLink): ?>
        <p style="color:var(--muted);line-height:1.85;margin:22px 0 0;">This booking link is invalid or has expired. Please use the link provided in your booking email, or contact us and we will help.</p>
      <?php else: ?>
      <!-- Shared summary card -->
      <div class="pay-panel">
        <div class="pay-row"><span>Reference</span><strong><?= drade_h($reference) ?></strong></div>
        <?php if ($venueName !== ''): ?>
        <div class="pay-row"><span>Space</span><strong><?= drade_h($venueName) ?></strong></div>
        <?php endif; ?>
        <?php if ($dateTime !== ''): ?>
        <div class="pay-row"><span>When</span><strong><?= $dateLabel ?></strong></div>
        <?php endif; ?>
        <?php if ($amountLabel !== ''): ?>
        <div class="pay-row pay-amount"><span>Amount</span><strong><?= drade_h($amountLabel) ?></strong></div>
        <?php endif; ?>
        <div class="pay-row"><span>Status</span><strong><?= drade_h(ucfirst($status)) ?></strong></div>
      </div>
      <?php endif; ?>

      <?php if (!$invalidLink && $isConfirmed && !$isPaid && $amountKobo > 0): ?>
        <p class="pay-actions" style="margin-top:0;"><a class="button button-gold" href="pay.php?ref=<?= drade_h(rawurlencode($reference)) ?>&amp;t=<?= drade_h(rawurlencode((string) ($booking['payment_token'] ?? ''))) ?>">Pay now <span aria-hidden="true"><svg class="site-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></span></a></p>
      <?php endif; ?>

      <div class="pay-actions">
        <?php if (!$invalidLink && $whatsappLink !== ''): ?>
          <a class="underline-link" href="<?= drade_h($whatsappLink) ?>" target="_blank" rel="noopener">Chat with us on WhatsApp <svg class="site-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></a>
        <?php endif; ?>
        <a class="underline-link" href="index.html">Return home <svg class="site-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></a>
      </div>
      <p class="pay-note"><i aria-hidden="true">&#128274;</i><span>Payments are processed securely by Paystack. Your card details are never seen or stored by us.</span></p>
    </div>
  </section>
</main>
</body>
</html>
