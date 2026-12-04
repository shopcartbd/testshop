/* Flash sale screen helpers: catalogue picker, live discount preview and the
   photo drop-zone counter. External file because the admin CSP blocks inline JS. */
(() => {
  'use strict';

  /* ------------------------------------------- catalogue picker */
  const grid = document.getElementById('pickGrid');
  if (grid) {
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
    refresh();
  }

  /* ------------------------------------------- confirm on destructive forms */
  document.querySelectorAll('[data-confirm-empty]').forEach((form) => {
    form.addEventListener('submit', (e) => {
      if (!window.confirm('Remove every product from this campaign?')) e.preventDefault();
    });
  });

  /* ------------------------------------------- live discount preview */
  const price = document.getElementById('fp_price');
  const sale = document.getElementById('fp_sale');
  if (price && sale) {
    const out = document.createElement('span');
    out.className = 'flash-disc-preview';
    sale.insertAdjacentElement('afterend', out);
    const paint = () => {
      const p = parseFloat(price.value || '0');
      const s = parseFloat(sale.value || '0');
      if (p > 0 && s > 0 && s < p) {
        out.textContent = Math.round(((p - s) / p) * 100) + '% off';
      } else if (p > 0 && s >= p && s > 0) {
        out.textContent = 'Flash price must be lower';
      } else {
        out.textContent = '';
      }
    };
    price.addEventListener('input', paint);
    sale.addEventListener('input', paint);
    paint();
  }

  /* ------------------------------------------- photo preview count */
  const files = document.getElementById('flash_files');
  const preview = document.getElementById('flashPreview');
  if (files && preview) {
    files.addEventListener('change', () => {
      const n = (files.files || []).length;
      if (!n) return;
      const note = document.createElement('span');
      note.className = 'field-hint';
      note.textContent = n + ' photo(s) ready — they upload when you tap “Add product to the sale”.';
      preview.appendChild(note);
    });
  }
})();
