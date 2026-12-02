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
 *   data-toast="Message"       headless (hidden) seed element; on load the
 *                              message is lifted into the toast stack and the
 *                              seed removed. data-toast-type sets
 *                              success|error|info. Visible flash messages keep
 *                              using .notice (no-JS safe).
 *   window.showAdminToast(msg, type)  public API for later pages.
 */
(function () {
  'use strict';

  var doc = document;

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
   * Escape closes overlays
   * ------------------------------------------------------------------ */

  doc.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' || e.key === 'Esc') {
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
  }

  if (doc.readyState === 'loading') {
    doc.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
