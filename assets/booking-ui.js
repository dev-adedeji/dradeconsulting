// Drade Consulting - shared booking UI (popup + reserve.php), no framework.
//
// Keeps the package / date-range controls, the server-authoritative quote line
// and the api/create-booking.php submit in one place so the site-wide popup
// (site.js) and the standalone booking page (booking.js) render identically.
//
// Contract (see api/pricing.php and api/create-booking.php):
//   GET  api/pricing.php?venue=&start_date=&end_date=&rate_id=&guests=
//   POST api/create-booking.php { venue, start_date, end_date, rate_id,
//                                 guests, name, email, phone, purpose, notes,
//                                 website, consent, csrf }
//
// This module only ever DISPLAYS server numbers; it never submits a total.
(() => {
  'use strict';
  if (window.DradeBookingUI) return;

  const DAY_MS = 86400000;
  const MAX_RANGE_DAYS = 180;

  const toIso = (d) => {
    const t = new Date(d.getTime() - d.getTimezoneOffset() * 60000);
    return t.toISOString().slice(0, 10);
  };
  const todayString = () => toIso(new Date());
  // Parse 'YYYY-MM-DD' as a local calendar date (no UTC drift).
  const parseIso = (s) => {
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(s || ''));
    if (!m) return null;
    const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
    return Number.isNaN(d.getTime()) ? null : d;
  };
  const addDays = (iso, n) => {
    const d = parseIso(iso);
    if (!d) return '';
    d.setDate(d.getDate() + n);
    return toIso(d);
  };
  // Inclusive day count (matches drade_inclusive_range()).
  const inclusiveDays = (start, end) => {
    const s = parseIso(start);
    const e = parseIso(end);
    if (!s || !e || e < s) return 0;
    return Math.round((e - s) / DAY_MS) + 1;
  };
  const lastDay = (start, days) => addDays(start, Math.max(1, days) - 1);

  // Whole naira uses no decimals; fractional naira keeps two.
  function formatNaira(amountNgn) {
    amountNgn = Number(amountNgn) || 0;
    const whole = Math.abs(amountNgn - Math.round(amountNgn)) < 0.005;
    return 'â‚¦' + Number(whole ? Math.round(amountNgn) : amountNgn).toLocaleString('en-NG', whole ? { maximumFractionDigits: 0 } : { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  const koboToLabel = (kobo) => formatNaira((Number(kobo) || 0) / 100);

  const durationLabel = (days) => (days === 1 ? '1 day' : days + ' days');

  const FREE_OPTION = { value: '', rateId: '', key: 'daily', label: 'Daily booking', days: 0, priceKobo: 0, basis: 'daily', savingsKobo: 0, durationText: '' };

  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }

  function hashString(value) {
    let h = 0;
    const s = String(value || '');
    for (let i = 0; i < s.length; i++) h = (h * 31 + s.charCodeAt(i)) | 0;
    return h === 0 ? 0 : h;
  }

  function venueMeta(key, meta) {
    return (meta && meta[key]) || { name: key, fullDay: key !== 'workspace', seats: key === 'workspace', purposes: [] };
  }

  function wire({ root, meta, onRequest, onError }) {
    if (!root) return null;
    const f = {
      form: root.querySelector('form'),
      venue: root.querySelector('[data-field="venue"]'),
      csrf: root.querySelector('input[name="csrf"]'),
      start: root.querySelector('[data-field="start-date"]'),
      end: root.querySelector('[data-field="end-date"]'),
      pkg: root.querySelector('[data-field="package"]'),
      rate: root.querySelector('[data-field="rate-id"]'),
      guests: root.querySelector('[data-field="guests"]'),
      guestLabel: root.querySelector('[data-label="guests"]'),
      endLabel: root.querySelector('[data-name="end-label"]'),
      startHint: root.querySelector('[data-name="start-hint"]'),
      endHint: root.querySelector('[data-name="end-hint"]'),
      summary: root.querySelector('[data-role="summary"]'),
      submit: root.querySelector('[data-role="submit"]') || root.querySelector('button[type="submit"]'),
      feedback: root.querySelector('[class*="booking-feedback"]')
    };
    if (!f.form || !f.venue) return null;

    const state = {
      venue: (f.venue && f.venue.value) || 'training',
      package: '',
      packages: [],
      options: [FREE_OPTION],
      endTouched: false,
      requestSeq: 0,
      lastQuote: null,
      lastError: '',
      // Pages with visible mirror inputs (popup) set this after wiring.
      onChange: null
    };

    function changed() {
      if (typeof state.onChange === 'function') state.onChange();
    }

    function guestsValue() {
      const n = Math.floor(Number(f.guests && f.guests.value) || 0);
      return n;
    }

    function selectedOption() {
      return state.options.find(o => o.value === state.package) || FREE_OPTION;
    }

    function venueIsSeat() {
      return !!f.guests;
    }

    function expectedEnd() {
      const start = f.start ? f.start.value : '';
      if (!start) return '';
      const opt = selectedOption();
      return opt.days > 0 ? lastDay(start, opt.days) : start;
    }

    function syncEnd(force) {
      if (!f.end) return;
      if (force || !state.endTouched) {
        const want = expectedEnd();
        if (want) f.end.value = want;
      }
      const opt = selectedOption();
      f.end.min = (f.start && f.start.value) || todayString();
      if (f.endLabel) f.endLabel.textContent = opt.days > 0 ? 'End date (set by package)' : 'End date';
    }

    function applyClients() {
      if (f.start && f.end && f.start.value && f.end.value) {
        const s = parseIso(f.start.value);
        const e = parseIso(f.end.value);
        if (s && e && e < s) {
          f.end.value = f.start.value;
          state.endTouched = false;
        }
      }
    }

    function syncRangeHints() {
      const start = f.start ? f.start.value : '';
      const end = f.end ? f.end.value : '';
      const days = start ? inclusiveDays(start, end || start) : 0;
      const opt = selectedOption();
      const label = venueMeta(state.venue, meta).fullDay
        ? 'Full day'
        : (guestsValue() + (guestsValue() === 1 ? ' seat' : ' seats'));
      if (f.guestLabel) f.guestLabel.textContent = label;
      if (f.startHint) {
        f.startHint.textContent = opt.days > 0
          ? 'Begins this package (end date is set automatically).'
          : (days > 0 ? 'Inclusive first day of your booking.' : 'Inclusive first day of your booking.');
      }
      if (f.endHint) {
        f.endHint.textContent = days > 0 ? (days === 1 ? '1 day total.' : days + ' days total, inclusive.') : '';
      }
    }

    // Keep the visible end date visually locked while a package sets its length.
    function syncEndLock() {
      const view = f.end && f.end.__endView;
      if (view) { const locked = selectedOption().days > 0; view.toggleAttribute('aria-readonly', locked); view.classList.toggle('is-package-locked', locked); }
    }

    function renderPackages(packages) {
      if (!f.pkg) return;
      const previous = state.package;
      state.packages = Array.isArray(packages) ? packages : [];
      state.options = [FREE_OPTION].concat(state.packages.map(p => ({
        value: String(p.rate_id ?? p.id ?? ''),
        rateId: String(p.rate_id ?? p.id ?? ''),
        key: String(p.package_key || ''),
        label: String(p.label || 'Package'),
        days: Number(p.duration_days) || 1,
        priceKobo: Number(p.price_kobo) || 0,
        basis: String(p.billing_basis || 'flat'),
        savingsKobo: Number(p.savings_kobo) || 0,
        durationText: (Number(p.duration_days) || 1) + (Number(p.duration_days) === 1 ? ' day' : ' days')
      })));
      f.pkg.replaceChildren();
      state.options.forEach(opt => {
        const optEl = document.createElement('option');
        optEl.value = opt.value;
        if (opt.value === '') {
          optEl.textContent = venueMeta(state.venue, meta).fullDay ? 'Daily booking (1 day or a custom range)' : 'Daily booking (per seat, per day)';
        } else {
          const price = koboToLabel(opt.priceKobo);
          const savings = opt.savingsKobo > 0 ? ' Â· save ' + koboToLabel(opt.savingsKobo) : '';
          optEl.textContent = opt.label + ' Â· ' + opt.durationText + ' Â· ' + price + (opt.basis === 'per_seat' ? ' per seat' : ' flat') + savings;
        }
        f.pkg.append(optEl);
      });
      const stillThere = state.options.some(o => o.value === previous);
      state.package = stillThere ? previous : '';
      f.pkg.value = state.package;
      if (f.rate) f.rate.value = selectedOption().rateId;
      const pkgField = f.pkg.closest('[data-field="package-wrap"]') || f.pkg.closest('label');
      if (pkgField) pkgField.hidden = state.options.length <= 1;
    }

    function renderSummary(quote) {
      if (!f.summary) return;
      f.summary.replaceChildren();
      if (!quote) return;

      const head = el('span', 'booking-quote-head');
      const price = el('b', '', koboToLabel(quote.total_kobo));
      let basis;
      if (quote.package_key) {
        basis = quote.billing_basis === 'per_seat' ? ' package for ' + guestsValue() + (guestsValue() === 1 ? ' seat' : ' seats') : ' package total';
      } else if (venueMeta(state.venue, meta).seats) {
        basis = ' for ' + guestsValue() + (guestsValue() === 1 ? ' seat' : ' seats');
      } else {
        basis = ' for the hall';
      }
      head.append(price, document.createTextNode(basis + ' Â· ' + durationLabel(Number(quote.days) || 1) + ' (inclusive)'));
      f.summary.append(head);

      const range = quote.start_date === quote.end_date
        ? (quote.start_date || '')
        : (quote.start_date + ' â†’ ' + quote.end_date);
      if (range) f.summary.append(el('span', 'booking-quote-meta', range));

      const chips = el('span', 'booking-quote-chips');
      if (quote.full_day) chips.append(el('span', 'booking-chip', 'Full day'));
      if (quote.package_key) {
        chips.append(el('span', 'booking-chip booking-chip-package', 'Package'));
        if (Number(quote.savings_kobo) > 0) {
          chips.append(el('span', 'booking-chip booking-chip-savings', 'Save ' + koboToLabel(quote.savings_kobo) + ' vs daily'));
        }
        f.summary.append(chips);
        f.summary.append(el('span', 'booking-quote-days',
          (quote.package_label || 'Package') + ' Â· ' + durationLabel(Number(quote.package_days) || Number(quote.days) || 1)
          + ' Â· ' + (quote.billing_basis === 'per_seat' ? 'per seat' : 'flat')));
      } else {
        if (venueMeta(state.venue, meta).seats) chips.append(el('span', 'booking-chip', 'Per seat, per day'));
        f.summary.append(chips);
      }
    }

    function renderError(message) {
      if (!f.summary) return;
      f.summary.replaceChildren();
      if (message) f.summary.append(el('span', 'booking-quote-note', message));
    }

    async function loadQuote() {
      const start = f.start ? f.start.value : '';
      const effectiveStart = start || todayString();
      if (f.start && !f.start.value) f.start.value = effectiveStart;
      // Package end dates are derived on the controller fields before quoting.
      syncEndLock();
      applyClients();
      syncRangeHints();
      const end = (f.end && f.end.value) || effectiveStart;
      const opt = selectedOption();
      const guests = Math.max(1, guestsValue());
      const seq = ++state.requestSeq;
      let url = 'api/pricing.php?venue=' + encodeURIComponent(state.venue)
        + '&start_date=' + encodeURIComponent(effectiveStart)
        + '&end_date=' + encodeURIComponent(end)
        + '&guests=' + encodeURIComponent(String(guests));
      if (opt.rateId) url += '&rate_id=' + encodeURIComponent(opt.rateId);
      if (f.summary) f.summary.replaceChildren(el('span', 'booking-quote-note is-loading', 'Checking availability and priceâ€¦'));
      try {
        const res = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const out = await res.json().catch(() => null);
        if (seq !== state.requestSeq) return;
        if (res.status === 429) {
          state.lastError = 'Availability checks are temporarily limited. Please wait a few minutes and try again.';
          renderError(state.lastError);
          return;
        }
        if (!res.ok || !out) {
          if (out && out.error) { state.lastError = String(out.error); renderError(state.lastError); }
          else { state.lastError = 'Price and availability could not be checked. Please try again.'; renderError(state.lastError); }
          return;
        }
        if (Array.isArray(out.packages)) {
          // Re-render only when the package set actually changed; re-rendering
          // on every quote would reset the user's current package selection.
          const list = out.packages.map(p => ({
            value: String(p.id),
            rate_id: p.id,
            package_key: p.package_key,
            label: p.label,
            duration_days: p.duration_days,
            price_kobo: p.price_kobo,
            billing_basis: p.billing_basis,
            savings_kobo: Number(p.savings_kobo) || 0
          }));
          const signature = (arr) => arr.map(o => o.value + ':' + o.days + ':' + o.priceKobo + ':' + o.label).join('|');
          if (!state.packages.length || signature(list) !== signature(state.options)) renderPackages(list);
        }
        if (out.ok !== true || !out.quote) {
          state.lastError = String(out.error || 'This selection is not available.');
          renderError(state.lastError);
          state.lastQuote = null;
          return;
        }
        state.lastError = '';
        state.lastQuote = out.quote;
        renderSummary(out.quote);
      } catch (err) {
        if (seq !== state.requestSeq) return;
        state.lastError = 'Network error while checking price. Please try again.';
        renderError(state.lastError);
      }
    }

    async function loadPackages() {
      const seq = ++state.requestSeq;
      try {
        const res = await fetch('api/pricing.php?venue=' + encodeURIComponent(state.venue), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const out = await res.json().catch(() => null);
        if (seq !== state.requestSeq) return;
        if (!res.ok || !out || !Array.isArray(out.packages)) return;
        const list = out.packages.map(p => ({
          value: String(p.id),
          rate_id: p.id,
          package_key: p.package_key,
          label: p.label,
          duration_days: p.duration_days,
          price_kobo: p.price_kobo,
          billing_basis: p.billing_basis,
          savings_kobo: 0
        }));
        renderPackages(list);
      } catch (err) { /* keep the daily option */ }
    }

    function selectVenue(key) {
      if (!key) return;
      state.venue = key;
      if (f.venue) f.venue.value = key;
      const m = venueMeta(key, meta);
      // Non-workspace is always full-day; workspace stays per seat/day.
      if (f.guests) {
        f.guests.max = m.seats ? String(m.maxSeats || 500) : '500';
        if (!m.seats) f.guests.value = String(Math.max(1, Math.min(500, Number(f.guests.value) || 1)));
      }
      const guestField = f.guests ? f.guests.closest('[data-field="guests-wrap"]') || f.guests.closest('label') : null;
      if (guestField) guestField.hidden = false; // headcount still collected for non-seat venues
      state.package = '';
      if (f.rate) f.rate.value = '';
      state.endTouched = false;
      renderPackages([]);
      if (f.pkg) f.pkg.value = '';
      syncRangeHints();
      loadPackages().then(loadQuote);
    }

    function reset() {
      state.package = '';
      state.endTouched = false;
      state.lastQuote = null;
      state.lastError = '';
      if (f.rate) f.rate.value = '';
      if (f.end) f.end.value = '';
      syncEnd(true);
      syncRangeHints();
      changed();
    }

    function payload() {
      if (!f.form) return {};
      const out = {};
      new FormData(f.form).forEach((v, k) => { if (!/_display$/.test(k)) out[k] = v; });
      out.consent = !!out.consent;
      if (f.rate && !out.rate_id) out.rate_id = f.rate.value || '';
      if (f.start) out.start_date = f.start.value || out.start_date || '';
      if (f.end) out.end_date = f.end.value || out.end_date || '';
      return out;
    }

    function selectPackage(value) {
      const found = state.options.find(o => o.key === value || o.value === String(value));
      state.package = found ? found.value : '';
      if (f.pkg) f.pkg.value = state.package;
      if (f.rate) f.rate.value = found ? found.rateId : '';
      state.endTouched = false;
      syncEnd(true);
      loadQuote();
      changed();
    }

    function setStart(date) {
      if (!f.start) return;
      f.start.value = date || todayString();
      state.endTouched = false;
      syncEnd(true);
    }

    function validate() {
      const values = payload();
      const start = String(values.start_date || '');
      const end = String(values.end_date || '');
      if (!start) return 'Please choose your start date.';
      if (start < todayString()) return 'Please choose today or a future date.';
      if (!end || end < start) return 'The end date must be on or after the start date.';
      if (inclusiveDays(start, end) > MAX_RANGE_DAYS) return 'A booking can span at most ' + MAX_RANGE_DAYS + ' days.';
      if (Number(values.guests) < 1) return 'Please enter the expected number of people.';
      if (!values.consent) return 'Please accept the privacy terms to continue.';
      if (state.lastError) return state.lastError;
      return '';
    }

    function focusFirst() {
      const target = f.pkg && !f.pkg.closest('[hidden]') ? f.pkg : f.start;
      if (target) target.focus();
    }

    // Hook the page's visible mirror input (popup/reserve) so it can show the
    // package-locked end date as read-only without disabling date picking.
    function bindEndView(view) {
      if (!view || !f.end) return;
      f.end.__endView = view;
      syncEndLock();
    }

    // Bind the visible start/end pickers. Programmatic changes (reset, package
    // auto-end, venue switch) are quoted through syncFromViews() by the page;
    // direct field assignment is picked up because the quote reads these
    // hidden fields which mirror() keeps current.
    function bindStartView(view) {
      if (!view || !f.start) return;
      f.start.__startView = view;
    }

    // The page owns a pair of VISIBLE date inputs (start_date_display /
    // end_date_display) that mirror the hidden API fields. Those visible inputs
    // are the only user-facing event source: bound here once so start changes,
    // package auto-end and seat edits always quote, whether the page mirrors via
    // its own listeners or through state.onChange (page listeners fire first).
    // Hidden fields are fed via setDates() WITHOUT dispatching input events, so
    // a mirroring page cannot re-enter the quote loop.
    function bindViews(startView, endView) {
      bindStartView(startView);
      bindEndView(endView);
      if (startView) {
        startView.min = todayString();
        const onStart = () => {
          if (f.start) f.start.value = startView.value;
          if (endView) endView.min = startView.value || todayString();
          state.endTouched = false;
          loadQuote();
          changed();
        };
        startView.addEventListener('input', onStart);
        startView.addEventListener('change', onStart);
      }
      if (endView) {
        const onEnd = () => {
          if (selectedOption().days > 0) {
            // A package fixes the end; re-assert it and re-quote.
            syncEnd(true);
            changed();
            loadQuote();
            return;
          }
          if (endView.value && endView.value < endView.min) endView.value = endView.min;
          if (f.end) f.end.value = endView.value;
          state.endTouched = true;
          loadQuote();
        };
        endView.addEventListener('input', onEnd);
        endView.addEventListener('change', onEnd);
      }
      if (f.guests) f.guests.addEventListener('input', () => {
        syncRangeHints();
        changed();
        // Seat count changes a per-seat package total: always re-quote.
        loadQuote();
      });
      if (f.pkg) f.pkg.addEventListener('change', () => selectPackage(f.pkg.value));
    }

    // Programmatic date changes (package auto-end, reset, venue switch). Keeps
    // hidden fields and visible mirrors in step without firing page-listener
    // feedback; the caller decides whether to quote.
    function setDates(start, end) {
      if (f.start && start !== undefined && start !== null) f.start.value = start;
      if (f.end && end !== undefined && end !== null) f.end.value = end;
      const sv = f.start && f.start.__startView;
      const ev = f.end && f.end.__endView;
      if (sv) { sv.value = f.start.value; sv.min = todayString(); }
      if (ev) { ev.value = f.end.value || ''; ev.min = (f.start && f.start.value) || todayString(); }
    }

    // Packages are venue-static; load the initial venue's list up front so the
    // select is populated before the first quote (which may re-render it).
    loadPackages();

    return {
      fields: f,
      state,
      selectVenue,
      reset,
      payload,
      validate,
      selectPackage,
      setStart,
      setDates,
      bindViews,
      bindEndView,
      bindStartView,
      reload: loadQuote,
      focusFirst
    };
  }

  function paymentUrl(data) {
    if (!data) return '';
    return data.payment_url || data.authorization_url || '';
  }

  window.DradeBookingUI = {
    wire,
    formatNaira,
    koboToLabel,
    todayString,
    addDays,
    inclusiveDays,
    paymentUrl,
    hashString
  };
})();

