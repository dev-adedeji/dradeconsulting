<?php
// ---- GET: load flash + old form values, render -----------------------------
// The quote interaction is layered on by assets/create-booking-modal.js using
// the package data attributes below; the form is fully usable without JS (the
// server recomputes every amount from drade_quote()).
$flashError = isset($_SESSION['create_booking_error']) && is_string($_SESSION['create_booking_error'])
    ? $_SESSION['create_booking_error'] : '';
$old = isset($_SESSION['create_booking_old']) && is_array($_SESSION['create_booking_old'])
    ? $_SESSION['create_booking_old'] : [];
unset($_SESSION['create_booking_error'], $_SESSION['create_booking_old']);

$val = static function (array $a, string $k, string $d = '') use ($old): string {
    return isset($old[$k]) && is_string($old[$k]) ? (string) $old[$k] : $d;
};
$oldGuests = isset($old['guests']) && is_int($old['guests']) ? max(1, (int) $old['guests']) : 1;
$oldType   = $val($old, 'd_type', 'none');
$oldVenue  = $val($old, 'venue');
$oldPackage = $val($old, 'package');
$venues    = drade_available_venues();
$today     = (new DateTimeImmutable('today'))->format('Y-m-d');
// JSON for a data-* attribute: escapes < > & ' " so it cannot break the tag.
$jsonAttr  = static function ($value): string {
    return (string) json_encode(
        $value,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES
    );
};
$purposes = [
    'training' => ['Professional training', 'Seminar / workshop', 'Conference / presentation', 'Business meeting', 'Capacity-building programme', 'Other'],
    'workspace' => ['Remote work', 'Studying / reading', 'Freelance work', 'Quiet desk work', 'Small study group', 'Other'],
    'outdoor' => ['Small party / celebration', 'Get-together', 'Outdoor business meeting', 'Outdoor training', 'Networking event', 'Other'],
];

