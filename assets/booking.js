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
    training: { purposes: ['Professional training','Seminar / workshop','Conference / presentation','Business meeting','Capacity-building programme','Other'] },
    workspace: { purposes: ['Remote work','Studying / reading','Freelance work','Quiet desk work','Small study group','Other'] },
    outdoor: { purposes: ['Small party / celebration','Get-together','Outdoor business meeting','Outdoor training','Networking event','Other'] }
  };
  // Start from the server-rendered space so ?space= preselects correctly.
  const venueInput = $('#reserveVenue');

  const ui = window.DradeBookingUI.wire({ form });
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

  function selectVenue(key, reset = false) {
    if (!venues[key]) return;
    $$('.space-option').forEach(el => {
      const active = el.dataset.option === key;
      el.classList.toggle('active', active);
      el.setAttribute('aria-pressed', String(active));
    });
    fillPurposes(key);
    ui.selectVenue(key, { reset });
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
    if (submitBtn.disabled || !form.reportValidity()) return;
    const problem = ui.validate();
    if (problem) { setFeedback(problem, true); return; }

    setFeedback('Preparing payment...', false);
    if (successBox) successBox.hidden = true;

    // Busy state on the submit button while the request is in flight.
    const originalButton = submitBtn ? submitBtn.innerHTML : '';
    if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = 'Preparing payment...'; }

    const payload = Object.fromEntries(new FormData(form));
    payload.consent = Boolean(payload.consent);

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
        const paymentUrl = out.payment_url || out.authorization_url;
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
        const venue = venueInput.value;
        form.reset();
        selectVenue(venue, true);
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

  selectVenue(venueInput.value, true);
})();
