/* =====================================================================
   AllStore :: shop, filters, product detail
   ===================================================================== */
(() => {
  'use strict';
  const AS = window.AllStore;
  const qs = (s, r = document) => r.querySelector(s);
  const qsa = (s, r = document) => Array.from(r.querySelectorAll(s));
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[c]));
  /* Cloudinary auto format/quality (mirrors Helpers::imageUrl) */
  const cvUrl = (url, w) => {
    const u = String(url || '');
    if (!u.includes('/image/upload/')) return u;
    return u.replace('/image/upload/', '/image/upload/f_auto,q_auto' + (w ? ',w_' + w + ',c_limit' : '') + '/');
  };
  const money = c => (document.body.dataset.currencySymbol || '$') + (Number(c || 0) / 100).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');

  /* --------------------------------------------------------- filter form */
  const filterForm = qs('[data-filter-form]');
  if (filterForm) {
    qsa('input[type="checkbox"], input[type="radio"], select', filterForm).forEach(el => {
      el.addEventListener('change', () => { if (!el.dataset.noAuto) filterForm.requestSubmit(); });
    });
    qs('[data-filter-reset]')?.addEventListener('click', () => { window.location.href = location.pathname; });
  }
  qs('[data-sort]')?.addEventListener('change', e => {
    const url = new URL(location.href);
    url.searchParams.set('sort', e.target.value);
    url.searchParams.delete('page');
    location.href = url.toString();
  });
  qs('[data-per-page]')?.addEventListener('change', e => {
    const url = new URL(location.href);
    url.searchParams.set('per_page', e.target.value);
    url.searchParams.delete('page');
    location.href = url.toString();
  });

  /* ---------------------------------------------------------- load more */
  const loadMore = qs('[data-load-more]');
  if (loadMore) {
    loadMore.addEventListener('click', async () => {
      const grid = qs('[data-product-grid]');
      if (!grid) return;
      const page = parseInt(loadMore.dataset.page || '2', 10);
      const url = new URL('/api/products', location.origin);
      new URL(location.href).searchParams.forEach((v, k) => { if (k !== 'page') url.searchParams.set(k, v); });
      url.searchParams.set('page', String(page));
      url.searchParams.set('per_page', loadMore.dataset.perPage || '12');
      loadMore.disabled = true; loadMore.textContent = 'Loading…';
      const skeletonCount = Math.min(4, Math.max(0, Number(loadMore.dataset.perPage || 12) - 0) || 4);
      const skeletons = document.createElement('div');
      skeletons.className = 'skeleton-row';
      skeletons.setAttribute('aria-hidden', 'true');
      skeletons.innerHTML = Array.from({ length: Math.min(4, skeletonCount) }, () => '<span class="skeleton-card"><span class="skeleton-media"></span><span class="skeleton-line"></span><span class="skeleton-line short"></span></span>').join('');
      grid.after(skeletons);
      try {
        const res = await fetch(url.toString(), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
        const json = await res.json();
        if (!json.success) throw new Error(json.message);
        (json.data.items || []).forEach(p => grid.insertAdjacentHTML('beforeend', productCard(p)));
        AS?.setCounts?.(json.data);
        if (page >= (json.data.pages || 1)) { loadMore.remove(); }
        else { loadMore.dataset.page = String(page + 1); loadMore.textContent = 'Load more products'; }
      } catch (err) { AS?.toast?.('error', err.message || 'Could not load more products.'); loadMore.textContent = 'Load more products'; }
      finally { skeletons.remove(); loadMore.disabled = false; }
    });
  }

  /* Same card the server renders, so "Load more" never appends a card that
     looks like an older version of the shop. */
  function productCard(p) {
    const image = esc(cvUrl(p.image_url || '/assets/img/products/headphones.jpg', 480));
    const href = '/product/' + encodeURIComponent(p.slug);
    const catalogue = Number(p.price_cents || 0);
    const sale = Number(p.sale_price_cents || 0);
    const price = (sale > 0 && sale < catalogue) ? sale : catalogue;
    const compare = (sale > 0 && sale < catalogue) ? Math.max(Number(p.compare_cents || 0), catalogue) : Number(p.compare_cents || 0);
    const off = compare > price ? Math.round((compare - price) / compare * 100) : 0;
    const ratingCount = Number(p.rating_count || 0);
    const rating = ratingCount > 0
      ? '<div class="product-rating"><span class="mk-rating-num">' + esc(String(p.rating_avg || '')) + ' ★</span><span class="product-reviews">(' + ratingCount + ')</span></div>'
      : '<div class="product-rating is-empty"><span class="product-reviews">New in store</span></div>';
    const verified = Number(p.is_verified || 0) > 0
      ? '<span class="mk-verified"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M20 6 9 17l-5-5"/></svg>Verified</span>'
      : '';
    const brand = p.brand_name ? '<span class="mk-brand">' + esc(p.brand_name) + '</span>' : '';
    const eyebrow = (verified || brand) ? '<div class="mk-eyebrow">' + verified + brand + '</div>' : '';
    const stock = Number(p.stock || 0);
    const stockChip = (stock > 0 && stock <= 8) ? '<span class="product-stock-chip">Only ' + stock + ' left</span>' : '';
    const variable = String(p.product_type || '') === 'variable';
    const optionWord = p.variant_label ? String(p.variant_label) : 'options';
    const cta = variable
      ? '<a class="product-cta is-select" href="' + href + '">Choose ' + esc(optionWord.toLowerCase()) + '</a>'
      : '<button type="button" class="product-cta" data-add-to-cart="' + esc(p.id) + '" data-qty="1">Add to Cart</button>';
    return '<article class="product-card' + (off ? ' has-deal' : '') + '">' +
      '<div class="product-media"><a class="product-link" href="' + href + '"><img src="' + image + '" alt="' + esc(p.name) + '" loading="lazy" decoding="async"></a>' +
      '<div class="product-quick"><button type="button" class="product-wish" data-wishlist="' + esc(p.id) + '" aria-label="Add to wishlist"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1.1-1.1a5.5 5.5 0 0 0-7.8 7.8l1.1 1.1L12 21.2l7.8-7.7 1.1-1.1a5.5 5.5 0 0 0-.1-7.8Z"/></svg></button>' +
      '<button type="button" data-quick-view="' + esc(p.slug) + '" aria-label="Quick view ' + esc(p.name) + '" title="Quick view"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M2.2 12S5.8 5.5 12 5.5 21.8 12 21.8 12 18.2 18.5 12 18.5 2.2 12 2.2 12Z"/><circle cx="12" cy="12" r="3.2"/></svg></button></div></div>' +
      '<div class="product-body">' + eyebrow +
      '<a class="product-name" href="' + href + '">' + esc(p.name) + '</a>' + rating +
      '<div class="product-price">' +
      (off ? '<span class="mk-deal"><span class="off">' + off + '%</span><span class="was">' + money(compare) + '</span></span>' : '') +
      '<span class="now">' + money(price) + '</span></div>' + stockChip +
      '<div class="product-add">' + cta + '</div>' +
      '</div></article>';
  }

  /* ------------------------------------------------------------- gallery */
  const main = qs('[data-gallery-main]');
  if (main) {
    qsa('[data-gallery-thumb]').forEach(btn => {
      btn.addEventListener('click', () => {
        qsa('[data-gallery-thumb]').forEach(x => x.classList.remove('active'));
        btn.classList.add('active');
        const img = main.querySelector('img');
        img.src = btn.dataset.galleryThumb;
        img.alt = btn.dataset.alt || img.alt;
        main.classList.remove('zoomed');
      });
    });
    main.addEventListener('click', () => main.classList.toggle('zoomed'));
  }

  /* ------------------------------------------------------------- variants
     Scope this legacy block to the option group of THIS product page. The
     selector used to match every [data-variant] in the document, and a product
     card's "View details" link carries data-variant="size" too — so on a page
     whose own option buttons are the newer [data-option-chip] ones, the auto
     "preselect the first option" below clicked the first related product and
     ping-ponged between two product pages forever. */
  const variantHidden = qs('[data-pdp-variant]');
  const optionWrap = qs('[data-option-chips]') || qs('.variant-options');
  const optionButtons = optionWrap ? Array.from(optionWrap.querySelectorAll('button[data-variant]')) : [];
  optionButtons.forEach(btn => {
    btn.addEventListener('click', () => {
      if (btn.classList.contains('disabled')) return;
      optionButtons.forEach(x => x.classList.remove('active'));
      btn.classList.add('active');
      if (variantHidden) variantHidden.value = btn.dataset.variantId || '';
      const price = qs('[data-pdp-price]'); if (price) price.textContent = money(btn.dataset.price);
      const old = qs('[data-pdp-compare]'); if (old && btn.dataset.compare) old.textContent = money(btn.dataset.compare);
      const sku = qs('[data-pdp-sku]'); if (sku) sku.textContent = btn.dataset.sku || '';
      const stock = qs('[data-pdp-stock]');
      if (stock) {
        const n = parseInt(btn.dataset.stock || '0', 10);
        stock.textContent = n > 0 ? 'In stock (' + n + ' available)' : 'Out of stock';
        stock.className = n > 0 ? 'text-success' : 'text-danger';
      }
      const addButtons = qsa('.pdp-actions [data-add-to-cart]');
      addButtons.forEach(a => { a.disabled = parseInt(btn.dataset.stock || '0', 10) <= 0; });
      const img = btn.dataset.image; if (img && main) main.querySelector('img').src = img;
      addButtons.forEach(a => { a.dataset.variantId = btn.dataset.variantId || ''; });
    });
  });
  // Preselect the first available option so Add to cart never sends an empty
  // variant id when the shopper taps immediately. Only ever a real option
  // button inside the option group — never a link.
  const firstAvailableVariant = optionButtons.find(b => !b.classList.contains('disabled'));
  if (firstAvailableVariant && variantHidden && variantHidden.value === '') {
    firstAvailableVariant.click();
  }

  /* ------------------------------------------------------------- PDP tabs */
  qsa('[data-tab]').forEach(btn => {
    btn.addEventListener('click', () => {
      qsa('[data-tab]').forEach(x => x.classList.remove('active'));
      qsa('[data-tab-panel]').forEach(x => x.classList.remove('active'));
      btn.classList.add('active');
      qs('[data-tab-panel="' + btn.dataset.tab + '"]')?.classList.add('active');
    });
  });

  /* ------------------------------------------------------------ review form */
  const reviewForm = qs('[data-review-form]');
  reviewForm?.addEventListener('submit', async e => {
    e.preventDefault();
    const data = Object.fromEntries(new FormData(reviewForm).entries());
    try {
      const json = await AS.post('/api/reviews/create', data);
      AS.toast('success', json.message);
      reviewForm.reset();
    } catch (err) { AS.toast('error', err.message); }
  });
})();
