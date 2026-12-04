/* Flash sale product picker: search, category filter, select-all and a live
   "N selected" counter. No inline handlers so the admin CSP stays strict. */
(() => {
  'use strict';
  const grid = document.getElementById('pickGrid');
  if (!grid) return;
  const search = document.getElementById('pickSearch');
  const cat = document.getElementById('pickCat');
  const countEl = document.getElementById('pickCount');
  const submit = document.getElementById('pickSubmit');
  const tiles = Array.from(grid.querySelectorAll('.pick-tile'));
  const boxes = tiles.map((t) => t.querySelector('input[type=checkbox]')).filter(Boolean);
  const visible = () => tiles.filter((t) => !t.hidden);

  const refresh = () => {
    const picked = boxes.filter((b) => b.checked && !b.disabled).length;
    if (countEl) countEl.textContent = picked + ' selected';
    if (submit) submit.disabled = picked === 0;
  };

  const filter = () => {
    const q = (search ? search.value : '').trim().toLowerCase();
    const c = cat ? cat.value : '';
    tiles.forEach((t) => {
      const hay = ((t.dataset.name || '') + ' ' + (t.dataset.sku || '')).toLowerCase();
      t.hidden = (q !== '' && !hay.includes(q)) || (c !== '' && (t.dataset.cat || '') !== c);
    });
  };

  if (search) search.addEventListener('input', filter);
  if (cat) cat.addEventListener('change', filter);
  grid.addEventListener('change', (e) => {
    if (e.target && e.target.matches('input[type=checkbox]')) refresh();
  });

  const all = document.getElementById('pickAll');
  if (all) all.addEventListener('click', () => {
    visible().forEach((t) => { const b = t.querySelector('input[type=checkbox]'); if (b && !b.disabled) b.checked = true; });
    refresh();
  });
  const none = document.getElementById('pickNone');
  if (none) none.addEventListener('click', () => {
    boxes.forEach((b) => { b.checked = false; });
    refresh();
  });

  /* "Empty the campaign" needs a confirmation; inline onsubmit is blocked by CSP. */
  document.querySelectorAll('[data-confirm-empty]').forEach((form) => {
    form.addEventListener('submit', (e) => {
      if (!window.confirm('Remove every product from this campaign?')) e.preventDefault();
    });
  });

  refresh();
})();
