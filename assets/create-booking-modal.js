(() => {
  const dialog = document.getElementById('create-booking-dialog');
  if (!dialog) return;
  const venue = dialog.querySelector('[name="venue"]');
  const purpose = dialog.querySelector('[name="purpose"]');
  // Build actual native options instead of hiding optgroups, which some
  // browser select popups do not refresh reliably inside a dialog.
  const choices = new Map(Array.from(purpose.querySelectorAll('[data-purpose-space]'), group => [
    group.dataset.purposeSpace,
    Array.from(group.querySelectorAll('option'), option => ({ value: option.value, label: option.textContent }))
  ]));
  function updatePurposes() {
    const previous = purpose.value;
    const options = choices.get(venue.value) || [];
    const placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.textContent = options.length ? 'Select purpose' : 'Choose a space first';
    purpose.replaceChildren(placeholder);
    options.forEach(choice => {
      const option = document.createElement('option');
      option.value = choice.value;
      option.textContent = choice.label;
      purpose.append(option);
    });
    purpose.disabled = options.length === 0;
    purpose.value = options.some(option => option.value === previous) ? previous : '';
  }
  venue.addEventListener('change', updatePurposes);
  updatePurposes();

  // ---- Package / range / quote interaction (admin manual bookings) ---------
  // Prices are NEVER computed here: the pricing endpoint runs the same
  // server-authoritative drade_quote() the public checkout uses. This layer
  // only (a) derives the end date from a package duration, (b) disables the
  // manual discount when a package is selected (no stacking) and (c) renders
  // the itemised quote/clear errors returned by the server.
  wireQuote(dialog.querySelector('[data-create-booking]'), dialog);

  const trigger = document.createElement('button');
  trigger.type = 'button';
  trigger.className = 'btn';
  trigger.textContent = 'Create booking';
  trigger.setAttribute('aria-haspopup', 'dialog');
  trigger.setAttribute('aria-controls', dialog.id);
  const toolbar = document.querySelector('.toolbar') || document.querySelector('.dashboard');
  toolbar.prepend(trigger);
  trigger.addEventListener('click', () => dialog.showModal());
  dialog.querySelector('[data-close-create]')?.addEventListener('click', () => dialog.close());
  const cancel = dialog.querySelector('.create-booking-actions a');
  if (cancel) cancel.addEventListener('click', event => {
    event.preventDefault();
    dialog.close();
  });
  dialog.addEventListener('close', () => trigger.focus());
  if (new URLSearchParams(window.location.search).get('create') === '1') dialog.showModal();

  function wireQuote(panel, form) {
    if (!panel) return;
    const packages = safeJson(panel.dataset.packages) || {};
    const venues = safeJson(panel.dataset.venues) || {};
    const venueSel = form.querySelector('[data-cb-venue]');
    const pkgSel = form.querySelector('[data-cb-package]');
    const startEl = form.querySelector('[data-cb-start]');
    const endEl = form.querySelector('[data-cb-end]');
    const guestsEl = form.querySelector('[data-cb-guests]');
    const dType = form.querySelector('[data-cb-discount-type]');
    const dValue = form.querySelector('[data-cb-discount-value]');
    const dReason = form.querySelector('[data-cb-discount-reason]');
    const reasonWrap = form.querySelector('[data-cb-reason-wrap]');
    const reasonHelp = form.querySelector('[data-cb-reason-help]');
    const discountHelp = form.querySelector('[data-cb-discount-help]');
    const submitBtn = form.querySelector('[data-cb-submit]');
    const statusEl = form.querySelector('[data-cb-quote-status]');
    const linesEl = form.querySelector('[data-cb-quote-lines]');
    const noteEl = form.querySelector('[data-cb-quote-footnote]');
    const line = name => form.querySelector('[data-cb-line-' + name + ']');
    const rangeNote = form.querySelector('[data-cb-range-note]');
    if (!venueSel || !pkgSel || !startEl || !endEl) return;

    const money = kobo => {
      if (kobo === null || kobo === undefined) return '—';
      return '₦' + (Number(kobo) / 100).toLocaleString('en-NG', { maximumFractionDigits: 2 });
    };
    const addDays = (iso, days) => {
      const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || '');
      if (!m) return '';
      const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3]));
      d.setUTCDate(d.getUTCDate() + days - 1);
      return d.toISOString().slice(0, 10);
    };
    const selectedPackage = () => {
      const opt = pkgSel.selectedOptions[0];
      if (!opt || !opt.value) return null;
      return { id: opt.value, label: opt.textContent, days: Number(opt.dataset.days || 0) };
    };
    const seatInfo = () => venues[venueSel.value] || null;

    let quoteTimer = 0;
    let lastQuote = null;

    function syncPackages() {
      const key = venueSel.value;
      let firstEnabled = null;
      Array.from(pkgSel.options).forEach(opt => {
        if (!opt.value) return;
        const matches = opt.dataset.forVenue === key;
        opt.hidden = !matches;
        opt.disabled = !matches;
        if (matches && !firstEnabled) firstEnabled = opt;
      });
      // Keep a server-preselected package when the venue matches, else reset.
      if (pkgSel.selectedOptions[0] && pkgSel.selectedOptions[0].disabled) {
        pkgSel.value = '';
      }
      if (!key || Object.keys(packages).length === 0) pkgSel.disabled = true;
      else pkgSel.disabled = !firstEnabled;
    }

    function syncGuests() {
      const info = seatInfo();
      if (info && info.based) {
        guestsEl.max = info.total;
        const max = Number(info.total || 1);
        if (Number(guestsEl.value) > max) guestsEl.value = String(max);
        guestsEl.setAttribute('aria-describedby', 'cb-guests-note');
      } else {
        guestsEl.max = 500;
      }
    }

    function syncPackageDates() {
      const pkg = selectedPackage();
      if (pkg) {
        startEl.required = true;
        if (startEl.value) endEl.value = addDays(startEl.value, pkg.days);
        endEl.readOnly = true;
        endEl.setAttribute('aria-readonly', 'true');
        endEl.title = 'Set automatically from the package duration (' + pkg.days + ' days).';
        if (rangeNote) rangeNote.textContent = 'This package covers ' + pkg.days + ' days from the start date (end date is inclusive and set automatically).';
      } else {
        endEl.readOnly = false;
        endEl.removeAttribute('aria-readonly');
        endEl.removeAttribute('title');
        if (rangeNote) rangeNote.textContent = 'Both dates are inclusive. Training and outdoor spaces are booked for the whole day; the workspace is per seat, per day. A package fixes the duration, so the end date is set from it.';
      }
    }

    function syncDiscountLock() {
      const pkg = selectedPackage();
      const locked = !!pkg;
      // No stacking: a package already carries its own catalogue discount.
      [dType, dValue, dReason].forEach(el => { if (el) el.disabled = locked; });
      if (reasonWrap) reasonWrap.hidden = locked;
      if (reasonHelp) reasonHelp.hidden = locked;
      if (locked) {
        dType.value = 'none';
        dValue.value = '';
        dReason.value = '';
        if (discountHelp) discountHelp.textContent = 'Manual discount is unavailable on package bookings: the package already includes its catalogue discount (no stacking).';
      } else if (discountHelp) {
        discountHelp.textContent = 'Percent: 0–100. Fixed: naira off the price, capped at the price. Leave blank for full price.';
      }
    }

    function renderQuote() {
      clearTimeout(quoteTimer);
      const key = venueSel.value;
      const start = startEl.value;
      const end = endEl.value || start;
      const pkg = selectedPackage();
      if (!key || !start) {
        statusEl.textContent = 'Choose a space and dates to see the itemised quote.';
        statusEl.className = 'cb-quote-status';
        linesEl.hidden = true;
        noteEl.hidden = true;
        if (submitBtn) submitBtn.disabled = false;
        return;
      }
      statusEl.textContent = 'Checking availability and price…';
      statusEl.className = 'cb-quote-status is-loading';
      quoteTimer = setTimeout(() => {
        const params = new URLSearchParams({
          venue: key,
          start_date: start,
          end_date: end,
          guests: String(Math.max(1, Number(guestsEl.value) || 1))
        });
        if (pkg) params.set('rate_id', pkg.id);
        fetch('../api/pricing.php?' + params.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
          .then(resp => resp.json().then(json => ({ status: resp.status, json })))
          .then(({ status, json }) => {
            lastQuote = null;
            if (!json || json.ok !== true || !json.quote) {
              const msg = (json && json.error) || 'The quote could not be checked.';
              statusEl.textContent = msg;
              statusEl.className = 'cb-quote-status is-error';
              linesEl.hidden = true;
              noteEl.hidden = true;
              if (submitBtn) submitBtn.disabled = false;
              return;
            }
            lastQuote = json.quote;
            const q = json.quote;
            if (q.end_date && q.start_date) endEl.value = q.end_date;
            if (pkg) syncPackageDates();
            const available = json.availability ? json.availability.available : true;
            const datesTxt = q.start_date === q.end_date ? q.start_date : q.start_date + ' → ' + q.end_date;
            line('space').textContent = (json.venue && json.venue.name) ? json.venue.name : key;
            line('dates').textContent = datesTxt;
            line('duration').textContent = q.days + (q.days === 1 ? ' day' : ' days') + ' (inclusive)';
            line('package').textContent = q.package_label
              ? q.package_label + ' · ' + q.duration_days + ' days'
              : 'None — daily rate';
            if (q.package_key) {
              const basis = q.billing_basis === 'per_seat' ? 'per seat' : 'flat';
              line('daily').textContent = money(q.nightly_total_kobo) + ' at daily rate';
              line('savings').textContent = (q.savings_kobo > 0 ? '−' + money(q.savings_kobo) : 'None');
              line('package').textContent = q.package_label + ' · ' + q.duration_days + ' days · ' + money(q.package_price_kobo) + ' ' + basis;
            } else {
              line('daily').textContent = money(q.nightly_total_kobo);
              line('savings').textContent = 'None (no package)';
            }
            line('total').textContent = money(q.total_kobo);
            linesEl.hidden = false;
            noteEl.hidden = false;
            if (!available) {
              const reason = json.availability && json.availability.conflict_date
                ? ' Conflicting date: ' + json.availability.conflict_date + '.'
                : '';
              statusEl.textContent = 'Not available for those dates.' + reason;
              statusEl.className = 'cb-quote-status is-error';
            } else if (lastQuote && q.package_key) {
              statusEl.textContent = 'Available. Package selected — manual discount is disabled.';
              statusEl.className = 'cb-quote-status is-ok';
            } else {
              statusEl.textContent = 'Available.';
              statusEl.className = 'cb-quote-status is-ok';
            }
            // Disable submit only on a server availability rejection; validation
            // (empty fields etc.) is still handled by the browser and the server.
            if (submitBtn) submitBtn.disabled = !available;
          })
          .catch(() => {
            statusEl.textContent = 'The quote could not be checked. Please try again.';
            statusEl.className = 'cb-quote-status is-error';
            if (submitBtn) submitBtn.disabled = false;
          });
      }, 250);
    }

    venueSel.addEventListener('change', () => { syncPackages(); syncGuests(); syncPackageDates(); syncDiscountLock(); renderQuote(); });
    pkgSel.addEventListener('change', () => { syncPackageDates(); syncDiscountLock(); renderQuote(); });
    startEl.addEventListener('change', () => { syncPackageDates(); renderQuote(); });
    endEl.addEventListener('change', () => { if (!endEl.readOnly) renderQuote(); });
    guestsEl.addEventListener('change', () => { syncGuests(); renderQuote(); });

    syncPackages();
    syncGuests();
    syncPackageDates();
    syncDiscountLock();
    renderQuote();
  }

  function safeJson(raw) {
    if (!raw) return null;
    try { return JSON.parse(raw); } catch (_) { return null; }
  }
})();
