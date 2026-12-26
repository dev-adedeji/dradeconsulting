// Drade Consulting - reserve.php booking form handler (no framework).
(() => {
  'use strict';
  const form = document.getElementById('reserveForm');
  if (!form) return;

  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const feedback = document.getElementById('reserveFeedback');
  const successBox = document.getElementById('reserveSuccess');
  const refEl = document.getElementById('reserveRef');
  const whatsapp = document.getElementById('reserveWhatsapp');
  const toast = document.getElementById('siteToast');
  const submitBtn = document.getElementById('reserveSubmit') || form.querySelector('button[type="submit"]');

  const venues = {
    training: { name: 'Training & Conference Hall', purposes: ['Professional training','Seminar / workshop','Conference / presentation','Business meeting','Capacity-building programme','Other'] },
    workspace: { name: 'Library & Shared Workspace', purposes: ['Remote work','Studying / reading','Freelance work','Quiet desk work','Small study group','Other'] },
    outdoor: { name: 'Outdoor Event & Garden Space', purposes: ['Small party / celebration','Get-together','Outdoor business meeting','Outdoor training','Networking event','Other'] }
  };
  // Start from the server-rendered space so ?space= preselects correctly.
  const venueInput = $('#reserveVenue');
  const state = { venue: (venueInput && venueInput.value) || 'training' };

  // Fixed price line: rendered from the read-only pricing endpoint.
  const priceEl = document.getElementById('reservePrice');
  const price = { kobo: 0, unit: 'day', seats: false, state: null, available: null, onRequest: false, rates: [] };

  // Whole naira uses no decimals; fractional naira keeps two.
  function formatNaira(amountNgn) {
    const whole = Math.abs(amountNgn - Math.round(amountNgn)) < 0.005;
    return '₦' + Number(whole ? Math.round(amountNgn) : amountNgn).toLocaleString('en-NG', whole ? { maximumFractionDigits: 0 } : { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  // Redraw from the cached quote so guests changes need no new request.
  function renderPrice() {
    if (!priceEl) return;
    priceEl.replaceChildren();
    if (price.onRequest) {
      const req = document.createElement('span'); req.className = 'booking-price-request'; req.textContent = 'Price on request — contact us';
      priceEl.append(req);
      return;
    }
    if (price.kobo <= 0) return;
    const main = document.createElement('span'); main.className = 'booking-price-main';
    main.textContent = formatNaira(price.kobo / 100) + (price.seats ? ' per seat per day' : ' per day');
    priceEl.append(main);
    if (price.seats) {
      // Workspace total follows the "Number of people" field.
      const guestInput = $('[name="guests"]', form);
      const seats = Math.max(0, Math.floor(Number(guestInput && guestInput.value) || 0));
      if (seats > 0) {
        const total = document.createElement('span'); total.className = 'booking-price-total';
        const strong = document.createElement('b'); strong.textContent = formatNaira((price.kobo / 100) * seats);
        total.append(strong, document.createTextNode(' total for ' + seats + (seats === 1 ? ' seat' : ' seats')));
        priceEl.append(total);
      }
    }
    if (price.state && price.available === false) {
      const note = document.createElement('span'); note.className = 'booking-price-note'; note.textContent = 'Not available on that date';
      priceEl.append(note);
    }
    // Workspace packages are informational only; daily booking is unchanged.
    if (price.seats && price.rates.length) {
      const guestInput = $('[name="guests"]', form);
      const seats = Math.max(0, Math.floor(Number(guestInput && guestInput.value) || 0));
      const block = document.createElement('div'); block.className = 'booking-price-packages';
      const heading = document.createElement('span'); heading.className = 'booking-price-packages-title'; heading.textContent = 'Workstation packages (per seat)';
      block.append(heading);
      price.rates.forEach(rate => {
        const row = document.createElement('span'); row.className = 'booking-price-package';
        const label = document.createElement('span'); label.className = 'booking-price-package-label'; label.textContent = rate.label;
        const amount = document.createElement('b'); amount.textContent = formatNaira((Number(rate.price_kobo) || 0) / 100);
        row.append(label, document.createTextNode(' '), amount);
        if (seats > 1) {
          row.append(document.createTextNode(' — ' + formatNaira(((Number(rate.price_kobo) || 0) / 100) * seats) + ' for ' + seats + ' seats'));
        }
        block.append(row);
      });
      const packageNote = document.createElement('span'); packageNote.className = 'booking-price-packages-note'; packageNote.textContent = 'Contact us to book a package.';
      block.append(packageNote);
      priceEl.append(block);
    }
  }

  // Submit is disabled only for "price on request"; failures keep it enabled.
  function setOnRequest(on) {
    price.onRequest = on;
    if (submitBtn) { if (on) submitBtn.disabled = true; else submitBtn.removeAttribute('disabled'); }
  }

  let pricingSeq = 0;
  async function loadPrice() {
    const seq = ++pricingSeq;
    const dateInput = $('#reserveDate');
    let url = 'api/pricing.php?venue=' + encodeURIComponent(state.venue);
    const date = dateInput && dateInput.value ? dateInput.value : '';
    if (date) url += '&date=' + encodeURIComponent(date);
    try {
      const res = await fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
      const out = await res.json();
      if (seq !== pricingSeq) return; // A newer selection won.
      if (!res.ok || !out || out.ok !== true || !out.venue) throw new Error('pricing failed');
      price.kobo = Number(out.venue.price_kobo) || 0;
      price.unit = String(out.venue.price_unit || 'day');
      price.seats = String(out.venue.key || '') === 'workspace';
      price.state = out.state || null;
      price.available = out.available;
      price.rates = Array.isArray(out.rates) ? out.rates : [];
      setOnRequest(price.kobo <= 0);
    } catch (err) {
      if (seq !== pricingSeq) return;
      price.kobo = 0;
      price.rates = [];
      setOnRequest(false); // Fail open: never block an enquiry.
    }
    renderPrice();
  }

  const todayString = () => { const d = new Date(); const a = new Date(d.getTime() - d.getTimezoneOffset() * 60000); return a.toISOString().slice(0, 10); };
  const showToast = (message) => { if (!toast) return; toast.textContent = message; toast.hidden = false; window.setTimeout(() => { toast.hidden = true; }, 5200); };
  const setFeedback = (message, isError) => {
    if (!feedback) return;
    feedback.className = 'booking-feedback ' + (isError ? 'error' : 'success');
    feedback.textContent = message;
  };

  function fillPurposes(key) {
    const select = $('#reservePurpose');
    if (!select) return;
    select.replaceChildren();
    const placeholder = document.createElement('option'); placeholder.value = ''; placeholder.textContent = 'Select purpose';
    select.append(placeholder);
    (venues[key] ? venues[key].purposes : []).forEach(label => {
      const opt = document.createElement('option'); opt.value = label; opt.textContent = label; select.append(opt);
    });
  }

  function selectVenue(key) {
    if (!venues[key]) return;
    state.venue = key;
    const input = $('#reserveVenue'); if (input) input.value = key;
    $$('.space-option').forEach(el => {
      const active = el.dataset.option === key;
      el.classList.toggle('active', active);
      el.setAttribute('aria-pressed', String(active));
    });
    fillPurposes(key);
    loadPrice(); // Refresh the price line for the newly selected space.
  }

  $$('.space-option').forEach(btn => btn.addEventListener('click', () => { selectVenue(btn.dataset.option); setFeedback('', false); }));
  // Footer space links preselect the space and scroll to the form.
  $$('[data-space-link]').forEach(btn => btn.addEventListener('click', () => {
    selectVenue(btn.dataset.spaceLink);
    form.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }));

  const dateInput = $('#reserveDate');
  if (dateInput) dateInput.min = todayString();
  // Date and guest changes refresh only the price line, never the submit flow.
  if (dateInput) dateInput.addEventListener('input', () => { loadPrice(); });
  const guestsInput = $('[name="guests"]', form);
  if (guestsInput) guestsInput.addEventListener('input', renderPrice);

  // Copy the reference to the clipboard from the success panel.
  const copyBtn = document.getElementById('reserveCopy');
  if (copyBtn && refEl) {
    copyBtn.addEventListener('click', async () => {
      const value = refEl.textContent.trim();
      if (!value) return;
      try {
        if (navigator.clipboard && navigator.clipboard.writeText) {
          await navigator.clipboard.writeText(value);
        } else {
          const helper = document.createElement('textarea');
          helper.value = value;
          helper.setAttribute('readonly', 'readonly');
          helper.style.position = 'absolute';
          helper.style.left = '-9999px';
          document.body.appendChild(helper);
          helper.select();
          document.execCommand('copy');
          document.body.removeChild(helper);
        }
        copyBtn.textContent = 'Copied';
      } catch (err) {
        copyBtn.textContent = 'Copy failed';
      }
      window.setTimeout(() => { copyBtn.textContent = 'Copy'; }, 1800);
    });
  }

  let csrfPromise = null;
  function getCsrfToken() {
    const meta = $('meta[name="csrf-token"]');
    if (meta && meta.content) return Promise.resolve(meta.content);
    const hidden = $('input[name="csrf"]', form);
    if (hidden && hidden.value) return Promise.resolve(hidden.value);
    if (!csrfPromise) {
      csrfPromise = fetch('api/csrf.php', { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
        .then(r => r.json()).then(j => (j && j.ok && j.token) ? j.token : '').catch(() => '');
    }
    return csrfPromise;
  }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!form.reportValidity()) return;

    const data = new FormData(form);
    if (String(data.get('date')) < todayString()) { setFeedback('Please choose today or a future date.', true); return; }
    if (String(data.get('end')) <= String(data.get('start'))) { setFeedback('End time must be later than start time.', true); return; }
    if (Number(data.get('guests')) < 1) { setFeedback('Please enter the expected number of people.', true); return; }
    if (!data.get('consent')) { setFeedback('Please accept the privacy terms to continue.', true); return; }

    setFeedback('Preparing payment...', false);
    if (successBox) successBox.hidden = true;

    // Busy state on the submit button while the request is in flight.
    const originalButton = submitBtn ? submitBtn.innerHTML : '';
    if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = 'Preparing payment...'; }

    const payload = {};
    data.forEach((v, k) => { payload[k] = v; });
    payload.consent = !!payload.consent;

    try {
      const token = await getCsrfToken();
      const res = await fetch('api/create-booking.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token, 'Accept': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify(Object.assign({}, payload, { csrf: token }))
      });
      let out = {};
      try { out = await res.json(); } catch (err) { out = {}; }

      if (res.ok && out && out.ok && out.reference) {
        if (out.payment_url) { window.location.assign(out.payment_url); return; }
        setFeedback('', false);
        if (refEl) refEl.textContent = out.reference;
        if (whatsapp) {
          const base = whatsapp.getAttribute('data-wa-base') || whatsapp.href.split('?')[0];
          whatsapp.setAttribute('data-wa-base', base);
          whatsapp.href = base + '?text=' + encodeURIComponent('Hello Drade Consulting, I just submitted booking request ' + out.reference + '.');
        }
        if (successBox) {
          successBox.hidden = false;
          successBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
          successBox.focus({ preventScroll: true });
        }
        showToast('Booking request received — reference ' + out.reference + '.');
        form.reset();
        selectVenue(state.venue);
      } else {
        setFeedback((out && out.error) ? out.error : 'We could not send your request. Please try again.', true);
      }
    } catch (err) {
      setFeedback('Network error. Please check your connection and try again.', true);
    } finally {
      if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = originalButton; }
    }
  });

  selectVenue(state.venue);
})();
