// Drade Consulting - reserve.php booking form handler (no framework).
// Package/range fields and the server-authoritative quote live in booking-ui.js.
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
    training: { name: 'Training & Conference Hall', fullDay: true, seats: false, purposes: ['Professional training','Seminar / workshop','Conference / presentation','Business meeting','Capacity-building programme','Other'] },
    workspace: { name: 'Library & Shared Workspace', fullDay: false, seats: true, purposes: ['Remote work','Studying / reading','Freelance work','Quiet desk work','Small study group','Other'] },
    outdoor: { name: 'Outdoor Event & Garden Space', fullDay: true, seats: false, purposes: ['Small party / celebration','Get-together','Outdoor business meeting','Outdoor training','Networking event','Other'] }
  };
  // Start from the server-rendered space so ?space= preselects correctly.
  const venueInput = $('#reserveVenue');
  const state = { venue: (venueInput && venueInput.value) || 'training' };

  const uiLib = window.DradeBookingUI;
  const priceEl = document.getElementById('reservePrice');
  const ui = uiLib ? uiLib.wire({ root: priceEl ? priceEl.parentElement : form, meta: venues }) : null;
  const policyNote = $('#reservePolicyNote');

  // Visible mirror inputs drive the hidden start_date/end_date the API expects.
  const startView = $('[data-field="start-date-display"]', form);
  const endView = $('[data-field="end-date-display"]', form);
  const mirrorStart = () => {
    if (!ui || !startView) return;
    if (ui.fields.start) ui.fields.start.value = startView.value;
    if (endView) endView.min = startView.value || uiLib.todayString();
  };
  const mirrorEnd = () => { if (ui && ui.fields.end && endView) ui.fields.end.value = endView.value; };
  if (ui) {
    // The shared controller binds the visible pickers (quotes on start/end/
    // seat/package change) and pushes auto-set ends/resets back through
    // state.onChange; page listeners only keep the hidden API fields current.
    ui.bindViews(startView, endView);
    ui.state.onChange = () => {
      if (ui.fields.start && startView) { startView.value = ui.fields.start.value; startView.min = uiLib.todayString(); }
      if (ui.fields.end && endView) endView.value = ui.fields.end.value;
    };
  }
  if (startView) {
    startView.min = uiLib ? uiLib.todayString() : '';
    startView.addEventListener('input', () => { mirrorStart(); });
    startView.addEventListener('change', () => { mirrorStart(); });
  }
  if (endView && ui) {
    // Package end dates are re-asserted by the controller; keep the mirror exact.
    endView.addEventListener('input', () => { if (!ui.state.package) mirrorEnd(); });
    endView.addEventListener('change', () => { if (!ui.state.package) mirrorEnd(); });
  }

  const todayString = () => (uiLib ? uiLib.todayString() : new Date().toISOString().slice(0, 10));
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

  function describeVenue(key) {
    if (!policyNote) return;
    const meta = venues[key];
    if (!meta) return;
    policyNote.textContent = meta.fullDay
      ? 'This space is booked for the full day, inclusive of the end date. The daily total shown is confirmed by our booking system.'
      : 'Workspace is priced per seat, per day. Packages cover a whole run of days, and the total shown is confirmed by our booking system.';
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
    describeVenue(key);
    if (ui) ui.selectVenue(key);
  }

  $$('.space-option').forEach(btn => btn.addEventListener('click', () => { selectVenue(btn.dataset.option); setFeedback('', false); }));
  // Footer space links preselect the space and scroll to the form.
  $$('[data-space-link]').forEach(btn => btn.addEventListener('click', () => {
    selectVenue(btn.dataset.spaceLink);
    form.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }));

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
    mirrorStart();
    mirrorEnd();

    const data = new FormData(form);
    const startValue = String(data.get('start_date') || (startView && startView.value) || '');
    const endValue = String(data.get('end_date') || (endView && endView.value) || '');
    if (!startValue) { setFeedback('Please choose your start date.', true); return; }
    if (startValue < todayString()) { setFeedback('Please choose today or a future date.', true); return; }
    if (!endValue || endValue < startValue) { setFeedback('The end date must be on or after the start date.', true); return; }
    if (uiLib && uiLib.inclusiveDays(startValue, endValue) > 180) { setFeedback('A booking can span at most 180 days.', true); return; }
    if (Number(data.get('guests')) < 1) { setFeedback('Please enter the expected number of people.', true); return; }
    if (!data.get('consent')) { setFeedback('Please accept the privacy terms to continue.', true); return; }

    setFeedback('Preparing payment...', false);
    if (successBox) successBox.hidden = true;

    // Busy state on the submit button while the request is in flight.
    const originalButton = submitBtn ? submitBtn.innerHTML : '';
    if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = 'Preparing payment...'; }

    const payload = {};
    data.forEach((v, k) => { if (!/_display$/.test(k)) payload[k] = v; });
    payload.consent = !!payload.consent;
    payload.start_date = startValue;
    payload.end_date = endValue;
    payload.rate_id = String(data.get('rate_id') || '');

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
        // The API returns the verified checkout link; go there to pay.
        const paymentUrl = uiLib ? uiLib.paymentUrl(out) : (out.payment_url || out.authorization_url);
        if (paymentUrl) { window.location.assign(paymentUrl); return; }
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
        if (ui) {
          ui.reset();
        } else {
          if (startView) startView.value = todayString();
          if (endView) endView.value = todayString();
        }
        selectVenue(state.venue);
      } else {
        const fallback = res.status === 429 ? 'Too many requests. Please wait a few minutes and try again.' : 'We could not send your request. Please try again.';
        setFeedback((out && out.error) ? out.error : fallback, true);
      }
    } catch (err) {
      setFeedback('Network error. Please check your connection and try again.', true);
    } finally {
      if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = originalButton; }
    }
  });

  selectVenue(state.venue);
})();
