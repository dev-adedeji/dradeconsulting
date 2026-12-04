/**
 * Drade Consulting - admin console behaviour (v2).
 *
 * Progressive enhancement only: every page works with JS disabled. Plain IIFE
 * with data-* hooks, no frameworks. Contract:
 *
 *   data-confirm="Question?"   on <form> - confirm() before submitting
 *                              (decline / cancel / refund / remove actions).
 *   data-copy="#selector"      on <button> - copy the target field's value;
 *                              shows a toast on success/failure.
 *   data-filter-form           on <form> - marks a filter form.
 *   data-filter-auto           on a select/input inside a filter form - the
 *                              form auto-submits when the value changes.
 *   data-menu-toggle="#id"     on <button aria-expanded> - toggles the target
 *                              dropdown; closes on Escape / outside click.
 *   data-drawer-toggle         on the topbar hamburger - toggles the sidebar
 *                              drawer (<=980px) + scrim + body scroll lock.
 *   data-drawer-scrim          on the scrim element - click closes the drawer.
 *   data-modal-open="#id"      on <button>/<a> - opens the .modal with that id.
 *                              Optional data-modal-date / -start / -end attrs
 *                              prefill inputs name="date"/"start"/"end" inside
 *                              the modal (availability slot editor).
 *   data-modal-close           on a button inside a modal - closes it; clicking
 *                              the backdrop or Escape also closes.
 *   .modal.is-open             server-rendered open state (deep links) is
 *                              picked up on load so focus/Escape work there.
 *                              Without JS every .modal renders inline (CSS
 *                              gates hiding on the html.js class), so forms
 *                              stay reachable and submittable.
 *   data-toast="Message"       headless (hidden) seed element; on load the
 *                              message is lifted into the toast stack and the
 *                              seed removed. data-toast-type sets
 *                              success|error|info. Visible flash messages keep
 *                              using .notice (no-JS safe).
 *   window.showAdminToast(msg, type)  public API for later pages.
 *
 * Motion layer (v2.3, additive - see admin.css "MOTION + INTERACTION LAYER"):
 *   .modal.is-closing       added by closeModal() so CSS can fade the dialog
 *                           out; .is-open is removed after the exit animation
 *                           (skipped entirely under prefers-reduced-motion).
 *   .kpi-value count-up     on dashboard first paint, integer KPI numbers
 *                           count up over ~650ms (skipped for reduced motion,
 *                           empty/zero values and anything non-numeric).
 */
