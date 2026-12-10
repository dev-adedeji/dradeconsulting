(() => {
  const dialog = document.getElementById('create-booking-dialog');
  if (!dialog) return;
  const trigger = document.createElement('button');
  trigger.type = 'button';
  trigger.className = 'btn';
  trigger.textContent = 'Create booking';
  trigger.setAttribute('aria-haspopup', 'dialog');
  trigger.setAttribute('aria-controls', dialog.id);
  const toolbar = document.querySelector('.toolbar') || document.querySelector('.dashboard');
  toolbar.prepend(trigger);
  trigger.addEventListener('click', () => dialog.showModal());
  dialog.querySelector('[data-close-create]').addEventListener('click', () => dialog.close());
  dialog.querySelector('.create-booking-actions a').addEventListener('click', event => {
    event.preventDefault();
    dialog.close();
  });
  dialog.addEventListener('close', () => trigger.focus());
  if (new URLSearchParams(window.location.search).get('create') === '1') dialog.showModal();
})();
