(() => {
  'use strict';
  const $ = (selector, root = document) => root.querySelector(selector);
  const $$ = (selector, root = document) => Array.from(root.querySelectorAll(selector));
  // Booking popup restored: wiring below; submit posts to the real API.
  const bookingDialog = $('#bookingDialog');
  const videoDialog = $('#videoDialog');
  const bookingForm = $('#bookingForm');
  const contactForm = $('#contactForm');
  const toast = $('#siteToast');
  let previousFocus = null;
  const venues = {
    training: { name: 'Training & Conference Hall', image: 'assets/images/training-conference.jpg', purposes: ['Professional training','Seminar / workshop','Conference / presentation','Business meeting','Capacity-building programme','Other'] },
    workspace: { name: 'Library & Shared Workspace', image: 'assets/images/workspace.jpg', purposes: ['Remote work','Studying / reading','Freelance work','Quiet desk work','Small study group','Other'] },
    outdoor: { name: 'Outdoor Event & Garden Space', image: 'assets/images/outdoor_1.png', purposes: ['Small party / celebration','Get-together','Outdoor business meeting','Outdoor training','Networking event','Other'] }
  };
  const state = { venue: 'training' };
  const todayString = () => { const d = new Date(); const adjusted = new Date(d.getTime() - d.getTimezoneOffset() * 60000); return adjusted.toISOString().slice(0, 10); };
  const showToast = (message) => { toast.textContent = message; toast.hidden = false; window.setTimeout(() => toast.hidden = true, 5200); };
  // Fixed price line in the popup: rendered from the read-only pricing endpoint.
  const priceEl = $('#bookingPrice');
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
    if (price.seats && bookingForm) {
      // Workspace total follows the "Number of people" field.
      const guestInput = $('[name="guests"]', bookingForm);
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
    if (price.seats && bookingForm && price.rates.length) {
      const guestInput = $('[name="guests"]', bookingForm);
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
    const btn = bookingForm ? bookingForm.querySelector('.booking-submit') : null;
    if (btn) { if (on) btn.disabled = true; else btn.removeAttribute('disabled'); }
  }
  let pricingSeq = 0;
  async function loadPrice() {
    if (!bookingForm) return;
    const seq = ++pricingSeq;
    const dateInput = $('#bookingDate');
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
  function selectVenue(key, selection) {
    if (!venues[key]) return;
    state.venue = key;
    $('#bookingSpace').value = key;
    $('#bookingSideImage').src = venues[key].image;
    $$('.space-option').forEach(el => { const active = el.dataset.option === key; el.classList.toggle('active', active); el.setAttribute('aria-pressed', String(active)); });
    const purpose = $('#bookingPurpose'); purpose.replaceChildren();
    const placeholder = document.createElement('option'); placeholder.value = ''; placeholder.textContent = 'Select purpose'; purpose.append(placeholder);
    venues[key].purposes.forEach(label => { const opt = document.createElement('option'); opt.value = label; opt.textContent = label; purpose.append(opt); });
    const guestInput = $('[name="guests"]', bookingForm);
    if (selection) {
      $('#bookingDate').value = selection.date;
      guestInput.value = selection.guests;
    } else if (key === 'workspace') {
      guestInput.value = '1';
    }
    $('#bookingTitle').innerHTML = key === 'workspace' ? 'A better place<br/><em>to focus.</em>' : key === 'outdoor' ? 'Make the moment<br/><em>memorable.</em>' : 'Your next great<br/><em>experience starts here.</em>';
    $('#bookingFeedback').textContent = '';
    loadPrice(); // Refresh the price line for the newly selected space.
  }
  function openBooking(key, trigger, selection) {
    previousFocus = trigger || document.activeElement;
    $('#bookingDate').min = todayString();
    selectVenue(key, selection);
    if (!bindingDialogOpen()) bookingDialog.showModal();
    window.setTimeout(() => $('#bookingDate').focus(), 30);
  }
  function closeBooking() { bookingDialog.close(); previousFocus?.focus?.(); }
  // Guard: the popup only exists on pages that include it.
  function bindingDialogOpen() { return !!(bookingDialog && bookingDialog.open); }
  // Date and guest changes refresh only the price line, never the submit flow.
  if (bookingForm) {
    const bookingDate = $('#bookingDate');
    if (bookingDate) bookingDate.addEventListener('input', () => { loadPrice(); });
    const guestsField = $('[name="guests"]', bookingForm);
    if (guestsField) guestsField.addEventListener('input', renderPrice);
  }
  if (bookingDialog) {
    const heroBooking = $('#heroBooking');
    if (heroBooking) {
      const date = $('#heroDate', heroBooking);
      const guests = $('#heroGuests', heroBooking);
      const result = $('#heroAvailability');
      const continueButton = $('#heroContinue');
      const checkButton = $('button[type="submit"]', heroBooking);
      let checkedSelection = null;
      let checkSequence = 0;
      date.min = todayString();
      heroBooking.addEventListener('input', () => {
        checkSequence++;
        checkedSelection = null;
        continueButton.hidden = true;
        result.textContent = '';
        checkButton.disabled = false;
        checkButton.textContent = 'Check availability';
      });
      continueButton.addEventListener('click', () => {
        if (checkedSelection) openBooking(checkedSelection.venue, continueButton, checkedSelection);
      });
      heroBooking.addEventListener('submit', async event => {
        event.preventDefault();
        if (!heroBooking.reportValidity()) return;
        const sequence = ++checkSequence;
        const selection = { venue: $('#heroSpace', heroBooking).value, date: date.value, guests: guests.value || '1' };
        continueButton.hidden = true;
        checkedSelection = null;
        checkButton.disabled = true;
        checkButton.textContent = 'Checking…';
        result.textContent = 'Checking the booking calendar…';
        try {
          const response = await fetch('api/pricing.php?venue=' + encodeURIComponent(selection.venue) + '&date=' + encodeURIComponent(selection.date), {
            headers: { Accept: 'application/json' }, credentials: 'same-origin',
            signal: AbortSignal.timeout(12000)
          });
          const out = await response.json();
          if (sequence !== checkSequence) return;
          if (response.status === 429) {
            result.textContent = 'Availability checks are temporarily limited. Please wait a few minutes and try again, or contact us to check your date.';
            return;
          }
          if (!response.ok || out.ok !== true || !out.state || typeof out.available !== 'boolean') throw new Error('Unavailable response');
          const limit = out.seats_left ?? out.capacity;
          if (!out.available) {
            result.textContent = 'This space is unavailable on your selected date. Please try another date or space.';
          } else if (limit !== null && limit !== undefined && Number(selection.guests) > Number(limit)) {
            result.textContent = 'This date can accommodate ' + Number(limit) + ' people. Please reduce your guest count or choose another date.';
          } else {
            result.textContent = 'Available for your selected date and guest count.' + (out.seats_left != null ? ' ' + out.seats_left + ' workspace seats remaining.' : '') + ' Continue to enter your times and details. Availability is checked again when you submit.';
            checkedSelection = selection;
            continueButton.hidden = false;
          }
        } catch (error) {
          if (sequence !== checkSequence) return;
          result.textContent = 'We could not check availability right now. Please try again or contact us.';
        } finally {
          if (sequence === checkSequence) {
            checkButton.disabled = false;
            checkButton.textContent = 'Check availability';
          }
        }
      });
    }
    $$('[data-book]').forEach(btn => btn.addEventListener('click', () => { closeMenu(); openBooking(btn.dataset.book, btn); }));
    $$('.space-option').forEach(btn => btn.addEventListener('click', () => selectVenue(btn.dataset.option)));
    $$('[data-close-booking]').forEach(el => el.addEventListener('click', closeBooking));
    bookingDialog.addEventListener('click', e => { if (e.target === bookingDialog) closeBooking(); });
    bookingDialog.addEventListener('close', () => previousFocus?.focus?.());
  }
  function watchVideo(source, title, trigger) {
    previousFocus = trigger || document.activeElement;
    const player = $('#lightboxVideo');
    player.src = source;
    $('#videoDialogTitle').textContent = title;
    videoDialog.showModal();
    player.load();
    const maybe = player.play(); if (maybe?.catch) maybe.catch(() => {});
  }
  $$('[data-watch]').forEach(btn => btn.addEventListener('click', () => watchVideo(btn.dataset.watch, btn.dataset.videotitle || 'Drade Consulting Film', btn)));
  function closeVideo() { const player = $('#lightboxVideo'); player.pause(); player.removeAttribute('src'); player.load(); videoDialog.close(); previousFocus?.focus?.(); }
  // Video lightbox exists only on pages that embed it (e.g. homepage). Guard
  // so pages without it (reserve) don't throw and break the mobile menu.
  if (videoDialog && $('#lightboxVideo') && $('[data-close-video]')) {
    $('[data-close-video]').addEventListener('click', closeVideo);
    videoDialog.addEventListener('click', e => { if (e.target === videoDialog) closeVideo(); });
    videoDialog.addEventListener('close', () => { const player=$('#lightboxVideo'); player.pause(); player.removeAttribute('src');player.load();previousFocus?.focus?.(); });
  }
  const menuButton = $('.mobile-toggle'); const menu = $('#mobile-menu');
  const menuHeader = menu ? menu.closest('.site-header') : null;
  const marketingMobileNav = !!(menu && menuButton && menuHeader && document.body.classList.contains('dr-marketing'));
  const mobileDesktopThreshold = 1180;
  function setMobileHeaderHeight() {
    if (menuHeader) menuHeader.style.setProperty('--mobile-header-height', menuHeader.offsetHeight + 'px');
  }
  function resetMobileDisclosures() {
    if (!menu) return;
    $$('details', menu).forEach(detail => { detail.open = false; });
  }
  function closeMenu(){
    if (!menu || !menuButton) return;
    menu.hidden = true;
    menuButton.setAttribute('aria-expanded','false');
    resetMobileDisclosures();
  }
  // Bind the mobile menu only when both parts are present on this page.
  if (menuButton && menu) {
    if (marketingMobileNav) {
      setMobileHeaderHeight();
      menuButton.addEventListener('click', () => {
        if (menu.hidden) {
          setMobileHeaderHeight();
          resetMobileDisclosures();
          menu.hidden = false;
          menuButton.setAttribute('aria-expanded','true');
        } else {
          closeMenu();
        }
      });
      $$('#mobile-menu a').forEach(a => a.addEventListener('click', () => {
        closeMenu();
        if (a === document.activeElement) a.blur();
      }));
      document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !menu.hidden) {
          event.preventDefault();
          closeMenu();
          menuButton.focus();
        }
      });
      document.addEventListener('pointerdown', event => {
        if (menu.hidden) return;
        if (menu.contains(event.target) || menuButton.contains(event.target)) return;
        closeMenu();
      });
      menuHeader.addEventListener('focusout', () => {
        window.setTimeout(() => {
          if (menu.hidden) return;
          if (!menuHeader.contains(document.activeElement)) closeMenu();
        }, 0);
      });
      window.addEventListener('resize', () => {
        if (window.innerWidth > mobileDesktopThreshold) {
          const active = document.activeElement;
          const movingFromMenu = menu.contains(active);
          const href = movingFromMenu ? active.getAttribute('href') : '';
          closeMenu();
          if (movingFromMenu) {
            const desktopLink = href ? $$('.desktop-nav a').find(link => link.getAttribute('href') === href) : null;
            (desktopLink || $('.site-header .logo') || menuButton).focus?.();
          }
        } else if (!menu.hidden) {
          setMobileHeaderHeight();
        }
      });
    } else {
      menuButton.addEventListener('click',()=>{const opening=menu.hidden;menu.hidden=!opening;menuButton.setAttribute('aria-expanded',String(opening));});
      $$('#mobile-menu a').forEach(a=>a.addEventListener('click',closeMenu));
      window.addEventListener('resize',()=>{if(window.innerWidth>mobileDesktopThreshold) closeMenu();});
    }
  }
  // Accessibility: a static layout remains legible where IntersectionObserver is unavailable.
  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver(entries=>{entries.forEach(entry=>{if(entry.isIntersecting){entry.target.classList.add('is-visible');observer.unobserve(entry.target);}});},{threshold:.08,rootMargin:'0px 0px -12px 0px'});
    $$('.reveal').forEach(el=>observer.observe(el));
  } else {$$('.reveal').forEach(el=>el.classList.add('is-visible'));}
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) $('.hero-video')?.pause();
  $('#year').textContent = new Date().getFullYear();
  function displayResponse(id, message, isError) { const target=$(id);target.replaceChildren();target.className=id==='#bookingFeedback'?'booking-feedback':'form-feedback';target.classList.add(isError?'error':'success');target.textContent=message; }
  // Fetch the session CSRF token for real API submits.
  let csrfPromise = null;
  function getCsrfToken() {
    const meta = $('meta[name="csrf-token"]');
    if (meta && meta.content) return Promise.resolve(meta.content);
    const hidden = $('input[name="csrf"]', document) || $('input[name="csrf"]', contactForm);
    if (hidden && hidden.value) return Promise.resolve(hidden.value);
    if (!csrfPromise) {
      csrfPromise = fetch('api/csrf.php', { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
        .then(r => r.json()).then(j => (j && j.ok && j.token) ? j.token : '')
        .catch(() => '');
    }
    return csrfPromise;
  }
  // POST form fields to an API endpoint as JSON with the CSRF header.
  async function postJson(url, payload) {
    const token = await getCsrfToken();
    const res = await fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token, 'Accept': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify(Object.assign({}, payload, { csrf: token }))
    });
    let data = {};
    try { data = await res.json(); } catch (e) { data = {}; }
    return { ok: res.ok && data && data.ok === true, status: res.status, data: data };
  }
  const formObject = (form) => { const out = {}; new FormData(form).forEach((v, k) => { out[k] = v; }); return out; };
  // Real booking submit: popup posts to api/create-booking.php (like reserve.php).
  if (bookingForm) bookingForm.addEventListener('submit', async e=>{
    e.preventDefault();
    if(!bookingForm.reportValidity()) return;
    const fd=new FormData(bookingForm);
    // Client-side guards mirror reserve.php before the API call.
    if(String(fd.get('date')) < todayString()){displayResponse('#bookingFeedback','Please choose today or a future date.',true);return;}
    if(String(fd.get('end')) <= String(fd.get('start'))){displayResponse('#bookingFeedback','End time must be later than start time.',true);return;}
    if(Number(fd.get('guests'))<1){displayResponse('#bookingFeedback','Please enter the expected number of people.',true);return;}
    if(!fd.get('consent')){displayResponse('#bookingFeedback','Please accept the privacy terms to continue.',true);return;}
    const successPanel=$('#bookingSuccess'); if(successPanel) successPanel.hidden=true; // Hide old success on new submit
    const submitBtn = bookingForm.querySelector('.booking-submit');
    const submitHtml = submitBtn ? submitBtn.innerHTML : '';
    if (submitBtn) { submitBtn.disabled = true; submitBtn.classList.add('is-loading'); submitBtn.innerHTML = 'Preparing payment&hellip; <span class="btn-spinner" aria-hidden="true"></span>'; }
    const payload = formObject(bookingForm); // Fields already use API names.
    payload.consent = !!payload.consent;
    try {
      const out = await postJson('api/create-booking.php', payload);
      if (out.ok && out.data.reference) {
        // Pay-in-popup forward-compat: if the API returns a payment URL,
        // go to checkout instead of showing the success panel. The current
        // API never returns one, so behaviour is unchanged until that backend lands.
        const paymentUrl = out.data.payment_url || out.data.authorization_url;
        if (paymentUrl) { window.location.href = paymentUrl; return; }
        displayResponse('#bookingFeedback','',false);
        const ref=$('#bookingRef'); if(ref) ref.textContent=out.data.reference;
        const wa=$('#bookingWhatsapp');
        if(wa){ const base=wa.getAttribute('data-wa-base')||wa.href.split('?')[0]; wa.setAttribute('data-wa-base',base); wa.href=base+'?text='+encodeURIComponent('Hello Drade Consulting, I just submitted booking request '+out.data.reference+'.'); wa.hidden=false; }
        const success=$('#bookingSuccess'); if(success){ success.hidden=false; success.scrollIntoView({behavior:'smooth',block:'nearest'}); success.focus({preventScroll:true}); }
        showToast('Booking request received — reference '+out.data.reference+'.');
        bookingForm.reset();
        selectVenue(state.venue);
      } else {
        // 409 conflict / 422 validation / other all surface the API message.
        displayResponse('#bookingFeedback', (out.data && out.data.error) ? out.data.error : 'We could not send your request. Please try again.', true);
      }
    } catch (err) {
      displayResponse('#bookingFeedback', 'Network error. Please check your connection and try again.', true);
    } finally {
      if (submitBtn) { submitBtn.disabled = false; submitBtn.classList.remove('is-loading'); submitBtn.innerHTML = submitHtml; }
    }
  });
  // Real contact submit via API.
  if (contactForm) contactForm.addEventListener('submit', async e=>{
    e.preventDefault();
    if(!contactForm.reportValidity()) return;
    displayResponse('#contactFeedback','Sending your message...',false);
    try {
      const out = await postJson('api/contact.php', formObject(contactForm));
      if (out.ok) {
        displayResponse('#contactFeedback', '✓ ' + (out.data.message || 'Thank you. We will get back to you shortly.'), false);
        showToast('Message sent. We will be in touch shortly.');
        contactForm.reset();
      } else {
        displayResponse('#contactFeedback', (out.data && out.data.error) ? out.data.error : 'We could not send your message. Please try again.', true);
      }
    } catch (err) {
      displayResponse('#contactFeedback', 'Network error. Please check your connection and try again.', true);
    }
  });
  // Perf: hero video starts after first interaction or full load, never with reduced-motion.
  const heroVideo = document.querySelector('.hero-video');
  const motionToggle = document.querySelector('.hero-motion-toggle');
  if (heroVideo && motionToggle) {
    const updateMotionLabel = () => {
      motionToggle.textContent = heroVideo.paused ? 'Play background' : 'Pause background';
      motionToggle.setAttribute('aria-pressed', String(!heroVideo.paused));
    };
    heroVideo.addEventListener('play', updateMotionLabel);
    heroVideo.addEventListener('pause', updateMotionLabel);
    motionToggle.addEventListener('click', () => {
      if (heroVideo.paused) heroVideo.play().catch(() => {});
      else heroVideo.pause();
    });
    updateMotionLabel();
  }
  if (heroVideo && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    let heroStarted = false;
    const startHeroVideo = () => {
      if (heroStarted) return;
      heroStarted = true;
      heroVideo.preload = 'auto';
      const maybe = heroVideo.play(); if (maybe?.catch) maybe.catch(() => {});
    };
    if (document.readyState === 'complete') startHeroVideo();
    else window.addEventListener('load', startHeroVideo, { once: true });
    ['pointerdown', 'scroll'].forEach(evt => window.addEventListener(evt, startHeroVideo, { once: true, passive: true }));
  }
})();
