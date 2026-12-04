/* Flash sale screen: live discount preview, photo counter and the confirm
   prompt for "Empty". External file — the admin CSP blocks inline scripts. */
(() => {
  'use strict';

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
      } else if (p > 0 && s > 0 && s >= p) {
        out.textContent = 'must be lower than the regular price';
      } else {
        out.textContent = '';
      }
    };
    price.addEventListener('input', paint);
    sale.addEventListener('input', paint);
    paint();
  }

  const files = document.getElementById('flash_files');
  const preview = document.getElementById('flashPreview');
  if (files && preview) {
    files.addEventListener('change', () => {
      const n = (files.files || []).length;
      if (!n) return;
      const note = document.createElement('span');
      note.className = 'field-hint';
      note.textContent = n + ' photo(s) ready — they upload when you tap “Add to the sale”.';
      preview.appendChild(note);
    });
  }

  document.querySelectorAll('[data-confirm-empty]').forEach((form) => {
    form.addEventListener('submit', (e) => {
      if (!window.confirm('Remove every product from this campaign?')) e.preventDefault();
    });
  });
})();
