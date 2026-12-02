/* =====================================================================
   AllStore :: shared storefront UI v2
   Page progress · mini cart · PDP sticky bar · photo lightbox ·
   gallery swipe · recent searches · scroll reveal
   Loaded on every storefront page, after app.js.
   ===================================================================== */
(() => {
  'use strict';

  const qs = (s, r = document) => r.querySelector(s);
  const qsa = (s, r = document) => Array.from(r.querySelectorAll(s));
  const money = (cents) => {
    const symbol = document.body.dataset.currencySymbol || '৳';
    return symbol + (Number(cents || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  };
  const esc = (v) => String(v == null ? '' : v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  /* ------------------------------------------------------- page progress */
  const progress = qs('#pageProgress');
  if (progress) {
    let timer = null;
    const start = () => {
      progress.classList.remove('done');
      progress.classList.add('active');
      progress.style.width = '18%';
      clearTimeout(timer);
      timer = setTimeout(() => { progress.style.width = '72%'; }, 180);
    };
    const finish = () => {
      clearTimeout(timer);
      progress.style.width = '100%';
      progress.classList.add('done');
      setTimeout(() => { progress.classList.remove('active', 'done'); progress.style.width = '0'; }, 300);
    };
    document.addEventListener('click', (e) => {
      const link = e.target.closest('a[href]');
      if (!link) return;
      if (e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) return;
      if (link.target && link.target !== '_self') return;
      if (link.hasAttribute('download') || link.dataset.noProgress === '1') return;
      const url = new URL(link.href, location.href);
      if (url.origin !== location.origin) return;
      if (url.pathname === location.pathname && url.search === location.search && url.hash) return;
      start();
    });
    window.addEventListener('pageshow', finish);
    window.addEventListener('beforeunload', () => { progress.style.width = '100%'; });
  }

  /* ------------------------------------------------------ scroll reveal */
  const revealTargets = qsa('[data-reveal-auto]').length
    ? qsa('[data-reveal-auto]')
    : qsa('.page-home section[data-section], .page-home .promo-grid');
  if (revealTargets.length && 'IntersectionObserver' in window) {
    document.documentElement.classList.add('js-reveal');
    revealTargets.forEach((el) => el.setAttribute('data-reveal', ''));
    const io = new IntersectionObserver((entries) => {
      entries.forEach((entry) => {
        if (!entry.isIntersecting) return;
        entry.target.classList.add('is-in');
        io.unobserve(entry.target);
      });
    }, { rootMargin: '0px 0px -8% 0px', threshold: 0.08 });
    revealTargets.forEach((el) => io.observe(el));
    // Safety net: if the observer never fires (old engine, printing, bfcache),
    // show everything rather than leaving content invisible.
    setTimeout(() => revealTargets.forEach((el) => el.classList.add('is-in')), 2600);
  }

  /* ----------------------------------------------------------- mini cart */
  const miniCart = qs('#miniCart');
  const miniScrim = qs('.mini-cart-scrim');
  const miniBody = qs('[data-mini-cart-body]');
  const miniTotal = qs('[data-mini-cart-total]');

  const closeMiniCart = () => {
    if (!miniCart || !miniCart.classList.contains('open')) return;
    miniCart.classList.remove('open');
    miniCart.setAttribute('aria-hidden', 'true');
    if (miniScrim) miniScrim.hidden = true;
    document.documentElement.classList.remove('mini-cart-open');
  };
  const openMiniCart = () => {
    if (!miniCart) return;
    miniCart.classList.add('open');
    miniCart.setAttribute('aria-hidden', 'false');
    if (miniScrim) miniScrim.hidden = false;
    document.documentElement.classList.add('mini-cart-open');
    qs('[data-mini-cart-close]', miniCart)?.focus({ preventScroll: true });
  };

  const renderMiniCart = (data) => {
    if (!miniBody) return;
    const items = (data && data.items) || [];
    if (!items.length) {
      miniBody.innerHTML = '<p class="mini-cart-empty">Your cart is empty.</p>';
    } else {
      miniBody.innerHTML = items.slice(0, 5).map((it) => {
        const name = esc(it.name || 'Product');
        const variant = it.variant_name ? '<div class="meta">' + esc(it.variant_name) + '</div>' : '';
        return '<div class="mini-cart-item">'
          + '<img src="' + esc(it.image_url || '/assets/img/products/headphones.jpg') + '" alt="" loading="lazy">'
          + '<div><div class="name">' + name + '</div>' + variant
          + '<div class="meta">Qty ' + Number(it.quantity || 1) + '</div></div>'
          + '<span class="line">' + money(it.line_total_cents) + '</span></div>';
      }).join('');
      if (items.length > 5) {
        miniBody.innerHTML += '<p class="mini-cart-empty">+ ' + (items.length - 5) + ' more item(s) in your cart</p>';
      }
    }
    if (miniTotal) {
      const cents = data && typeof data.subtotal_cents !== 'undefined' ? data.subtotal_cents : null;
      miniTotal.textContent = cents === null ? '—' : money(cents);
    }
  };

  if (miniCart) {
    miniScrim?.addEventListener('click', closeMiniCart);
    qsa('[data-mini-cart-close]').forEach((b) => b.addEventListener('click', closeMiniCart));
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeMiniCart(); });
    document.addEventListener('as:cart-added', async () => {
      try {
        const res = await fetch('/api/cart', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const json = await res.json();
        if (json && json.success) renderMiniCart((json.data && json.data.cart) || {});
      } catch (_) { /* the toast already confirmed the add */ }
      openMiniCart();
    });
  }

  /* --------------------------------------------------- PDP sticky buy bar */
  const sticky = qs('#pdpSticky');
  if (sticky) {
    const anchor = qs('.pdp-actions') || qs('.pdp-summary');
    if (anchor && 'IntersectionObserver' in window) {
      const io = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
          sticky.classList.toggle('show', !entry.isIntersecting && entry.boundingClientRect.top < 0);
          sticky.setAttribute('aria-hidden', sticky.classList.contains('show') ? 'false' : 'true');
        });
      }, { threshold: 0 });
      io.observe(anchor);
      // Keep the small thumb in sync with the photo the shopper is viewing.
      const mainImg = qs('#pdpMainImage');
      const thumb = qs('[data-sticky-thumb]');
      if (mainImg && thumb && 'MutationObserver' in window) {
        new MutationObserver(() => { thumb.src = mainImg.currentSrc || mainImg.src; })
          .observe(mainImg, { attributes: true, attributeFilter: ['src'] });
      }
    }
  }

  /* ------------------------------------------------------ photo lightbox */
  const lightbox = qs('#pdpLightbox');
  if (lightbox) {
    const lbImage = qs('[data-lightbox-image]', lightbox);
    const mainImg = qs('#pdpMainImage');
    const openLightbox = () => {
      if (!mainImg || !lbImage) return;
      lbImage.src = mainImg.currentSrc || mainImg.src;
      lbImage.alt = mainImg.alt || 'Product photo';
      lightbox.hidden = false;
      document.documentElement.classList.add('mini-cart-open');
      qs('[data-lightbox-close]', lightbox)?.focus({ preventScroll: true });
    };
    const closeLightbox = () => {
      if (lightbox.hidden) return;
      lightbox.hidden = true;
      document.documentElement.classList.remove('mini-cart-open');
    };
    qsa('[data-pdp-main]').forEach((el) => el.addEventListener('click', openLightbox));
    lightbox.addEventListener('click', (e) => {
      if (e.target === lightbox || e.target.closest('[data-lightbox-close]')) closeLightbox();
    });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeLightbox(); });
  }

  /* ------------------------------------------------------ gallery swipe */
  const gallery = qs('[data-pdp-main]');
  const thumbs = qsa('[data-pdp-thumb]');
  if (gallery && thumbs.length > 1) {
    let startX = 0, startY = 0, tracking = false;
    gallery.addEventListener('touchstart', (e) => {
      if (e.touches.length !== 1) return;
      startX = e.touches[0].clientX;
      startY = e.touches[0].clientY;
      tracking = true;
    }, { passive: true });
    gallery.addEventListener('touchend', (e) => {
      if (!tracking) return;
      tracking = false;
      const touch = e.changedTouches[0];
      const dx = touch.clientX - startX;
      const dy = touch.clientY - startY;
      if (Math.abs(dx) < 46 || Math.abs(dx) < Math.abs(dy) * 1.4) return;
      const current = thumbs.findIndex((t) => t.classList.contains('active'));
      const next = (current + (dx < 0 ? 1 : -1) + thumbs.length) % thumbs.length;
      thumbs[next].click();
      if (navigator.vibrate) navigator.vibrate(8);
    }, { passive: true });
  }

  /* --------------------------------------------------------- print button */
  document.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-print-page]');
    if (!btn) return;
    e.preventDefault();
    window.print();
  });

  /* ----------------------------------------------------- recent searches */
  const searchInput = qs('[data-search-input]');
  const suggest = qs('#searchSuggest');
  if (searchInput && suggest) {
    const KEY = 'as:recent-searches';
    const readRecent = () => {
      try { return JSON.parse(localStorage.getItem(KEY) || '[]').slice(0, 6); } catch (_) { return []; }
    };
    const showRecent = () => {
      if (searchInput.value.trim() !== '' || suggest.innerHTML.trim() !== '') return;
      const recent = readRecent();
      if (!recent.length) return;
      suggest.innerHTML = '<div class="suggest-label">Recent searches</div>'
        + recent.map((q) => '<a class="suggest-item" href="/search?q=' + encodeURIComponent(q) + '"><span class="grow">' + esc(q) + '</span></a>').join('')
        + '<div style="padding:6px 8px"><button type="button" class="btn btn-ghost btn-sm" data-clear-recent>Clear</button></div>';
    };
    searchInput.addEventListener('focus', () => setTimeout(showRecent, 60));
    searchInput.addEventListener('keydown', (e) => {
      if (e.key !== 'Enter') return;
      const value = searchInput.value.trim();
      if (value.length < 2) return;
      const recent = readRecent().filter((x) => x.toLowerCase() !== value.toLowerCase());
      recent.unshift(value);
      try { localStorage.setItem(KEY, JSON.stringify(recent.slice(0, 6))); } catch (_) { /* private mode */ }
    });
    suggest.addEventListener('click', (e) => {
      if (!e.target.closest('[data-clear-recent]')) return;
      e.preventDefault();
      try { localStorage.removeItem(KEY); } catch (_) { /* ignore */ }
      suggest.innerHTML = '';
      searchInput.focus();
    });
  }
})();
