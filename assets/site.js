(() => {
  'use strict';
  const $ = (selector, root = document) => root.querySelector(selector);
  const $$ = (selector, root = document) => Array.from(root.querySelectorAll(selector));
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
    if (!bookingDialog.open) bookingDialog.showModal();
    window.setTimeout(() => $('#bookingDate').focus(), 30);
  }
  function closeBooking() { bookingDialog.close(); previousFocus?.focus?.(); }
  $$('[data-book]').forEach(btn => btn.addEventListener('click', () => { closeMenu(); openBooking(btn.dataset.book, btn); }));
  $$('.space-option').forEach(btn => btn.addEventListener('click', () => selectVenue(btn.dataset.option)));
  $$('[data-close-booking]').forEach(el => el.addEventListener('click', closeBooking));
  bookingDialog.addEventListener('click', e => { if (e.target === bookingDialog) closeBooking(); });
  bookingDialog.addEventListener('close', () => previousFocus?.focus?.());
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
  $('[data-close-video]').addEventListener('click', closeVideo);
  videoDialog.addEventListener('click', e => { if (e.target === videoDialog) closeVideo(); });
  videoDialog.addEventListener('close', () => { const player=$('#lightboxVideo'); player.pause(); player.removeAttribute('src');player.load();previousFocus?.focus?.(); });
  const menuButton = $('.mobile-toggle'); const menu = $('#mobile-menu');
  function closeMenu(){menu.hidden=true;menuButton.setAttribute('aria-expanded','false');}
  menuButton.addEventListener('click',()=>{const opening=menu.hidden;menu.hidden=!opening;menuButton.setAttribute('aria-expanded',String(opening));});
  $$('#mobile-menu a').forEach(a=>a.addEventListener('click',closeMenu));
  window.addEventListener('resize',()=>{if(window.innerWidth>900) closeMenu();});
  // Accessibility: a static layout remains legible where IntersectionObserver is unavailable.
  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver(entries=>{entries.forEach(entry=>{if(entry.isIntersecting){entry.target.classList.add('is-visible');observer.unobserve(entry.target);}});},{threshold:.08,rootMargin:'0px 0px -12px 0px'});
    $$('.reveal').forEach(el=>observer.observe(el));
  } else {$$('.reveal').forEach(el=>el.classList.add('is-visible'));}
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) $('.hero-video')?.pause();
  $('#year').textContent = new Date().getFullYear();
  function displayResponse(id, message, isError) { const target=$(id);target.replaceChildren();target.className=id==='#bookingFeedback'?'booking-feedback':'form-feedback';target.classList.add(isError?'error':'success');target.textContent=message; }
  function demoSubmission(form, feedbackSelector, kind) {
    const data = new FormData(form);
    const space = data.get('space');
    const description = kind === 'booking'
      ? `${venues[space]?.name || 'Selected space'} · ${data.get('date')} · ${data.get('start_time')}–${data.get('end_time')} · ${data.get('guests')} guest(s)`
      : `${data.get('topic') || 'General enquiry'} · ${data.get('name')}`;
    displayResponse(feedbackSelector,
      `✓ Preview check passed: ${description}. DEMO ONLY — nothing has been sent, saved or reserved. The live PHP booking system will process real requests after setup.`, false);
    showToast('Demo preview only — no information was submitted.');
  }
  bookingForm.addEventListener('submit', async e=>{
    e.preventDefault();
    if(!bookingForm.reportValidity()) return;
    const fd=new FormData(bookingForm);
    if(String(fd.get('date')) < todayString()){displayResponse('#bookingFeedback','Please choose today or a future date.',true);return;}
    if(String(fd.get('end_time')) <= String(fd.get('start_time'))){displayResponse('#bookingFeedback','End time must be later than start time.',true);return;}
    if(Number(fd.get('guests'))<1){displayResponse('#bookingFeedback','Please enter the expected number of people.',true);return;}
    demoSubmission(bookingForm,'#bookingFeedback','booking');
  });
  contactForm.addEventListener('submit',e=>{e.preventDefault();if(!contactForm.reportValidity())return;demoSubmission(contactForm,'#contactFeedback','contact');});
})();
