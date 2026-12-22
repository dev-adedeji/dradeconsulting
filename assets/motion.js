/* ==========================================================================
   Drade motion controller
   Scoped to body.dr-marketing. Native, dependency-free, bidirectional reveals.
   Booking, payment and form logic are never touched.
   ========================================================================== */
(() => {
  'use strict';

  const html = document.documentElement;
  const body = document.body;
  if (!body || !body.classList.contains('dr-marketing')) return;

  const reduce = window.matchMedia('(prefers-reduced-motion: reduce)');
  const supportsIO = 'IntersectionObserver' in window;

  const config = {
    stagger: 80,
    maxStagger: 6,
    revealLine: 0.92,
    headerOffset: 12
  };

  const revealSelectors = [
    '.dr-section-head',
    '.dr-audience h2',
    '.dr-about-media',
    '.dr-about-copy',
    '.dr-prose',
    '.dr-service-card',
    '.dr-route',
    '.dr-space-card',
    '.dr-value-card',
    '.dr-resource-card',
    '.dr-approach-grid > div',
    '.dr-visit-media',
    '.dr-visit-copy',
    '.dr-cta-band > .dr-container',
    '.dr-panel',
    '.dr-official-panel',
    '.dr-anchor-index',
    '.dr-support-panel',
    '.dr-contact-block',
    '.dr-location',
    '.dr-space-layout > *',
    '.dr-space-related-card',
    '.dr-chips li'
  ].join(',');

  const staggerGroups = [
    ['.dr-service-grid', '.dr-service-card'],
    ['.dr-space-grid', '.dr-space-card'],
    ['.dr-resource-grid', '.dr-resource-card'],
    ['.dr-values-grid', '.dr-value-card'],
    ['.dr-chips', 'li'],
    ['.dr-approach-grid', 'div'],
    ['.dr-contact-methods', '.dr-contact-block'],
    ['.dr-routes', '.dr-route'],
    ['.dr-space-related', '.dr-space-related-card']
  ];

  let targets = [];
  let header = null;
  let frame = 0;
  let scrollHandler = null;
  let resizeHandler = null;

  const detach = () => {
    if (scrollHandler) window.removeEventListener('scroll', scrollHandler);
    if (resizeHandler) window.removeEventListener('resize', resizeHandler);
    scrollHandler = null;
    resizeHandler = null;
    if (frame) {
      cancelAnimationFrame(frame);
      frame = 0;
    }
  };

  const attach = () => {
    if (!scrollHandler) {
      scrollHandler = schedule;
      window.addEventListener('scroll', scrollHandler, { passive: true });
    }
    if (!resizeHandler) {
      resizeHandler = schedule;
      window.addEventListener('resize', resizeHandler, { passive: true });
    }
  };

  const showAll = () => {
    html.classList.remove('motion-js');
    html.classList.add('drade-motion-ready', 'drade-motion-fallback');
    detach();
  };

  const pauseAutoplayVideos = () => {
    document.querySelectorAll('video[autoplay]').forEach((video) => {
      try {
        video.pause();
        video.removeAttribute('autoplay');
      } catch (error) {
        /* ignore */
      }
    });
  };

  if (reduce.matches) pauseAutoplayVideos();

  if (reduce.matches || !supportsIO) {
    showAll();
    return;
  }

  const nextFrame = (fn) => requestAnimationFrame(() => requestAnimationFrame(fn));

  const setClass = (el, name, on) => {
    if (el.classList.contains(name) !== on) el.classList.toggle(name, on);
  };

  /* Bidirectional: elements reveal while in view and reset once fully out of
     view, so scrolling back re-runs the entrance instead of staying static. */
  const update = () => {
    const vh = window.innerHeight;

    if (header) {
      setClass(header, 'is-scrolled', window.scrollY > config.headerOffset);
    }

    targets.forEach((el) => {
      const rect = el.getBoundingClientRect();
      const inView = rect.bottom > 0 && rect.top < vh * config.revealLine;
      setClass(el, 'm-in', inView);
    });
  };

  const schedule = () => {
    if (frame) return;
    frame = requestAnimationFrame(() => {
      frame = 0;
      update();
    });
  };

  const init = () => {
    const hadFallback = html.classList.contains('drade-motion-fallback');
    html.classList.add('drade-motion-ready');

    /* Hero entrance -------------------------------------------------------- */
    /* If the slow-network fallback fired, mark visible content before clearing
       it so motion resumes without replaying already displayed elements. */
    const hero = document.querySelector('.dr-hero');
    if (hero) {
      if (hadFallback) hero.classList.add('m-hero-in');
      else nextFrame(() => hero.classList.add('m-hero-in'));
    }

    /* Inner-page intro ----------------------------------------------------- */
    const intro = document.querySelector('.dr-page-intro');
    if (intro) {
      if (hadFallback) intro.classList.add('m-intro-in');
      else nextFrame(() => intro.classList.add('m-intro-in'));
    }

    /* Stagger indices ------------------------------------------------------ */
    staggerGroups.forEach(([containerSelector, childSelector]) => {
      document.querySelectorAll(containerSelector).forEach((group) => {
        const children = group.querySelectorAll(':scope > ' + childSelector);
        children.forEach((child, index) => {
          child.style.setProperty('--m-i', String(Math.min(index, config.maxStagger)));
        });
      });
    });

    /* Reveal targets ------------------------------------------------------- */
    targets = Array.from(document.querySelectorAll(revealSelectors))
      .filter((el) => !el.closest('.dr-hero'));

    header = document.querySelector('.site-header:not(.dr-header--overlay)');

    update();
    attach();

    /* Re-check after fonts and above-the-fold images settle the layout. */
    window.addEventListener('load', schedule, { once: true });
    requestAnimationFrame(update);

    /* Clear the stale fallback only after successful normal initialization. */
    if (hadFallback) {
      nextFrame(() => {
        if (!reduce.matches && supportsIO) html.classList.remove('drade-motion-fallback');
      });
    }

    reduce.addEventListener?.('change', (event) => {
      if (event.matches) {
        pauseAutoplayVideos();
        showAll();
      }
    });
  };

  try {
    init();
  } catch (error) {
    showAll();
  }

  window.addEventListener('pagehide', detach);

  window.addEventListener('pageshow', (event) => {
    if (!event.persisted) return;
    if (reduce.matches) {
      pauseAutoplayVideos();
      showAll();
      return;
    }
    attach();
    schedule();
  });
})();