// Bookable package data per venue (active, bookable, complete rates only).
// Emitted as data attributes so the client can set the end date/duration from
// the package. The authoritative price still comes from the server quote.
$packagesByVenue = [];
$seatsByVenue    = [];
foreach ($venues as $v) {
    $vid = (int) ($v['id'] ?? 0);
    $rows = [];
    try {
        $rows = drade_bookable_rates($vid);
    } catch (Throwable $e) {
        drade_log_error('create-booking form rates failed: ' . $e->getMessage());
    }
    $packagesByVenue[(string) $v['key']] = [];
    foreach ($rows as $rate) {
        $packagesByVenue[(string) $v['key']][] = [
            'id'       => (int) $rate['id'],
            'key'      => (string) $rate['package_key'],
            'label'    => (string) $rate['label'],
            'days'     => (int) $rate['duration_days'],
            'basis'    => (string) $rate['billing_basis'],
            'price'    => (int) $rate['price_kobo'],
        ];
    }
    $cap = isset($v['capacity']) && $v['capacity'] !== null ? (int) $v['capacity'] : 0;
    $seatsByVenue[(string) $v['key']] = [
        'based'  => (string) $v['key'] === 'workspace',
        'total'  => $cap > 0 ? $cap : DRADE_DEFAULT_WORKSPACE_SEATS,
        'daily'  => (int) ($v['price_kobo'] ?? 0),
    ];
}
?>
<div class="settings-panel create-booking-panel"
     data-create-booking
     data-packages="<?= $jsonAttr($packagesByVenue) ?>"
     data-venues="<?= $jsonAttr($seatsByVenue) ?>">
  <section class="panel-card">
    <h2 class="panel-card-title">Create booking</h2>
    <p class="settings-note">
      Creates a booking on the customer&rsquo;s behalf as <strong>confirmed</strong> with a
      <?= (int) max(1, (int) drade_setting('payments_hold_expiry_hours', '24')) ?>-hour payment hold.
      The space&rsquo;s published price and any package are applied by the server; you never type a price.
      After saving you generate the payment link.
    </p>

    <?php if ($flashError !== ''): ?>
      <div class="notice error" role="alert"><?= drade_h($flashError) ?></div>
    <?php endif; ?>

    <form method="post" action="create-booking.php" class="create-booking-form">
      <?= drade_csrf_field() ?>
      <fieldset><legend>Space &amp; schedule</legend>
      <div class="create-booking-fields">
      <label>Space
        <select name="venue" required data-cb-venue>
          <option value="">Choose a space</option>
          <?php foreach ($venues as $v): ?>
            <option value="<?= drade_h((string) $v['key']) ?>"<?= $oldVenue === (string) $v['key'] ? ' selected' : '' ?>>
              <?= drade_h((string) $v['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </label>

      <label>Package
        <select name="package" data-cb-package>
          <option value="">Full price &mdash; daily / per day range</option>
          <?php foreach ($packagesByVenue as $venueKey => $pkgList): ?>
            <?php foreach ($pkgList as $pkg): ?>
              <option value="<?= drade_h((string) $pkg['id']) ?>"
                      data-for-venue="<?= drade_h((string) $venueKey) ?>"
                      data-days="<?= (int) $pkg['days'] ?>"
                      data-basis="<?= drade_h((string) $pkg['basis']) ?>"
                      data-price="<?= (int) $pkg['price'] ?>"
                      <?= $oldPackage === (string) $pkg['id'] ? 'selected' : '' ?>><?= drade_h($pkg['label']) ?></option>
            <?php endforeach; ?>
          <?php endforeach; ?>
        </select>
      </label>
      <p class="help full-width">Packages are fixed-duration and set the end date automatically. Only packages available for the chosen space can be selected.</p>

      <label>Start date
        <input type="date" name="start_date" required min="<?= drade_h($today) ?>" value="<?= drade_h($val($old, 'start_date')) ?>" data-cb-start>
      </label>
      <label>End date (inclusive)
        <input type="date" name="end_date" required min="<?= drade_h($today) ?>" value="<?= drade_h($val($old, 'end_date')) ?>" data-cb-end>
      </label>
      <p class="help full-width" data-cb-range-note>
        Both dates are inclusive. Training and outdoor spaces are booked for the whole day; the workspace is per seat, per day.
        A package fixes the duration, so the end date is set from it.
      </p>

      <label>Guests / seats
        <input type="number" name="guests" min="1" max="500" step="1" inputmode="numeric" required value="<?= $oldGuests ?>" data-cb-guests>
      </label>
      </div></fieldset>
      <fieldset><legend>Customer details</legend>
      <div class="create-booking-fields">
      <label>Customer name
        <input type="text" name="name" maxlength="100" required value="<?= drade_h($val($old, 'name')) ?>">
      </label>
      <label>Customer email
        <input type="email" name="email" maxlength="150" required value="<?= drade_h($val($old, 'email')) ?>">
      </label>
      <label>Customer phone
        <input type="tel" name="phone" maxlength="35" value="<?= drade_h($val($old, 'phone')) ?>">
      </label>
      <label>Purpose of booking
        <select name="purpose" required>
          <option value="">Select purpose</option>
          <?php foreach ($purposes as $space => $options): ?>
            <optgroup label="<?= drade_h(ucfirst($space)) ?>" data-purpose-space="<?= drade_h($space) ?>">
              <?php foreach ($options as $purpose): ?>
                <option value="<?= drade_h($purpose) ?>"<?= $oldVenue === $space && $val($old, 'purpose') === $purpose ? ' selected' : '' ?>><?= drade_h($purpose) ?></option>
              <?php endforeach; ?>
            </optgroup>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="full-width">Notes
        <textarea name="notes" rows="3" maxlength="2000"><?= drade_h($val($old, 'notes')) ?></textarea>
      </label>

      </div></fieldset>
      <fieldset><legend>Pricing &amp; discount</legend>
      <div class="create-booking-fields">
      <div class="full-width cb-quote" data-cb-quote aria-live="polite">
        <p class="cb-quote-status" data-cb-quote-status>Choose a space and dates to see the itemised quote.</p>
        <dl class="cb-quote-lines" data-cb-quote-lines hidden>
          <dt>Space</dt><dd data-cb-line-space>&mdash;</dd>
          <dt>Dates</dt><dd data-cb-line-dates>&mdash;</dd>
          <dt>Duration</dt><dd data-cb-line-duration>&mdash;</dd>
          <dt>Package</dt><dd data-cb-line-package>&mdash;</dd>
          <dt>Daily equivalent</dt><dd data-cb-line-daily>&mdash;</dd>
          <dt>Package savings</dt><dd data-cb-line-savings>&mdash;</dd>
          <dt>Estimated total</dt><dd class="cb-quote-total" data-cb-line-total>&mdash;</dd>
        </dl>
        <p class="help" data-cb-quote-footnote hidden>The server confirms the final amount when you save; this estimate never overrides it.</p>
      </div>
      <label>Discount type
        <select name="discount_type" data-cb-discount-type>
          <option value="none"<?= $oldType === 'none' ? ' selected' : '' ?>>No discount (full price)</option>
          <option value="percent"<?= $oldType === 'percent' ? ' selected' : '' ?>>Percent off</option>
          <option value="fixed"<?= $oldType === 'fixed' ? ' selected' : '' ?>>Fixed amount off (NGN)</option>
        </select>
      </label>
      <label>Discount value
        <input type="text" name="discount_value" inputmode="decimal" maxlength="12" placeholder="e.g. 10 or 5000" value="<?= drade_h($val($old, 'd_value')) ?>" data-cb-discount-value>
      </label>
      <p class="help full-width" data-cb-discount-help>Percent: 0&ndash;100. Fixed: naira off the price, capped at the price. Leave blank for full price.</p>
      <label class="full-width" data-cb-reason-wrap>Discount reason
        <input type="text" name="discount_reason" maxlength="160" value="<?= drade_h($val($old, 'd_reason')) ?>" data-cb-discount-reason>
      </label>
      <p class="help full-width" data-cb-reason-help>Recorded for the audit trail; required when a discount is applied.</p>
      </div></fieldset>
      <div class="create-booking-actions"><a class="btn btn-outline" href="dashboard.php">Cancel</a><button class="btn" type="submit" data-cb-submit>Create booking</button></div>
    </form>
  </section>
</div>
