<?php
// ---- GET: load flash + old form values, render -----------------------------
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
$venues    = drade_available_venues();
$today     = (new DateTimeImmutable('today'))->format('Y-m-d');
$purposes = [
    'training' => ['Professional training', 'Seminar / workshop', 'Conference / presentation', 'Business meeting', 'Capacity-building programme', 'Other'],
    'workspace' => ['Remote work', 'Studying / reading', 'Freelance work', 'Quiet desk work', 'Small study group', 'Other'],
    'outdoor' => ['Small party / celebration', 'Get-together', 'Outdoor business meeting', 'Outdoor training', 'Networking event', 'Other'],
];


?>

<div class="settings-panel">
  <section class="panel-card">
    <h2 class="panel-card-title">Create discounted booking</h2>
    <p class="settings-note">
      Creates a booking on the customer&rsquo;s behalf as <strong>confirmed</strong> with a
      <?= (int) max(1, (int) drade_setting('payments_hold_expiry_hours', '24')) ?>-hour payment hold.
      The price is fixed per space; you only enter a discount. After saving you generate the payment link.
    </p>

    <?php if ($flashError !== ''): ?>
      <div class="notice error" role="alert"><?= drade_h($flashError) ?></div>
    <?php endif; ?>

    <form method="post" action="create-booking.php" class="create-booking-form">
      <?= drade_csrf_field() ?>
      <fieldset><legend>Space &amp; schedule</legend>
      <div class="create-booking-fields">
      <label>Space
        <select name="venue" required>
          <option value="">Choose a space</option>
          <?php foreach ($venues as $v): ?>
            <option value="<?= drade_h((string) $v['key']) ?>"<?= $val($old, 'venue') === (string) $v['key'] ? ' selected' : '' ?>>
              <?= drade_h((string) $v['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </label>

      <label>Date
        <input type="date" name="date" required min="<?= drade_h($today) ?>" value="<?= drade_h($val($old, 'date')) ?>">
      </label>

      <label>Start time
        <input type="time" name="start" required value="<?= drade_h($val($old, 'start')) ?>">
      </label>
      <label>End time
        <input type="time" name="end" required value="<?= drade_h($val($old, 'end')) ?>">
      </label>

      <label>Number of guests
        <input type="number" name="guests" min="1" max="500" step="1" inputmode="numeric" required value="<?= $oldGuests ?>">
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
                <option value="<?= drade_h($purpose) ?>"<?= $val($old, 'venue') === $space && $val($old, 'purpose') === $purpose ? ' selected' : '' ?>><?= drade_h($purpose) ?></option>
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
      <label>Discount type
        <select name="discount_type">
          <option value="none"<?= $oldType === 'none' ? ' selected' : '' ?>>No discount (full price)</option>
          <option value="percent"<?= $oldType === 'percent' ? ' selected' : '' ?>>Percent off</option>
          <option value="fixed"<?= $oldType === 'fixed' ? ' selected' : '' ?>>Fixed amount off (NGN)</option>
        </select>
      </label>
      <label>Discount value
        <input type="text" name="discount_value" inputmode="decimal" maxlength="12" placeholder="e.g. 10 or 5000" value="<?= drade_h($val($old, 'd_value')) ?>">
      </label>
      <p class="help full-width">Percent: 0&ndash;100. Fixed: naira off the price, capped at the price. Leave blank for full price.</p>
      <label class="full-width">Discount reason
        <input type="text" name="discount_reason" maxlength="160" value="<?= drade_h($val($old, 'd_reason')) ?>">
      </label>
      <p class="help full-width">Recorded for the audit trail; required when a discount is applied.</p>
      </div></fieldset>
      <div class="create-booking-actions"><a class="btn btn-outline" href="dashboard.php">Cancel</a><button class="btn" type="submit">Create booking</button></div>
    </form>
  </section>
</div>