(function () {
  'use strict';

  var doc = document;

  /* ------------------------------------------------------------------ *
   * Motion preference (queried lazily so late OS changes are respected)
   * ------------------------------------------------------------------ */

  var motionQuery = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;

  function motionReduced() {
    return !!(motionQuery && motionQuery.matches);
  }

  /* ------------------------------------------------------------------ *
   * Toasts
   * ------------------------------------------------------------------ */

  var toastStack = null;
  var TOAST_TTL = 4500;

  function ensureToastStack() {
    if (toastStack && doc.body.contains(toastStack)) {
      return toastStack;
    }
    toastStack = doc.querySelector('.toast-stack');
    if (!toastStack) {
      toastStack = doc.createElement('div');
      toastStack.className = 'toast-stack';
      toastStack.setAttribute('role', 'status');
      toastStack.setAttribute('aria-live', 'polite');
      doc.body.appendChild(toastStack);
    }
    return toastStack;
  }

  function dismissToast(el) {
    if (!el || el.dataset.leaving === '1') {
      return;
    }
    el.dataset.leaving = '1';
    el.classList.add('is-leaving');
    window.setTimeout(function () {
      if (el.parentNode) {
        el.parentNode.removeChild(el);
      }
    }, 240);
  }

  function showAdminToast(message, type) {
    var stack = ensureToastStack();
    var toast = doc.createElement('div');
    toast.className = 'toast' + (type === 'success' || type === 'error' || type === 'info' ? ' ' + type : '');
    toast.setAttribute('role', type === 'error' ? 'alert' : 'status');

    var msg = doc.createElement('span');
    msg.className = 'toast-msg';
    msg.textContent = String(message === null || message === undefined ? '' : message);
    toast.appendChild(msg);

    var close = doc.createElement('button');
    close.className = 'toast-close';
    close.type = 'button';
    close.setAttribute('aria-label', 'Dismiss notification');
    close.innerHTML = '&times;';
    close.addEventListener('click', function () {
      dismissToast(toast);
    });
    toast.appendChild(close);

    stack.appendChild(toast);
    while (stack.children.length > 4) {
      if (stack.firstChild) {
        stack.removeChild(stack.firstChild);
      }
    }
    window.setTimeout(function () {
      dismissToast(toast);
    }, TOAST_TTL);
    return toast;
  }

  // Public API for pages built later (booking state changes, settings saves).
  window.showAdminToast = showAdminToast;

  function consumeToastSeeds() {
    var seeds = doc.querySelectorAll('[data-toast]');
    Array.prototype.forEach.call(seeds, function (el) {
      var message = el.getAttribute('data-toast');
      if (message === null || message === '') {
        message = el.textContent ? el.textContent.replace(/^\s+|\s+$/g, '') : '';
      }
      if (message !== '') {
        showAdminToast(message, el.getAttribute('data-toast-type'));
      }
      if (el.parentNode) {
        el.parentNode.removeChild(el);
      }
    });
  }

  /* ------------------------------------------------------------------ *
   * Confirm dialogs (decline / cancel / refund / remove)
   * ------------------------------------------------------------------ */

  doc.addEventListener('submit', function (e) {
    var form = e.target;
    if (form && form.getAttribute && form.hasAttribute('data-confirm')) {
      var question = form.getAttribute('data-confirm') || 'Are you sure?';
      if (!window.confirm(question)) {
        e.preventDefault();
      }
    }
  });

  /* ------------------------------------------------------------------ *
   * Copy-to-clipboard buttons
   * ------------------------------------------------------------------ */

  function copyText(text) {
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(text).then(
        function () { return true; },
        function () { return fallbackCopy(text); }
      );
    }
    return Promise.resolve(fallbackCopy(text));
  }

  function fallbackCopy(text) {
    var field = doc.createElement('textarea');
    field.value = text;
    field.setAttribute('readonly', '');
    field.style.position = 'fixed';
    field.style.left = '-9999px';
    doc.body.appendChild(field);
    field.select();
    var ok = false;
    try {
      ok = doc.execCommand('copy');
    } catch (err) {
      ok = false;
    }
    doc.body.removeChild(field);
    return ok;
  }

  doc.addEventListener('click', function (e) {
    var btn = e.target && e.target.closest ? e.target.closest('[data-copy]') : null;
    if (!btn) {
      return;
    }
    var selector = btn.getAttribute('data-copy');
    var field = selector ? doc.querySelector(selector) : null;
    var text = '';
    if (field) {
      text = typeof field.value === 'string' ? field.value : (field.textContent || '');
    }
    if (text === '') {
      showAdminToast('Nothing to copy yet.', 'error');
      return;
    }
    copyText(text).then(function (ok) {
      showAdminToast(ok ? 'Copied to clipboard.' : 'Copy failed - select the text manually.', ok ? 'success' : 'error');
    });
  });

  /* ------------------------------------------------------------------ *
   * Dropdown menus (user chip, notifications bell)
   * ------------------------------------------------------------------ */

  var openMenuBtn = null;
  var openMenuPop = null;

  function closeMenu() {
    if (openMenuBtn) {
      openMenuBtn.setAttribute('aria-expanded', 'false');
    }
    if (openMenuPop) {
      openMenuPop.hidden = true;
    }
    openMenuBtn = null;
    openMenuPop = null;
  }

  doc.addEventListener('click', function (e) {
    var btn = e.target && e.target.closest ? e.target.closest('[data-menu-toggle]') : null;
    if (btn) {
      var selector = btn.getAttribute('data-menu-toggle') || '';
      var pop = selector ? doc.querySelector(selector) : null;
      if (!pop) {
        return;
      }
      var wasOpen = btn.getAttribute('aria-expanded') === 'true';
      closeMenu();
      if (!wasOpen) {
        pop.hidden = false;
        btn.setAttribute('aria-expanded', 'true');
        openMenuBtn = btn;
        openMenuPop = pop;
      }
      return;
    }
    if (openMenuPop && e.target && openMenuPop.contains(e.target) === false) {
      // Clicked outside the open menu (but not on another toggle).
      closeMenu();
    }
  });

  /* ------------------------------------------------------------------ *
   * Mobile sidebar drawer (<=980px)
   * ------------------------------------------------------------------ */

  var sidebar = doc.getElementById('admin-sidebar');
  var scrim = doc.querySelector('[data-drawer-scrim]');
  var drawerBtn = doc.querySelector('[data-drawer-toggle]');

  function setDrawer(open) {
    if (!sidebar) {
      return;
    }
    sidebar.classList.toggle('is-open', open);
    if (scrim) {
      scrim.hidden = !open;
    }
    if (drawerBtn) {
      drawerBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    doc.body.classList.toggle('drawer-open', open);
  }

  function drawerIsOpen() {
    return !!(sidebar && sidebar.classList.contains('is-open'));
  }

  if (drawerBtn) {
    drawerBtn.addEventListener('click', function () {
      setDrawer(!drawerIsOpen());
    });
  }
  if (scrim) {
    scrim.addEventListener('click', function () {
      setDrawer(false);
    });
  }
  if (sidebar) {
    sidebar.addEventListener('click', function (e) {
      if (e.target && e.target.closest && e.target.closest('a')) {
        setDrawer(false); // navigating: put the drawer away on small screens
      }
    });
  }
  window.addEventListener('resize', function () {
    if (window.innerWidth > 980 && drawerIsOpen()) {
      setDrawer(false);
    }
  });

  /* ------------------------------------------------------------------ *
   * Modals / drawers (inline forms upgraded to dialogs when JS runs)
   * ------------------------------------------------------------------ */

  var FOCUSABLE = 'a[href],button:not([disabled]),input:not([disabled]):not([type="hidden"]),'
    + 'select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';
  var openModalEl = null;
  var modalOpener = null;
  var MODAL_EXIT_MS = 170; // keep in sync with the .16s CSS exit animations
  var modalCloseSeq = 0;

  function firstFocusable(modal) {
    return modal.querySelector('input:not([type="hidden"]):not([disabled]),select,textarea')
      || modal.querySelector('.modal-card');
  }

  function focusModal(modal) {
    var target = firstFocusable(modal);
    if (target) {
      target.focus();
    }
  }

  function lockBody() {
    doc.body.classList.toggle('modal-open', !!doc.querySelector('.modal.is-open'));
  }

  function openModal(modal, opener) {
    if (!modal || !modal.classList.contains('modal')) {
      return;
    }
    if (openModalEl === modal) {
      focusModal(modal);
      return;
    }
    if (openModalEl) {
      closeModal(openModalEl);
    }
    closeMenu();
    openModalEl = modal;
    modalOpener = opener || null;
    // Cancel any pending exit animation from a previous close of this dialog.
    modal.classList.remove('is-closing');
    if (modal.dataset) {
      delete modal.dataset.closing;
      delete modal.dataset.closeToken;
    }
    modal.classList.add('is-open');
    lockBody();
    focusModal(modal);
  }

  function openModalById(id, opener) {
    if (!id) {
      return;
    }
    openModal(doc.getElementById(id), opener);
  }

  function finishModalClose(modal) {
    modal.classList.remove('is-open', 'is-closing');
    if (modal.dataset) {
      delete modal.dataset.closing;
      delete modal.dataset.closeToken;
    }
    lockBody();
  }

  function closeModal(modal) {
    modal = modal || openModalEl;
    if (!modal) {
      return;
    }
    var wasOpen = openModalEl === modal;
    if (wasOpen) {
      openModalEl = null;
      // Return focus immediately so keyboard users never land on <body>
      // during the exit animation.
      if (modalOpener && doc.contains(modalOpener) && typeof modalOpener.focus === 'function') {
        modalOpener.focus();
      }
      modalOpener = null;
    }
    if (!modal.classList.contains('is-open') || (modal.dataset && modal.dataset.closing === '1')) {
      return;
    }
    if (motionReduced()) {
      // Reduced motion: no exit animation, close immediately.
      finishModalClose(modal);
      return;
    }
    // Animate out: .is-closing drives the CSS exit; .is-open stays on until
    // the fade finishes so the dialog is still rendered (pointer-events off).
    modal.dataset.closing = '1';
    modal.dataset.closeToken = String(++modalCloseSeq);
    var token = modal.dataset.closeToken;
    modal.classList.add('is-closing');
    window.setTimeout(function () {
      if (modal.dataset.closeToken === token) {
        finishModalClose(modal);
      }
    }, MODAL_EXIT_MS);
  }

  // Prefill named fields from opener data attrs (availability day/slot editor).
  function prefillFromOpener(opener, modal) {
    if (!opener) {
      return;
    }
    var pairs = [['data-modal-date', 'date'], ['data-modal-start', 'start'], ['data-modal-end', 'end']];
    pairs.forEach(function (pair) {
      var value = opener.getAttribute(pair[0]);
      if (value === null || value === '') {
        return;
      }
      var field = modal.querySelector('input[name="' + pair[1] + '"]');
      if (field) {
        field.value = value;
      }
    });
  }

  doc.addEventListener('click', function (e) {
    var opener = e.target && e.target.closest ? e.target.closest('[data-modal-open]') : null;
    if (opener) {
      // Slot deep links keep their href as the no-JS path; with JS we stay.
      e.preventDefault();
      // Accept both "#id" and bare "id" targets for data-modal-open.
      var target = opener.getAttribute('data-modal-open') || '';
      if (target.charAt(0) === '#') {
        target = target.slice(1);
      }
      var modal = target ? doc.getElementById(target) : null;
      if (modal) {
        prefillFromOpener(opener, modal);
        openModal(modal, opener);
      }
      return;
    }
    if (openModalEl) {
      var closer = e.target && e.target.closest ? e.target.closest('[data-modal-close]') : null;
      if (closer) {
        e.preventDefault();
        closeModal();
        return;
      }
      if (e.target === openModalEl) {
        // Click on the backdrop (not the card) closes.
        closeModal();
      }
    }
  });

  doc.addEventListener('keydown', function (e) {
    if (!openModalEl) {
      return;
    }
    if (e.key === 'Tab') {
      // Focus trap-lite: keep Tab cycling inside the open dialog.
      var focusables = openModalEl.querySelectorAll(FOCUSABLE);
      if (focusables.length === 0) {
        return;
      }
      var first = focusables[0];
      var last = focusables[focusables.length - 1];
      if (e.shiftKey && doc.activeElement === first) {
        e.preventDefault();
        last.focus();
      } else if (!e.shiftKey && doc.activeElement === last) {
        e.preventDefault();
        first.focus();
      } else if (!openModalEl.contains(doc.activeElement)) {
        e.preventDefault();
        focusModal(openModalEl);
      }
    }
  });

  /* ------------------------------------------------------------------ *
   * Filter form auto-submit
   * ------------------------------------------------------------------ */

  doc.addEventListener('change', function (e) {
    var el = e.target;
    if (el && el.hasAttribute && el.hasAttribute('data-filter-auto')) {
      var form = el.closest ? el.closest('[data-filter-form]') : null;
      if (form && typeof form.submit === 'function') {
        form.submit();
      }
    }
  });

  /* ------------------------------------------------------------------ *
   * KPI count-up (first paint only, dashboard stat cards)
   * ------------------------------------------------------------------ */

  var COUNT_DURATION = 650;   // ms - quick enough to never block comprehension
  var COUNT_START_DELAY = 120; // ms - lets the card entrance settle first

  function formatCount(value, decimals, thousands) {
    var s = decimals > 0 ? value.toFixed(decimals) : String(Math.round(value));
    if (thousands) {
      var parts = s.split('.');
      parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
      s = parts.join('.');
    }
    return s;
  }

  function countUpOne(el) {
    if (!el || el.dataset.counted === '1') {
      return;
    }
    el.dataset.counted = '1';
    if (el.classList.contains('is-empty')) {
      return; // muted em-dash placeholders never animate
    }
    var raw = (el.textContent || '').replace(/\s+/g, ' ').replace(/^\s+|\s+$/g, '');
    var match = raw.match(/^([^0-9]*)([\d,]+(?:\.\d+)?)(.*)$/);
    if (!match) {
      return; // "—", "New", ranges... anything non-numeric stays as-is
    }
    var prefix = match[1];
    var numStr = match[2];
    var suffix = match[3];
    var target = parseFloat(numStr.replace(/,/g, ''));
    if (!isFinite(target) || target === 0) {
      return; // zero has nowhere to count from - show the real value
    }
    var thousands = numStr.indexOf(',') !== -1 || target >= 1000;
    var dot = numStr.indexOf('.');
    var decimals = dot !== -1 ? numStr.length - dot - 1 : 0;
    // Screen readers announce the final value, not the animation frames.
    el.setAttribute('aria-label', raw);
    var start = null;
    function frame(ts) {
      if (start === null) {
        start = ts;
      }
      var p = Math.min((ts - start) / COUNT_DURATION, 1);
      var eased = 1 - Math.pow(1 - p, 3); // ease-out cubic
      el.textContent = prefix + formatCount(target * eased, decimals, thousands) + suffix;
      if (p < 1) {
        window.requestAnimationFrame(frame);
      } else {
        el.textContent = raw; // land on the exact server-rendered string
      }
    }
    window.requestAnimationFrame(frame);
  }

  function runCountUps() {
    if (motionReduced()) {
      return; // numbers appear at full value, no motion
    }
    var values = doc.querySelectorAll('.kpi-value');
    Array.prototype.forEach.call(values, function (el) {
      window.setTimeout(function () {
        countUpOne(el);
      }, COUNT_START_DELAY);
    });
  }

  /* ------------------------------------------------------------------ *
   * Escape closes overlays
   * ------------------------------------------------------------------ */

  doc.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' || e.key === 'Esc') {
      if (openModalEl) {
        closeModal();
      }
      closeMenu();
      if (drawerIsOpen()) {
        setDrawer(false);
      }
    }
  });

  /* ------------------------------------------------------------------ *
   * Boot (script is deferred; DOM is ready, guard anyway)
   * ------------------------------------------------------------------ */

  function init() {
    consumeToastSeeds();
    // Server-rendered open modals (deep links like ?edit=2 or ?start=&end=)
    // register here so Escape, the focus trap and body lock apply to them too.
    Array.prototype.forEach.call(doc.querySelectorAll('.modal.is-open'), function (modal) {
      openModal(modal, null);
    });
    runCountUps();
  }

  if (doc.readyState === 'loading') {
    doc.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
