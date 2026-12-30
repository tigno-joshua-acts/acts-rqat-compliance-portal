document.addEventListener('click', (event) => {
  const btn = event.target.closest('[data-copy-target]');
  if (!btn) return;
  const targetId = btn.getAttribute('data-copy-target');
  const el = targetId ? document.getElementById(targetId) : null;
  if (!el) return;
  const text = (el.textContent || '').trim();
  if (!text) return;
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(text).then(() => {
      const prev = btn.textContent;
      btn.textContent = 'Copied';
      setTimeout(() => { btn.textContent = prev; }, 1500);
    }).catch(() => {});
  }
});
