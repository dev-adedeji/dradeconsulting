<?php
/**
 * Drade Consulting - reserve.php
 *
 * Public booking REQUEST page. Enquiry-first: submits a request, no charge.
 * Reuses the site design (assets/site.css); client JS lives in assets/booking.js.
 */

declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/csrf.php';
require_once __DIR__ . '/inc/helpers.php';

$csrf = drade_csrf_token();

$waEnabled = (string) drade_setting('whatsapp_enabled', '0') === '1';
$waNumber  = preg_replace('/[^0-9]/', '', (string) drade_setting('whatsapp_number', ''));
$waLink    = '';
if ($waEnabled && $waNumber !== '') {
    $waLink = 'https://wa.me/' . $waNumber . '?text=' . rawurlencode('Hello Drade Consulting, I would like to book a space.');
}

// The three venues mirrored from the site; keys match the DB seed.
$spaces = [
    'training'  => 'Training & Conference Hall',
    'workspace' => 'Library & Shared Workspace',
    'outdoor'   => 'Outdoor Event & Garden Space',
];

$requested = isset($_GET['space']) ? strtolower(trim((string) $_GET['space'])) : '';
$selected  = array_key_exists($requested, $spaces) ? $requested : 'training';
?>
<!DOCTYPE html>
<html lang="en-NG">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#080a0c" />
<!-- SEO: unique title targeting Utako/Abuja space hire -->
<title>Book a Training Hall or Shared Workspace in Utako, Abuja | Drade Consulting</title>
<meta name="description" content="Reserve a training hall, shared workspace or outdoor event space in Utako, Abuja. Send a booking request with your date and time — our team confirms availability and price." />
<link rel="canonical" href="https://dradeconsulting.com.ng/reserve.php" />
<meta property="og:title" content="Book a Space in Utako, Abuja | Drade Consulting" />
<meta property="og:description" content="Training hall, shared workspace and outdoor event space hire in Utako, Abuja." />
<meta property="og:type" content="website" />
<meta property="og:url" content="https://dradeconsulting.com.ng/reserve.php" />
<meta name="csrf-token" content="<?= drade_h($csrf) ?>" />
<link rel="icon" type="image/jpeg" href="assets/images/drade-logo.jpeg" />
<link rel="stylesheet" href="assets/site.css?v=1" />
<!-- SEO: Service/Offer JSON-LD for the three bookable spaces -->
<script type="application/ld+json">{"@context":"https://schema.org","@type":"Service","serviceType":"Event venue and workspace hire","name":"Space booking at Drade Consulting","url":"https://dradeconsulting.com.ng/reserve.php","areaServed":{"@type":"City","name":"Abuja"},"provider":{"@type":"ProfessionalService","name":"Drade Consulting","address":{"@type":"PostalAddress","streetAddress":"Plot 901 Olu Awotesu St, Utako","addressLocality":"Abuja","postalCode":"900108","addressRegion":"Federal Capital Territory","addressCountry":"NG"},"telephone":"+2347055555987","url":"https://dradeconsulting.com.ng/"},"hasOfferCatalog":{"@type":"OfferCatalog","name":"Spaces for booking","itemListElement":[{"@type":"Offer","itemOffered":{"@type":"Service","name":"Training & Conference Hall","serviceType":"Training and conference room hire"},"url":"https://dradeconsulting.com.ng/reserve.php?space=training"},{"@type":"Offer","itemOffered":{"@type":"Service","name":"Library & Shared Workspace","serviceType":"Coworking and study space hire"},"url":"https://dradeconsulting.com.ng/reserve.php?space=workspace"},{"@type":"Offer","itemOffered":{"@type":"Service","name":"Outdoor Event & Garden Space","serviceType":"Outdoor event space hire"},"url":"https://dradeconsulting.com.ng/reserve.php?space=outdoor"}]}}</script>
</head>
<body>
  <header class="site-header" id="top">
    <div class="nav-shell container">
      <a class="brand" href="index.html" aria-label="Drade Consulting, home"><img src="assets/images/drade-logo-transparent.png" alt="Drade Consulting" width="153" height="85" /></a>
      <div class="nav-actions">
        <a class="header-phone" href="tel:+2347055555987" aria-label="Call Drade Consulting">+234 705 555 5987</a>
        <a class="button button-gold button-small" href="index.html#spaces">Back to home <span aria-hidden="true">&#8599;</span></a>
      </div>
    </div>
  </header>

  <main>
    <section class="section" style="padding-top:70px;">
      <div class="container" style="max-width:900px;">
        <span class="section-kicker">SPACE RESERVATIONS</span>
        <h1 style="font-size:clamp(30px,5vw,48px);letter-spacing:-.05em;margin:16px 0 18px;">Book a training hall, workspace or event space in Utako, Abuja</h1>
        <p style="color:#b9bab9;line-height:1.85;max-width:640px;">Tell us which space, date and time you need. Send a request and our team will confirm availability and price. A request is not yet a confirmed reservation.</p>
      </div>
    </section>

    <section class="section" style="padding-top:0;">
      <div class="container" style="max-width:760px;">
        <div class="contact-form">
          <div class="form-heading"><span>BOOKING REQUEST</span><h2 style="margin:9px 0 25px;letter-spacing:-.045em;">Choose your space and preferred slot</h2></div>
          <div class="space-selector" role="group" aria-label="Select a space">
            <button type="button" class="space-option<?= $selected === 'training' ? ' active' : '' ?>" data-option="training" aria-pressed="<?= $selected === 'training' ? 'true' : 'false' ?>">Conference hall</button>
            <button type="button" class="space-option<?= $selected === 'workspace' ? ' active' : '' ?>" data-option="workspace" aria-pressed="<?= $selected === 'workspace' ? 'true' : 'false' ?>">Workspace</button>
            <button type="button" class="space-option<?= $selected === 'outdoor' ? ' active' : '' ?>" data-option="outdoor" aria-pressed="<?= $selected === 'outdoor' ? 'true' : 'false' ?>">Outdoor space</button>
          </div>
          <form id="reserveForm" novalidate>
            <input type="hidden" name="venue" id="reserveVenue" value="<?= drade_h($selected) ?>" />
            <input type="hidden" name="csrf" value="<?= drade_h($csrf) ?>" />
            <div class="booking-form-grid">
              <label>Preferred date <input type="date" name="date" id="reserveDate" required /></label>
              <label>Number of people <input type="number" name="guests" min="1" max="500" value="1" required /></label>
              <label>Start time <input type="time" name="start" required /></label>
              <label>End time <input type="time" name="end" required /></label>
              <label>Full name <input type="text" name="name" autocomplete="name" maxlength="100" required placeholder="Full name" /></label>
              <label>Email address <input type="email" name="email" autocomplete="email" maxlength="150" required placeholder="you@example.com" /></label>
              <label class="full">Phone / WhatsApp <input type="tel" name="phone" autocomplete="tel" maxlength="35" required placeholder="+234 ..." /></label>
              <label class="full">Purpose of booking <select name="purpose" required id="reservePurpose"></select></label>
              <label class="full">Additional information <textarea name="notes" rows="3" maxlength="2000" placeholder="Describe your event, special requirements or preferred arrangement (optional)"></textarea></label>
            </div>
            <div class="hidden-trap" aria-hidden="true"><label>Leave blank <input name="website" autocomplete="off" tabindex="-1" /></label></div>
            <label class="consent-row"><input type="checkbox" name="consent" required /> <span>I understand this is a request, not a confirmed reservation, and agree to be contacted about it.</span></label>
            <button type="submit" class="button button-gold booking-submit">Submit booking request <span aria-hidden="true">&#8599;</span></button>
            <p class="booking-feedback" role="status" aria-live="polite" id="reserveFeedback"></p>
            <div id="reserveSuccess" hidden style="margin-top:18px;border:1px solid var(--line);padding:20px;background:#111317;">
              <p style="margin:0 0 12px;color:#a9d99f;font-weight:700;">Request received.</p>
              <p style="margin:0 0 12px;color:#b9bab9;">Your reference is <strong id="reserveRef"></strong>. Our team will confirm availability and price, then send you a secure payment link.</p>
              <?php if ($waLink !== ''): ?>
                <a class="button button-gold" id="reserveWhatsapp" href="<?= drade_h($waLink) ?>" target="_blank" rel="noopener">Chat with us on WhatsApp <span aria-hidden="true">&#8599;</span></a>
              <?php else: ?>
                <a class="underline-link" href="mailto:booking@dradeconsulting.com.ng">Email the bookings team &#8599;</a>
              <?php endif; ?>
            </div>
            <small>Alternatively, email <a href="mailto:booking@dradeconsulting.com.ng">booking@dradeconsulting.com.ng</a> or call <a href="tel:+2347055555987">+234 705 555 5987</a>.</small>
          </form>
        </div>
      </div>
    </section>
  </main>

  <footer class="footer">
    <div class="container footer-main">
      <div class="footer-brand">
        <a href="index.html" aria-label="Drade Consulting home"><img src="assets/images/drade-logo-transparent.png" alt="Drade Consulting logo" width="180" height="100" /></a>
        <p>Insight. Strategy. Results.<br/>Excellence in service. Purpose in every space.</p>
      </div>
      <div class="footer-group"><h3>Spaces</h3><button data-space-link="training">Training &amp; Conference Hall</button><button data-space-link="workspace">Library &amp; Workspace</button><button data-space-link="outdoor">Outdoor Event Space</button></div>
      <div class="footer-group"><h3>Get in touch</h3><a href="mailto:booking@dradeconsulting.com.ng">booking@dradeconsulting.com.ng</a><a href="tel:+2347055555987">+234 705 555 5987</a><address>Plot 901 Olu Awotesu St, Utako,<br>Abuja 900108, FCT, Nigeria</address></div>
    </div>
    <div class="container footer-bottom"><span>&copy; <span id="year"><?= date('Y') ?></span> Drade Consulting. All rights reserved.</span><a href="index.html">Back to home</a></div>
  </footer>

  <?php if ($waLink !== ''): ?>
  <a class="whatsapp-float" href="<?= drade_h($waLink) ?>" target="_blank" rel="noopener" aria-label="Chat with Drade Consulting on WhatsApp" style="position:fixed;bottom:22px;right:22px;z-index:90;background:#1b1d20;color:var(--gold);border:1px solid var(--gold);padding:12px 16px;font-size:12px;font-weight:700;">WhatsApp &#8599;</a>
  <?php endif; ?>

  <div class="toast" id="siteToast" role="status" aria-live="polite" hidden></div>
  <script defer src="assets/booking.js?v=1"></script>
</body>
</html>
