/* AllStore :: product-detail option chooser (variant / size).
 *
 * The shopper must pick a size explicitly: nothing is preselected, and
 * "Add to cart" is stopped with a clear message until a choice is made.
 * The chosen variant also drives the price, SKU, stock line and the gallery
 * image, so what the shopper sees is what goes into the cart.
 */
/* Gallery: thumbnails switch the main image, and a swipe on the photo does the
 * same. This runs on every product page, with or without size options — it used
 * to live behind the option-group guard, so products without variants had dead
 * thumbnails. */
(() => {
  'use strict';
  /* A <img> with srcset keeps painting the old candidate when only .src changes,
   * so every switch also swaps (or clears) the srcset/sizes pair. */
  const paintImage = (img, source) => {
    if (!img || !source) return;
    const url = source.getAttribute('data-pdp-thumb');
    if (!url) return;
    const set = source.getAttribute('data-pdp-srcset') || '';
    if (set) {
      img.setAttribute('srcset', set);
      const sizes = source.getAttribute('data-pdp-sizes');
      if (sizes) img.setAttribute('sizes', sizes); else img.removeAttribute('sizes');
    } else {
      img.removeAttribute('srcset');
      img.removeAttribute('sizes');
    }
    img.src = url;
  };
  window.AllStorePaint = paintImage;
  const mainWrap = document.querySelector('[data-pdp-main]');
  const mainImg = mainWrap ? mainWrap.querySelector('img') : null;
  const thumbs = Array.from(document.querySelectorAll('[data-pdp-thumb]'));
  if (mainImg && thumbs.length) {
    const show = (index) => {
      const thumb = thumbs[(index + thumbs.length) % thumbs.length];
      const url = thumb.getAttribute('data-pdp-thumb');
      if (!url) return;
      paintImage(mainImg, thumb);
      const alt = thumb.getAttribute('data-pdp-alt');
      if (alt) mainImg.alt = alt;
      mainWrap.classList.remove('zoomed');
      thumbs.forEach((t) => {
        const on = t === thumb;
        t.classList.toggle('active', on);
        t.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
      current = thumbs.indexOf(thumb);
    };
    let current = Math.max(0, thumbs.findIndex((t) => t.classList.contains('active')));
    thumbs.forEach((t, i) => t.addEventListener('click', () => show(i)));
    // Touch swipe left/right on the main photo.
    let startX = 0; let startY = 0;
    mainWrap.addEventListener('touchstart', (e) => {
      const t = e.changedTouches[0]; startX = t.clientX; startY = t.clientY;
    }, { passive: true });
    mainWrap.addEventListener('touchend', (e) => {
      if (thumbs.length < 2) return;
      const t = e.changedTouches[0];
      const dx = t.clientX - startX; const dy = t.clientY - startY;
      if (Math.abs(dx) < 45 || Math.abs(dx) < Math.abs(dy)) return;
      show(current + (dx < 0 ? 1 : -1));
    }, { passive: true });
  }
})();

(() => {
  'use strict';
  const groups = Array.from(document.querySelectorAll('[data-option-group][data-option-required]'));
  if (!groups.length) return;

  const money = (cents) => {
    const n = Number(cents || 0) / 100;
    const symbol = document.body.dataset.currencySymbol || '৳';
    return symbol + n.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  };
  const toast = (type, message) => window.AllStore?.toast?.(type, message);

  const mainImage = () => document.querySelector('[data-pdp-main] img');
  const thumbs = () => Array.from(document.querySelectorAll('[data-pdp-thumb]'));

  const activateThumbFor = (url) => {
    if (!url) return;
    const img = mainImage();
    const match = thumbs().find((t) => t.getAttribute('data-pdp-thumb') === url);
    if (img) {
      const paint = window.AllStorePaint;
      if (match && typeof paint === 'function') paint(img, match); else img.src = url;
    }
    if (!match) return;
    thumbs().forEach((t) => {
      t.classList.toggle('active', t === match);
      t.setAttribute('aria-pressed', t === match ? 'true' : 'false');
    });
  };

  groups.forEach((group) => {
    const chips = Array.from(group.querySelectorAll('[data-option]'));
    const hidden = group.querySelector('[data-pdp-variant], input[type="hidden"]');
    const summary = group.querySelector('[data-option-summary]');
    const hint = group.querySelector('[data-option-hint]');
    const label = group.dataset.optionLabel || 'option';
    let selected = null;

    const clearError = () => {
      group.classList.remove('has-error');
      if (hint) { hint.classList.remove('is-error'); hint.hidden = selected !== null; }
    };

    const select = (chip) => {
      if (!chip || chip.getAttribute('aria-disabled') === 'true') {
        if (chip) toast('error', chip.dataset.optionName + ' is out of stock.');
        return;
      }
      selected = chip;
      chips.forEach((c) => {
        const on = c === chip;
        c.classList.toggle('active', on);
        c.setAttribute('aria-checked', on ? 'true' : 'false');
      });
      if (hidden) hidden.value = chip.dataset.variantId || chip.dataset.optionValue || '';
      if (summary) {
        // A chip with no data-stock comes from a shop that does not count stock:
        // say "in stock" rather than reading the missing number as zero.
        const tracks = chip.hasAttribute('data-stock');
        const stock = parseInt(chip.dataset.stock || '0', 10);
        const note = !tracks ? ' · in stock' : (stock <= 0 ? ' · out of stock' : (stock <= 5 ? ' · only ' + stock + ' left' : ' · in stock'));
        summary.textContent = 'Selected: ' + chip.dataset.optionName + note;
      }
      clearError();

      // A live flash price caps every size: picking XL must not quietly show the
      // regular price again, because the cart will charge the flash price.
      const price = document.querySelector('[data-pdp-price]');
      const flash = price ? parseInt(price.dataset.pdpFlash || '0', 10) : 0;
      const base = price ? parseInt(price.dataset.pdpBase || '0', 10) : 0;
      const raw = parseInt(chip.dataset.price || '0', 10);
      // A size saved before the product had a price carries 0; showing "৳0.00"
      // there is worse than showing the product price, so fall back to it.
      const variantPrice = raw > 0 ? raw : base;
      const paid = (flash > 0 && flash <= variantPrice) ? flash : variantPrice;
      if (price && paid > 0) price.textContent = money(paid);
      const compare = document.querySelector('[data-pdp-compare]');
      const was = flash > 0 ? Math.max(parseInt(chip.dataset.optionCompare || '0', 10), variantPrice) : parseInt(chip.dataset.optionCompare || '0', 10);
      if (compare && was > paid) {
        compare.textContent = money(was);
        compare.hidden = false;
      } else if (compare) {
        compare.hidden = true;
      }
      const sku = document.querySelector('[data-pdp-sku]');
      if (sku && chip.dataset.sku) sku.textContent = chip.dataset.sku;
      // No stock attribute at all means "this size does not track stock": keep the
      // page's own line instead of inventing an "Out of stock" state.
      const knowsStock = chip.hasAttribute('data-stock');
      const n = parseInt(chip.dataset.stock || '0', 10);
      const stockLine = document.querySelector('[data-pdp-stock]');
      if (stockLine && knowsStock) {
        stockLine.textContent = n > 0 ? 'In stock (' + n + ' available)' : 'Out of stock';
        stockLine.className = n > 0 ? 'text-success' : 'text-danger';
      }
      document.querySelectorAll('.pdp-actions [data-add-to-cart]').forEach((btn) => {
        btn.dataset.variantId = chip.dataset.variantId || '';
        btn.disabled = knowsStock && n <= 0;
      });
      if (chip.dataset.image) activateThumbFor(chip.dataset.image);
    };

    chips.forEach((chip, index) => {
      chip.addEventListener('click', () => select(chip));
      chip.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          select(chip);
          return;
        }
        if (!['ArrowRight', 'ArrowLeft', 'ArrowUp', 'ArrowDown'].includes(e.key)) return;
        e.preventDefault();
        const step = (e.key === 'ArrowRight' || e.key === 'ArrowDown') ? 1 : -1;
        const next = chips[(index + step + chips.length) % chips.length];
        next.focus();
      });
    });

    // Block "Add to cart" until the shopper has chosen an option. Capture phase
    // so the shared cart handler never sees the click.
    document.addEventListener('click', (e) => {
      const addBtn = e.target.closest('[data-add-to-cart]');
      if (!addBtn || !group.isConnected) return;
      if (selected) return;
      e.preventDefault();
      e.stopPropagation();
      group.classList.add('has-error');
      if (hint) { hint.classList.add('is-error'); hint.hidden = false; }
      group.scrollIntoView({ behavior: 'smooth', block: 'center' });
      toast('error', 'Choose ' + (group.dataset.optionLabel === 'Size' ? 'a size' : 'an option') + ' first.');
    }, true);

    // Keep the hidden field in sync if the browser restores form state.
    if (hidden && hidden.value) {
      const preset = chips.find((c) => (c.dataset.variantId || '') === hidden.value);
      if (preset) select(preset);
    }
  });
})();
