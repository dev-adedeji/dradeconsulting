// Shared public booking controls for the popup and reserve.php.
// Pricing and availability come from api/pricing.php.
(() => {
  'use strict';

  const MAX_RANGE_DAYS = 180;
  const DAY_MS = 86400000;
  const bookingDay = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Africa/Lagos' });
  const displayDay = new Intl.DateTimeFormat('en-NG', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
  const today = () => bookingDay.format(new Date());
  const dateLabel = (date) => displayDay.format(new Date(date));
  const duration = (days) => days + (days === 1 ? ' day' : ' days');
  const addDays = (date, days) => new Date(Date.parse(date) + days * DAY_MS).toISOString().slice(0, 10);
  const money = (kobo) => {
    const fractionDigits = kobo % 100 === 0 ? 0 : 2;
    return '\u20A6' + (kobo / 100).toLocaleString('en-NG', { minimumFractionDigits: fractionDigits, maximumFractionDigits: fractionDigits });
  };

  function element(tag, className, text) {
    const node = document.createElement(tag);
    node.className = className;
    node.textContent = text;
    return node;
  }

  function wire({ form }) {
    const field = (name) => form.querySelector('[data-field="' + name + '"]');
    const venue = field('venue');
    const rate = field('package');
    const start = field('start-date');
    const end = field('end-date');
    const guests = field('guests');
    const guestsWrap = guests.closest('label');
    const endHint = form.querySelector('[data-name="end-hint"]');
    const summary = form.querySelector('[data-role="summary"]');
    const packageWrap = rate.closest('label');
    let packages = [];
    let dailyEnd = '';
    let request;
    let timer;
    let quoteMessage = '';

    function syncDates() {
      const selected = packages.find(pkg => String(pkg.id) === rate.value);
      start.min = today();
      end.min = start.value || start.min;
      end.max = start.value ? addDays(start.value, MAX_RANGE_DAYS - 1) : '';
      end.readOnly = Boolean(selected);
      if (selected) {
        end.value = start.value ? addDays(start.value, Number(selected.duration_days) - 1) : '';
      } else {
        if (dailyEnd < end.min || (end.max && dailyEnd > end.max)) dailyEnd = '';
        end.value = start.value ? dailyEnd || start.value : '';
      }
      endHint.textContent = selected ? 'Set by the selected package.' : '';
    }

    function renderOptions(list, dailyPrice) {
      const current = rate.value;
      packages = list;
      const dailyUnit = venue.value === 'workspace' ? ' per seat per day' : ' per day';
      const dailyLabel = dailyPrice ? 'Daily booking \u00B7 ' + money(dailyPrice) + dailyUnit : 'Daily booking';
      const options = [new Option(dailyLabel, '')];
      for (const pkg of list) {
        const billing = pkg.billing_basis === 'per_seat' ? ' per seat' : ' total';
        const name = pkg.billing_basis === 'per_seat' ? pkg.label.replace(/\s*\(per seat\)$/i, '') : pkg.label;
        const label = name + ' \u00B7 ' + duration(Number(pkg.duration_days)) + ' \u00B7 ' + money(pkg.price_kobo) + billing;
        options.push(new Option(label, String(pkg.id)));
      }
      const unchanged = rate.options.length === options.length && options.every((option, index) =>
        option.value === rate.options[index].value && option.text === rate.options[index].text);
      if (!unchanged) {
        rate.replaceChildren(...options);
        rate.value = list.some(pkg => String(pkg.id) === current) ? current : '';
      }
      packageWrap.hidden = list.length === 0;
    }

    function renderQuote(out) {
      const quote = out.quote;
      const dates = quote.start_date === quote.end_date
        ? dateLabel(quote.start_date)
        : dateLabel(quote.start_date) + ' to ' + dateLabel(quote.end_date);
      const details = [
        quote.package_label || (quote.full_day ? 'Full-day booking' : 'Daily booking'),
        duration(Number(quote.days))
      ];
      if (venue.value === 'workspace') details.push(quote.guests + (Number(quote.guests) === 1 ? ' seat' : ' seats'));

      const head = element('div', 'booking-quote-head', 'Booking total ');
      head.append(element('b', '', money(quote.total_kobo)));
      summary.replaceChildren(
        head,
        element('span', 'booking-quote-meta', dates),
        element('span', 'booking-quote-meta', details.join(' \u00B7 '))
      );
      if (Number(quote.savings_kobo) > 0) {
        summary.append(element('span', 'booking-chip booking-chip-savings', 'Save ' + money(quote.savings_kobo) + ' vs daily'));
      }
      if (!out.available) {
        const conflict = out.availability?.conflict_date;
        const message = out.availability?.reason === 'seats' ? 'Not enough seats' : 'This space is unavailable';
        showMessage(message + (conflict ? ' on ' + dateLabel(conflict) : ' for these dates') + '. Choose another date or space.');
      }
    }

    function showMessage(message, retry = false) {
      quoteMessage = message;
      summary.replaceChildren(element('span', 'booking-quote-note', message));
      if (retry) {
        const button = element('button', 'booking-quote-retry', 'Check again');
        button.type = 'button';
        button.addEventListener('click', () => refresh());
        summary.append(button);
      }
    }

    function selectionError() {
      if (!start.value || start.value < today()) return 'Choose today or a future start date.';
      if (!end.value || end.value < start.value) return 'Choose an end date on or after your start date.';
      if (Date.parse(end.value) - Date.parse(start.value) >= MAX_RANGE_DAYS * DAY_MS) {
        return 'A booking can span at most ' + MAX_RANGE_DAYS + ' days.';
      }
      if (venue.value === 'workspace' && (!guests.value || !guests.validity.valid)) {
        return 'Enter a valid number of seats.';
      }
      return '';
    }

    async function loadQuote() {
      const controller = new AbortController();
      request = controller;
      const query = new URLSearchParams({
        venue: venue.value,
        start_date: start.value,
        end_date: end.value,
        guests: guests.value
      });
      if (rate.value) query.set('rate_id', rate.value);
      try {
        const res = await fetch('api/pricing.php?' + query, {
          headers: { Accept: 'application/json' },
          credentials: 'same-origin',
          signal: controller.signal
        });
        const out = await res.json().catch(() => null);
        if (controller.signal.aborted) return;
        if (!res.ok || !out?.ok || !out.quote) {
          const message = res.status === 429
            ? 'Too many availability checks. Wait a few minutes and try again.'
            : out?.error || 'Price and availability could not be checked.';
          showMessage(message, res.status === 429 || res.status >= 500 || !out);
          return;
        }
        if (Array.isArray(out.packages)) {
          const before = rate.value;
          renderOptions(out.packages, out.venue?.price_kobo);
          if (rate.value !== before) {
            refresh();
            return;
          }
        }
        if (venue.value === 'workspace' && out.seats_total) guests.max = String(out.seats_total);
        syncDates();
        quoteMessage = '';
        renderQuote(out);
      } catch (err) {
        if (!controller.signal.aborted) showMessage('Network error while checking availability.', true);
      }
    }

    function refresh(delay = 0) {
      request?.abort();
      window.clearTimeout(timer);
      const problem = selectionError();
      if (problem) {
        showMessage(problem);
        return;
      }
      quoteMessage = 'Checking availability and price\u2026';
      summary.replaceChildren(element('span', 'booking-quote-note is-loading', quoteMessage));
      if (delay) timer = window.setTimeout(loadQuote, delay);
      else loadQuote();
    }

    function selectVenue(key, { reset = false } = {}) {
      if (venue.value === key && !reset && start.value) return;
      if (reset || !start.value || start.value < today()) {
        start.value = today();
        dailyEnd = '';
      }
      const workspace = key === 'workspace';
      if (reset || venue.value !== key || !workspace) guests.value = '1';
      venue.value = key;
      guests.max = '500';
      guests.required = workspace;
      guestsWrap.hidden = !workspace;
      renderOptions([]);
      syncDates();
      refresh();
    }

    start.addEventListener('change', () => {
      syncDates();
      refresh();
    });
    end.addEventListener('change', () => {
      dailyEnd = end.value;
      refresh();
    });
    rate.addEventListener('change', () => {
      syncDates();
      refresh();
    });
    guests.addEventListener('input', () => refresh(250));
    for (const field of [start, end, rate, guests]) {
      field.addEventListener('change', () => {
        const feedback = form.querySelector('.booking-feedback');
        if (feedback?.classList.contains('error')) feedback.textContent = '';
      });
    }

    return {
      selectVenue,
      validate: () => selectionError() || quoteMessage
    };
  }

  window.DradeBookingUI = { wire };
})();
