(() => {
  const subject = document.querySelector('#ticket-subject');
  const message = document.querySelector('#ticket-message');
  const panel = document.querySelector('#ticket-kb-suggestions');
  const results = panel?.querySelector('div');
  if (!subject || !message || !panel || !results) return;
  let timer = 0;
  let controller = null;
  const update = () => {
    window.clearTimeout(timer);
    timer = window.setTimeout(async () => {
      const query = `${subject.value} ${message.value}`.trim().replace(/\s+/g, ' ').slice(0, 180);
      if (query.length < 3) { panel.hidden = true; results.replaceChildren(); return; }
      controller?.abort(); controller = new AbortController();
      try {
        const response = await fetch(`/knowledgebase/suggest.php?q=${encodeURIComponent(query)}`, {signal: controller.signal, credentials: 'same-origin'});
        if (!response.ok) throw new Error('Unavailable');
        const data = await response.json();
        results.replaceChildren(...(data.results || []).map((item) => {
          const link = document.createElement('a'); link.href = item.url; link.target = '_blank'; link.rel = 'noopener'; link.textContent = item.title; return link;
        }));
        panel.hidden = !results.children.length;
      } catch (error) { if (error.name !== 'AbortError') panel.hidden = true; }
    }, 350);
  };
  subject.addEventListener('input', update); message.addEventListener('input', update);
})();
