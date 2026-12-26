(() => {
  const dialog = document.getElementById('create-booking-dialog');
  if (!dialog) return;
  const venue = dialog.querySelector('[name="venue"]');
  const purpose = dialog.querySelector('[name="purpose"]');
  // Build actual native options instead of hiding optgroups, which some
  // browser select popups do not refresh reliably inside a dialog.
  const choices = new Map(Array.from(purpose.querySelectorAll('[data-purpose-space]'), group => [
    group.dataset.purposeSpace,
    Array.from(group.querySelectorAll('option'), option => ({ value: option.value, label: option.textContent }))
  ]));
  function updatePurposes() {
    const previous = purpose.value;
    const options = choices.get(venue.value) || [];
    const placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.textContent = options.length ? 'Select purpose' : 'Choose a space first';
    purpose.replaceChildren(placeholder);
    options.forEach(choice => {
      const option = document.createElement('option');
      option.value = choice.value;
      option.textContent = choice.label;
      purpose.append(option);
    });
    purpose.disabled = options.length === 0;
    purpose.value = options.some(option => option.value === previous) ? previous : '';
  }
  venue.addEventListener('change', updatePurposes);
  updatePurposes();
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
