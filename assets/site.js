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
    training: { name: 'Training & Conference Hall', image: 'assets/images/training.jpg', purposes: ['Professional training','Seminar / workshop','Conference / presentation','Business meeting','Capacity-building programme','Other'] },
    workspace: { name: 'Library & Shared Workspace', image: 'assets/images/workspace.jpg', purposes: ['Remote work','Studying / reading','Freelance work','Quiet desk work','Small study group','Other'] },
    outdoor: { name: 'Outdoor Event & Garden Space', image: 'assets/images/outdoor.jpg', purposes: ['Small party / celebration','Get-together','Outdoor business meeting','Outdoor training','Networking event','Other'] }
  };
  const state = { venue: 'training' };
  const todayString = () => { const d = new Date(); const adjusted = new Date(d.getTime() - d.getTimezoneOffset() * 60000); return adjusted.toISOString().slice(0, 10); };
  const showToast = (message) => { toast.textContent = message; toast.hidden = false; window.setTimeout(() => toast.hidden = true, 5200); };
  function selectVenue(key) {
    if (!venues[key]) return;
    state.venue = key;
    $('#bookingSpace').value = key;
    $('#bookingSideImage').src = venues[key].image;
    $$('.space-option').forEach(el => { const active = el.dataset.option === key; el.classList.toggle('active', active); el.setAttribute('aria-pressed', String(active)); });
    const purpose = $('#bookingPurpose'); purpose.replaceChildren();
    const placeholder = document.createElement('option'); placeholder.value = ''; placeholder.textContent = 'Select purpose'; purpose.append(placeholder);
    venues[key].purposes.forEach(label => { const opt = document.createElement('option'); opt.value = label; opt.textContent = label; purpose.append(opt); });
    const guestInput = $('[name="guests"]', bookingForm);
    if (key === 'workspace') guestInput.value = '1';
    $('#bookingTitle').innerHTML = key === 'workspace' ? 'A better place<br/><em>to focus.</em>' : key === 'outdoor' ? 'Make the moment<br/><em>memorable.</em>' : 'Your next great<br/><em>experience starts here.</em>';
    $('#bookingFeedback').textContent = '';
  }
  function openBooking(key, trigger) {
    previousFocus = trigger || document.activeElement;
    selectVenue(key);
    $('#bookingDate').min = todayString();
    if (!bindingDialogOpen()) bookingDialog.showModal();
    window.setTimeout(() => $('#bookingDate').focus(), 30);
  }
  function closeBooking() { bookingDialog.close(); previousFocus?.focus?.(); }
  // Guard: the popup only exists on pages that include it.
  function bindingDialogOpen() { return !!(bookingDialog && bookingDialog.open); }
  if (bookingDialog) {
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
  function closeMenu(){menu.hidden=true;menuButton.setAttribute('aria-expanded','false');}
  // Bind the mobile menu only when both parts are present on this page.
  if (menuButton && menu) {
    menuButton.addEventListener('click',()=>{const opening=menu.hidden;menu.hidden=!opening;menuButton.setAttribute('aria-expanded',String(opening));});
    $$('#mobile-menu a').forEach(a=>a.addEventListener('click',closeMenu));
    window.addEventListener('resize',()=>{if(window.innerWidth>900) closeMenu();});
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
    if (submitBtn) { submitBtn.disabled = true; submitBtn.classList.add('is-loading'); submitBtn.innerHTML = 'Sending request&hellip; <span class="btn-spinner" aria-hidden="true"></span>'; }
    const payload = formObject(bookingForm); // Fields already use API names.
    payload.consent = !!payload.consent;
    try {
      const out = await postJson('api/create-booking.php', payload);
      if (out.ok && out.data.reference) {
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
