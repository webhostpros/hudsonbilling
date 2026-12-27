document.querySelectorAll('[data-kb-editor]').forEach((editor) => {
  const rich = editor.querySelector('.kb-rich-editor');
  const source = editor.querySelector('.kb-source-editor');
  const hidden = editor.querySelector('textarea[name="body_html"]');
  const toggle = editor.querySelector('[data-source-toggle]');
  const toolbar = editor.querySelector('.kb-editor-toolbar');
  if (!rich || !source || !hidden || !toggle || !toolbar) return;

  toolbar.addEventListener('click', (event) => {
    const button = event.target.closest('[data-command]');
    if (!button || source.hidden === false) return;
    event.preventDefault();
    const command = button.dataset.command;
    let value = button.dataset.value || null;
    if (command === 'createLink') value = window.prompt('Link URL', 'https://');
    if (command === 'createLink' && !value) return;
    rich.focus();
    document.execCommand(command, false, value);
  });

  toggle.addEventListener('click', () => {
    if (source.hidden) {
      source.value = rich.innerHTML;
      source.hidden = false;
      rich.hidden = true;
      toggle.textContent = 'Editor';
    } else {
      rich.innerHTML = source.value;
      source.hidden = true;
      rich.hidden = false;
      toggle.textContent = 'HTML';
    }
  });

  editor.closest('form')?.addEventListener('submit', () => {
    hidden.value = source.hidden ? rich.innerHTML : source.value;
  });
});
