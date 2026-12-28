(() => {
  'use strict';
  const $ = (selector, root = document) => root.querySelector(selector);
  const $$ = (selector, root = document) => Array.from(root.querySelectorAll(selector));
  // Booking popup: package/range fields and quoting live in assets/booking-ui.js.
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
  const ui = bookingForm && window.DradeBookingUI?.wire({ form: bookingForm });
  const showToast = (message) => { if (!toast) return; toast.textContent = message; toast.hidden = false; window.setTimeout(() => { toast.hidden = true; }, 5200); };

  function selectVenue(key, reset = false) {
    const meta = venues[key];
    if (!meta) return;
    if (!reset && $('#bookingSpace').value === key) return;
    $('#bookingSideImage').src = meta.image;
    $('#bookingSideImage').alt = meta.name;
    $$('.space-option', bookingDialog).forEach(option => {
      const active = option.dataset.option === key;
      option.classList.toggle('active', active);
      option.setAttribute('aria-pressed', String(active));
    });
    $('#bookingPurpose').replaceChildren(new Option('Select purpose', ''), ...meta.purposes.map(label => new Option(label, label)));
    $('#bookingTitle').textContent = meta.name;
    $('#bookingFeedback').textContent = '';
    ui.selectVenue(key, { reset });
  }

  if (bookingDialog && ui) {
    $$('[data-book]').forEach(button => button.addEventListener('click', () => {
      closeMenu();
      previousFocus = button;
      selectVenue(button.dataset.book, true);
      bookingDialog.showModal();
      bookingDialog.scrollTop = 0;
      $('.space-option.active', bookingDialog)?.focus({ preventScroll: true });
    }));
    $$('.space-option', bookingDialog).forEach(button => button.addEventListener('click', () => selectVenue(button.dataset.option)));
    $$('[data-close-booking]', bookingDialog).forEach(button => button.addEventListener('click', () => bookingDialog.close()));
    bookingDialog.addEventListener('click', event => { if (event.target === bookingDialog) bookingDialog.close(); });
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
  const yearEl = $('#year'); if (yearEl) yearEl.textContent = new Date().getFullYear();
  function displayResponse(id, message, isError) { const target=$(id);if(!target)return;target.replaceChildren();target.className=id==='#bookingFeedback'?'booking-feedback':'form-feedback';target.classList.add(isError?'error':'success');target.textContent=message; }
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
  // Real booking submit: popup posts start_date/end_date/rate_id to api/create-booking.php.
  if (ui) bookingForm.addEventListener('submit', async e=>{
    e.preventDefault();
    if (bookingForm.querySelector('.booking-submit')?.disabled || !bookingForm.reportValidity()) return;
    const problem = ui.validate();
    if (problem) { displayResponse('#bookingFeedback', problem, true); return; }
    const successPanel=$('#bookingSuccess'); if(successPanel) successPanel.hidden=true; // Hide old success on new submit
    const submitBtn = bookingForm.querySelector('.booking-submit');
    const submitHtml = submitBtn ? submitBtn.innerHTML : '';
    if (submitBtn) { submitBtn.disabled = true; submitBtn.classList.add('is-loading'); submitBtn.innerHTML = 'Preparing payment&hellip; <span class="btn-spinner" aria-hidden="true"></span>'; }
    const payload = formObject(bookingForm); // Fields already use API names.
    payload.consent = !!payload.consent;
    try {
      const out = await postJson('api/create-booking.php', payload);
      if (out.ok && out.data.reference) {
        // The API returns the verified checkout link; go there to pay.
        const paymentUrl = out.data.payment_url || out.data.authorization_url;
        if (paymentUrl) { window.location.href = paymentUrl; return; }
        displayResponse('#bookingFeedback','',false);
        const ref=$('#bookingRef'); if(ref) ref.textContent=out.data.reference;
        const wa=$('#bookingWhatsapp');
        if(wa){ const base=wa.getAttribute('data-wa-base')||wa.href.split('?')[0]; wa.setAttribute('data-wa-base',base); wa.href=base+'?text='+encodeURIComponent('Hello Drade Consulting, I just submitted booking request '+out.data.reference+'.'); wa.hidden=false; }
        const success=$('#bookingSuccess'); if(success){ success.hidden=false; success.scrollIntoView({behavior:'smooth',block:'nearest'}); success.focus({preventScroll:true}); }
        showToast('Booking request received — reference '+out.data.reference+'.');
        const venue = $('#bookingSpace').value;
        bookingForm.reset();
        selectVenue(venue, true);
      } else {
        // 409 conflict / 422 validation / 429 rate limit / other surface the API message.
        const fallback = out.status === 429 ? 'Too many requests. Please wait a few minutes and try again.' : 'We could not send your request. Please try again.';
        displayResponse('#bookingFeedback', (out.data && out.data.error) ? out.data.error : fallback, true);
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
