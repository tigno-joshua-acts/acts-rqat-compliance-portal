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

function filterExcelGrid() {
  const grid = document.getElementById('instrument-excel-grid');
  if (!grid) return;
  const partFilter = (document.getElementById('filter-part')?.value || 'ALL').toUpperCase();
  const statusFilter = (document.getElementById('filter-status')?.value || 'ALL').toUpperCase();
  const q = (document.getElementById('filter-search')?.value || '').trim().toLowerCase();

  grid.querySelectorAll('tbody tr').forEach((tr) => {
    const part = (tr.getAttribute('data-part') || '').toUpperCase();
    const status = (tr.getAttribute('data-status') || '').toUpperCase();
    const text = (tr.textContent || '').toLowerCase();
    const okPart = partFilter === 'ALL' || part === partFilter;
    const okStatus = statusFilter === 'ALL' || status === statusFilter;
    const okSearch = q === '' || text.includes(q);
    tr.style.display = (okPart && okStatus && okSearch) ? '' : 'none';
  });
}

document.addEventListener('input', (event) => {
  if (event.target.closest('#instrument-filter-bar')) {
    filterExcelGrid();
  }
});
document.addEventListener('change', (event) => {
  if (event.target.closest('#instrument-filter-bar')) {
    filterExcelGrid();
  }
});
