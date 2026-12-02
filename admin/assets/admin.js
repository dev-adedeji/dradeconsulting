/* Drade Consulting - admin console interactions (vanilla JS, no deps).
 *
 * Responsibilities (progressive enhancement only; forms work without JS):
 *   1. Confirm destructive/irreversible actions (decline, cancel, refund,
 *      delete block) before a form is submitted.
 *   2. Auto-submit the filter form when a select changes (tabs are links, so
 *      they need no JS).
 *   3. Copy a generated payment link to the clipboard.
 */
(() => {
  'use strict';

  const $ = (selector, root = document) => root.querySelector(selector);
  const $$ = (selector, root = document) => Array.from(root.querySelectorAll(selector));

  // 1. Confirmation dialogs -------------------------------------------------
  $$('[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (event) => {
      const message = form.getAttribute('data-confirm') || 'Are you sure?';
      if (!window.confirm(message)) {
        event.preventDefault();
      }
    });
  });

  // 2. Auto-submit filter selects ------------------------------------------
  const filterForm = $('[data-filter-form]');
  if (filterForm) {
    $$('[data-filter-auto]', filterForm).forEach((control) => {
      control.addEventListener('change', () => filterForm.submit());
    });
  }

  // 3. Copy payment link ----------------------------------------------------
  $$('[data-copy]').forEach((button) => {
    button.addEventListener('click', async () => {
      const targetSelector = button.getAttribute('data-copy');
      const target = targetSelector ? $(targetSelector) : null;
      if (!target) return;

      const value = 'value' in target && target.value ? target.value : target.textContent || '';
      const original = button.textContent;

      try {
        if (navigator.clipboard && navigator.clipboard.writeText) {
          await navigator.clipboard.writeText(value.trim());
        } else {
          const helper = document.createElement('textarea');
          helper.value = value.trim();
          helper.setAttribute('readonly', 'readonly');
          helper.style.position = 'absolute';
          helper.style.left = '-9999px';
          document.body.appendChild(helper);
          helper.select();
          document.execCommand('copy');
          document.body.removeChild(helper);
        }
        button.textContent = 'Copied';
      } catch (error) {
        button.textContent = 'Copy failed';
      }

      window.setTimeout(() => { button.textContent = original; }, 1800);
    });
  });
})();
