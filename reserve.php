<?php
/**
 * Drade Consulting - reserve.php
 *
 * Public booking and payment page. Prices and availability apply per day.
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
<meta name="description" content="Reserve a training hall, shared workspace or outdoor event space in Utako, Abuja. Choose your date, check daily availability and complete payment securely online." />
<link rel="canonical" href="https://dradeconsulting.com.ng/reserve.php" />
<meta property="og:title" content="Book a Space in Utako, Abuja | Drade Consulting" />
<meta property="og:description" content="Training hall, shared workspace and outdoor event space hire in Utako, Abuja." />
<meta property="og:type" content="website" />
<meta property="og:url" content="https://dradeconsulting.com.ng/reserve.php" />
<meta name="csrf-token" content="<?= drade_h($csrf) ?>" />
<link rel="icon" type="image/jpeg" href="assets/images/drade-logo.jpeg" />
<!-- Perf: cache-bust after booking UI refresh -->
<link rel="stylesheet" href="assets/site.css?v=18" />
  <link rel="stylesheet" href="assets/modern.css?v=43" />
  <script src="assets/modern.js?v=2" defer></script>
<!-- SEO: Service/Offer JSON-LD for the three bookable spaces -->
<script type="application/ld+json">{"@context":"https://schema.org","@type":"Service","serviceType":"Event venue and workspace hire","name":"Space booking at Drade Consulting","url":"https://dradeconsulting.com.ng/reserve.php","areaServed":{"@type":"City","name":"Abuja"},"provider":{"@type":"ProfessionalService","name":"Drade Consulting","address":{"@type":"PostalAddress","streetAddress":"Plot 891 Olu Awotesu St, Utako","addressLocality":"Abuja","postalCode":"900108","addressRegion":"Federal Capital Territory","addressCountry":"NG"},"telephone":"+2347055555987","url":"https://dradeconsulting.com.ng/"},"hasOfferCatalog":{"@type":"OfferCatalog","name":"Spaces for booking","itemListElement":[{"@type":"Offer","itemOffered":{"@type":"Service","name":"Training & Conference Hall","serviceType":"Training and conference room hire"},"url":"https://dradeconsulting.com.ng/reserve.php?space=training"},{"@type":"Offer","itemOffered":{"@type":"Service","name":"Library & Shared Workspace","serviceType":"Coworking and study space hire"},"url":"https://dradeconsulting.com.ng/reserve.php?space=workspace"},{"@type":"Offer","itemOffered":{"@type":"Service","name":"Outdoor Event & Garden Space","serviceType":"Outdoor event space hire"},"url":"https://dradeconsulting.com.ng/reserve.php?space=outdoor"}]}}</script>
</head>
<body class="reserve-page transaction-page">
  <header class="site-header" id="top">
    <div class="nav-shell container">
      <a class="brand" href="index.html" aria-label="Drade Consulting, home"><img src="assets/images/drade-logo-neon-gold.png?v=2" alt="Drade Consulting" width="720" height="342" /></a>
      <nav class="desktop-nav" aria-label="Main navigation"><a href="about.html">About us</a><a href="services.html">Our expertise</a><a href="index.html#spaces">Our spaces</a><a href="about.html">Our story</a><a href="contact.html">Contact</a></nav>
      <div class="nav-actions">
        <a class="header-phone" href="tel:+2347055555987" aria-label="Call Drade Consulting">+234 705 555 5987</a>
        <a class="button button-gold button-small" href="index.html#spaces">Book a space <span aria-hidden="true"><svg class="site-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></span></a>
        <button class="mobile-toggle" type="button" aria-expanded="false" aria-controls="mobile-menu" aria-label="Toggle menu"><span></span><span></span><span></span></button>
      </div>
    </div>
    <nav class="mobile-menu" id="mobile-menu" aria-label="Mobile navigation" hidden><a href="about.html">About us</a><a href="services.html">Our expertise</a><a href="index.html#spaces">Our spaces</a><a href="about.html">Our story</a><a href="contact.html">Contact</a></nav>
  </header>

  <main>
    <!-- Booking hero with trust points -->
    <section class="section reserve-hero">
      <div class="container" style="max-width:900px;">
        <span class="section-kicker">BOOK &amp; PAY</span>
        <h1>Book a training hall, workspace or event space in Utako, Abuja</h1>
        <p style="color:var(--muted);line-height:1.85;max-width:640px;">Choose a space, a package or a date range, add your visit details, and pay securely online. Rates apply to the whole day; workspace is priced per seat per day.</p>
        <div class="reserve-hero-meta">
          <span><i aria-hidden="true">&#10003;</i> Secure online payment</span>
          <span><i aria-hidden="true">&#10003;</i> No payment until confirmed</span>
          <span><i aria-hidden="true">&#10003;</i> Utako, Abuja</span>
        </div>
      </div>
    </section>

    <section class="section" style="padding-top:0;">
      <div class="container" style="max-width:760px;">
        <div class="contact-form reserve-card">
          <div class="form-heading">
            <span>BOOKING &amp; PAYMENT</span>
            <h2 style="margin:9px 0 0;letter-spacing:-.045em;">Choose your space, package and dates</h2>
            <p>Your dates are held for 15 minutes while you complete payment. Successful payment confirms your booking.</p>
          </div>
          <div class="space-selector" role="group" aria-label="Select a space">
            <!-- Rich space cards; keys unchanged for the API -->
            <button type="button" class="space-option<?= $selected === 'training' ? ' active' : '' ?>" data-option="training" aria-pressed="<?= $selected === 'training' ? 'true' : 'false' ?>">
              <span class="space-option-name">Training &amp; Conference Hall</span>
              <span class="space-option-desc">Workshops, seminars and focused business meetings.</span>
              <span class="space-option-cta">Enquire</span>
            </button>
            <button type="button" class="space-option<?= $selected === 'workspace' ? ' active' : '' ?>" data-option="workspace" aria-pressed="<?= $selected === 'workspace' ? 'true' : 'false' ?>">
              <span class="space-option-name">Library &amp; Shared Workspace</span>
              <span class="space-option-desc">A calm setting for remote work, reading and study.</span>
              <span class="space-option-cta">Book this space</span>
            </button>
            <button type="button" class="space-option<?= $selected === 'outdoor' ? ' active' : '' ?>" data-option="outdoor" aria-pressed="<?= $selected === 'outdoor' ? 'true' : 'false' ?>">
              <span class="space-option-name">Outdoor Event &amp; Garden Space</span>
              <span class="space-option-desc">Intimate celebrations, gatherings and open-air events.</span>
              <span class="space-option-cta">Plan an event</span>
            </button>
          </div>
          <!-- Server quote line, filled from api/pricing.php by booking.js -->
          <div class="booking-price" id="reservePrice" data-role="summary" aria-live="polite"></div>
          <form id="reserveForm" novalidate>
            <input type="hidden" name="venue" id="reserveVenue" value="<?= drade_h($selected) ?>" data-field="venue" />
            <input type="hidden" name="start_date" value="" data-field="start-date" />
            <input type="hidden" name="end_date" value="" data-field="end-date" />
            <input type="hidden" name="rate_id" value="" data-field="rate-id" />
            <input type="hidden" name="csrf" value="<?= drade_h($csrf) ?>" />
            <div class="booking-policy" data-role="booking-policy">Selected dates are booked for the full day, inclusive of the end date.</div>
            <div class="booking-group-label" id="slotLabel"><i aria-hidden="true">01</i> YOUR DATES &amp; VISIT DETAILS</div>
            <div class="booking-form-grid" role="group" aria-labelledby="slotLabel">
              <label class="full" data-field="package-wrap" hidden>Choose a package
                <select name="package" data-field="package" aria-describedby="reservePackageNote"></select>
                <small class="booking-field-hint" id="reservePackageNote">Packages fix the length of your booking. Keep daily booking for a custom date range.</small>
              </label>
              <label>Start date <input type="date" name="start_date_display" data-field="start-date-display" required />
                <small class="booking-field-hint" data-name="start-hint"></small>
              </label>
              <label>End date <input type="date" name="end_date_display" data-field="end-date-display" required />
                <small class="booking-field-hint" data-name="end-hint"></small>
              </label>
              <label class="full" data-field="guests-wrap"><span>Number of people</span> <input type="number" name="guests" min="1" max="500" value="1" data-field="guests" required /></label>
            </div>
            <p class="booking-slot-note" id="reservePolicyNote">Training, conference and outdoor bookings run for the whole day. Workspace is priced per seat, per day. The date range is inclusive, and the total shown is confirmed by our booking system.</p>
            <div class="booking-group-label" id="detailsLabel"><i aria-hidden="true">02</i> YOUR DETAILS</div>
            <div class="booking-form-grid" role="group" aria-labelledby="detailsLabel">
              <label>Full name <input type="text" name="name" autocomplete="name" maxlength="100" required placeholder="Full name" /></label>
              <label>Email address <input type="email" name="email" autocomplete="email" maxlength="150" required placeholder="you@example.com" /></label>
              <label class="full">Phone / WhatsApp <input type="tel" name="phone" autocomplete="tel" maxlength="35" required placeholder="+234 ..." /></label>
              <label class="full">Purpose of booking <select name="purpose" required id="reservePurpose"></select></label>
              <label class="full">Additional information <textarea name="notes" rows="3" maxlength="2000" placeholder="Describe your event, special requirements or preferred arrangement (optional)"></textarea></label>
            </div>
            <div class="hidden-trap" aria-hidden="true"><label>Leave blank <input name="website" autocomplete="off" tabindex="-1" /></label></div>
            <label class="consent-row"><input type="checkbox" name="consent" required /> <span>I agree to be contacted about this booking and understand it is confirmed after successful payment.</span></label>
            <button type="submit" class="button button-gold booking-submit" id="reserveSubmit">Continue to payment <span aria-hidden="true"><svg class="site-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></span></button>
            <p class="booking-feedback" role="status" aria-live="polite" id="reserveFeedback"></p>
            <!-- Polished success state with reference and next steps -->
            <div class="booking-success" id="reserveSuccess" hidden tabindex="-1">
              <div class="booking-success-badge" aria-hidden="true">&#10003;</div>
              <h3>Request received</h3>
              <p>Keep your reference handy and complete secure payment to confirm your booking.</p>
              <div class="booking-success-ref">
                <span>Reference</span>
                <b id="reserveRef"></b>
                <button type="button" class="booking-success-copy" id="reserveCopy">Copy</button>
              </div>
              <ol class="booking-success-steps">
                <li><i aria-hidden="true">1</i> We check availability for your chosen date.</li>
                <li><i aria-hidden="true">2</i> Your date is held while you complete payment.</li>
                <li><i aria-hidden="true">3</i> Verified payment confirms your booking.</li>
              </ol>
              <div class="booking-success-cta">
              <?php if ($waLink !== ''): ?>
                <a class="button button-gold" id="reserveWhatsapp" href="<?= drade_h($waLink) ?>" target="_blank" rel="noopener">Chat with us on WhatsApp <span aria-hidden="true"><svg class="site-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></span></a>
              <?php else: ?>
                <a class="underline-link" href="mailto:booking@dradeconsulting.com.ng">Email the bookings team <svg class="site-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></a>
              <?php endif; ?>
              </div>
            </div>
            <small>For further information, email <a href="mailto:booking@dradeconsulting.com.ng">booking@dradeconsulting.com.ng</a> or call <a href="tel:+2347055555987">+234 705 555 5987</a>.</small>
          </form>
        </div>
      </div>
    </section>
  </main>

  <footer class="footer">
    <div class="container footer-main">
      <div class="footer-brand">
        <a href="index.html" aria-label="Drade Consulting home"><img src="assets/images/drade-logo-neon-gold.png?v=2" alt="Drade Consulting logo" width="720" height="342" /></a>
        <p>Insight. Strategy. Results.<br/>Excellence in service. Purpose in every space.</p>
      </div>
      <div class="footer-group"><h3>Spaces</h3><button data-space-link="training">Training &amp; Conference Hall</button><button data-space-link="workspace">Library &amp; Workspace</button><button data-space-link="outdoor">Outdoor Event Space</button></div>
      <div class="footer-group"><h3>Get in touch</h3><a href="mailto:booking@dradeconsulting.com.ng">booking@dradeconsulting.com.ng</a><a href="tel:+2347055555987">+234 705 555 5987</a><address>Plot 891 Olu Awotesu St, Utako,<br>Abuja 900108, FCT, Nigeria</address></div>
    </div>
    <div class="container footer-bottom"><span>&copy; <span id="year"><?= date('Y') ?></span> Drade Consulting. All rights reserved.</span><a href="index.html">Back to home</a></div>
  </footer>

  <?php if ($waLink !== ''): ?>
  <!-- Float uses shared class; compact circle on mobile -->
  <a class="whatsapp-float" href="<?= drade_h($waLink) ?>" target="_blank" rel="noopener" aria-label="Chat with Drade Consulting on WhatsApp"><span class="whatsapp-float-label">WhatsApp</span> <span class="whatsapp-float-arrow" aria-hidden="true"><svg class="site-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></span></a>
  <?php endif; ?>

  <div class="toast" id="siteToast" role="status" aria-live="polite" hidden></div>
  <script defer src="assets/booking-ui.js?v=1"></script>
  <script defer src="assets/booking.js?v=5"></script>
  <script defer src="assets/site.js?v=13"></script>
</body>
</html>
