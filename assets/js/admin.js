/* =====================================================================
   AllStore :: admin dashboard
   ===================================================================== */
(() => {
  'use strict';
  const qs = (s, r = document) => r.querySelector(s);
  const qsa = (s, r = document) => Array.from(r.querySelectorAll(s));

  /* ------------------------------------------------------------ sidebar */
  const sidebar = qs('.admin-sidebar');
  const sidebarToggle = qs('[data-admin-menu]');
  const scrim = qs('[data-admin-scrim]');
  const setSidebar = open => {
    if (!sidebar) return;
    sidebar.classList.toggle('open', open);
    if (scrim) scrim.hidden = !open;
    document.documentElement.classList.toggle('admin-nav-open', open);
    if (sidebarToggle) sidebarToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open) { const first = qs('.admin-nav a', sidebar); if (first) first.focus({ preventScroll: true }); }
  };
  sidebarToggle?.setAttribute('aria-expanded', 'false');
  sidebarToggle?.addEventListener('click', () => setSidebar(!sidebar?.classList.contains('open')));
  scrim?.addEventListener('click', () => setSidebar(false));
  qs('[data-admin-nav-close]')?.addEventListener('click', () => { setSidebar(false); sidebarToggle?.focus({ preventScroll: true }); });
  document.addEventListener('click', e => {
    if (e.target.closest('.admin-nav a')) setSidebar(false);
  });
  document.addEventListener('keydown', e => {
    if (e.key !== 'Escape') return;
    if (sidebar?.classList.contains('open')) { setSidebar(false); sidebarToggle?.focus({ preventScroll: true }); }
  });
  window.addEventListener('resize', () => { if (window.innerWidth > 860) setSidebar(false); });

  /* ------------------------------------------------------ command palette */
  const cmdk = qs('#cmdk');
  const cmdkInput = qs('#cmdkInput');
  const cmdkList = qs('#cmdkList');
  const cmdkLinks = qsa('#cmdkIndex [data-cmdk-link]').map((a) => ({
    label: a.textContent.trim(),
    href: a.getAttribute('href'),
    group: a.dataset.group || '',
    keywords: (a.dataset.keywords || '').toLowerCase(),
  }));
  let cmdkActive = 0;
  let cmdkResults = [];

  const closeCmdk = () => {
    if (!cmdk || cmdk.hidden) return;
    cmdk.hidden = true;
    document.documentElement.classList.remove('cmdk-open');
    cmdkInput.value = '';
  };
  const openCmdk = () => {
    if (!cmdk) return;
    cmdk.hidden = false;
    document.documentElement.classList.add('cmdk-open');
    renderCmdk('');
    setTimeout(() => cmdkInput.focus({ preventScroll: true }), 20);
  };
  const renderCmdk = (query) => {
    const q = query.trim().toLowerCase();
    const pages = cmdkLinks.filter((l) => !q || l.keywords.includes(q) || l.label.toLowerCase().includes(q)).slice(0, 7);
    cmdkResults = [];
    let html = '';
    if (pages.length) {
      html += '<div class="cmdk-group">Pages</div>';
      pages.forEach((l) => {
        cmdkResults.push({ href: l.href, label: l.label });
        html += '<a class="cmdk-item" href="' + l.href + '" data-idx="' + (cmdkResults.length - 1) + '"><span>' + l.label + '</span><em>' + l.group + '</em></a>';
      });
    }
    if (q.length >= 2) {
      html += '<div class="cmdk-group">Search the store</div>';
      [['Orders', '/admin/orders?q='], ['Products', '/admin/products?q='], ['Customers', '/admin/customers?q=']].forEach(([label, base]) => {
        cmdkResults.push({ href: base + encodeURIComponent(query.trim()), label: label + ' matching “' + query.trim() + '”' });
        html += '<a class="cmdk-item" href="' + base + encodeURIComponent(query.trim()) + '" data-idx="' + (cmdkResults.length - 1) + '"><span>' + label + ' matching “' + query.trim().replace(/[<>&]/g, '') + '”</span><em>search</em></a>';
      });
    }
    if (!cmdkResults.length) html = '<p class="cmdk-empty">No matches. Try “orders”, “coupons” or an order number.</p>';
    cmdkList.innerHTML = html;
    cmdkActive = 0;
    paintCmdk();
  };
  const paintCmdk = () => {
    qsa('.cmdk-item', cmdkList).forEach((el, i) => el.classList.toggle('is-active', i === cmdkActive));
    qsa('.cmdk-item', cmdkList)[cmdkActive]?.scrollIntoView({ block: 'nearest' });
  };
  if (cmdk && cmdkInput) {
    qsa('[data-cmdk-open]').forEach((b) => b.addEventListener('click', openCmdk));
    cmdk.addEventListener('click', (e) => { if (e.target === cmdk) closeCmdk(); });
    cmdkInput.addEventListener('input', () => renderCmdk(cmdkInput.value));
    cmdkInput.addEventListener('keydown', (e) => {
      if (e.key === 'ArrowDown') { e.preventDefault(); cmdkActive = Math.min(cmdkResults.length - 1, cmdkActive + 1); paintCmdk(); }
      if (e.key === 'ArrowUp') { e.preventDefault(); cmdkActive = Math.max(0, cmdkActive - 1); paintCmdk(); }
      if (e.key === 'Enter' && cmdkResults[cmdkActive]) { e.preventDefault(); window.location.href = cmdkResults[cmdkActive].href; }
    });
    document.addEventListener('keydown', (e) => {
      const isK = (e.key === 'k' || e.key === 'K') && (e.metaKey || e.ctrlKey);
      if (isK) { e.preventDefault(); cmdk.hidden ? openCmdk() : closeCmdk(); return; }
      if (e.key === 'Escape' && !cmdk.hidden) { e.stopPropagation(); closeCmdk(); }
    });
  }

  /* ------------------------------------------------- copy shipping address */
  const fallbackCopy = (text) => {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    ta.select();
    try { document.execCommand('copy'); } catch (_) { /* no-op */ }
    ta.remove();
  };
  qsa('[data-copy-address]').forEach(btn => {
    btn.addEventListener('click', async () => {
      const text = btn.dataset.copyAddress || '';
      if (!text) return;
      try {
        if (navigator.clipboard && window.isSecureContext) await navigator.clipboard.writeText(text);
        else fallbackCopy(text);
        const original = btn.innerHTML;
        btn.innerHTML = '<span style="display:inline-flex;align-items:center;gap:6px">✓ Copied</span>';
        btn.classList.add('copied');
        window.AllStore?.toast?.('success', 'Shipping address copied.');
        window.setTimeout(() => { btn.innerHTML = original; btn.classList.remove('copied'); }, 1600);
      } catch (_) {
        fallbackCopy(text);
        window.AllStore?.toast?.('error', 'Copy failed. Select the address manually.');
      }
    });
  });

  /* ------------------------------------------------------ bulk selection */
  const selectAll = qs('[data-select-all]');
  selectAll?.addEventListener('change', () => {
    qsa('[data-row-check]').forEach(cb => { cb.checked = selectAll.checked; });
  });
  qs('[data-bulk-form]')?.addEventListener('submit', e => {
    const action = qs('[data-bulk-action]')?.value;
    const checked = qsa('[data-row-check]:checked').length;
    if (!action) { e.preventDefault(); window.AllStore?.toast?.('error', 'Choose a bulk action first.'); return; }
    if (!checked) { e.preventDefault(); window.AllStore?.toast?.('error', 'Select at least one row.'); return; }
    if (!window.confirm('Apply "' + action + '" to ' + checked + ' selected item(s)?')) e.preventDefault();
  });

  /* --------------------------------------------------------- image rows */
  qs('[data-add-image-row]')?.addEventListener('click', () => {
    const wrap = qs('[data-image-rows]');
    if (!wrap) return;
    const div = document.createElement('div');
    div.className = 'row';
    div.style.marginBottom = '8px';
    div.innerHTML = '<input class="input" type="url" name="images[]" placeholder="https://… or /assets/img/…"><button type="button" class="icon-btn icon-btn-sm" data-remove-row aria-label="Remove">' +
      '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6 6 18M6 6l12 12"/></svg></button>';
    wrap.appendChild(div);
  });
  document.addEventListener('click', e => { if (e.target.closest('[data-remove-row]')) e.target.closest('.row')?.remove(); });

  /* --------------------------------------------------------- charts hover */
  qsa('.chart .bar').forEach(bar => {
    bar.addEventListener('mouseenter', () => { bar.style.background = 'var(--c-brand)'; });
    bar.addEventListener('mouseleave', () => { bar.style.background = ''; });
  });

  /* --------------------------------------------------- section reorder */
  qsa('[data-section-move]').forEach(btn => {
    btn.addEventListener('click', () => {
      const form = document.createElement('form');
      form.method = 'POST';
      form.innerHTML = '<input type="hidden" name="csrf_token" value="' + (document.body.dataset.csrf || '') + '">' +
        '<input type="hidden" name="action" value="move">' +
        '<input type="hidden" name="id" value="' + btn.dataset.sectionMove + '">' +
        '<input type="hidden" name="direction" value="' + btn.dataset.direction + '">';
      document.body.appendChild(form);
      form.submit();
    });
  });

  /* ----------------------------------------------------------- CSV import */
  const csv = qs('[data-csv-file]');
  csv?.addEventListener('change', () => {
    const file = csv.files && csv.files[0];
    if (!file) return;
    const out = qs('[data-csv-preview]');
    if (!out) return;
    const reader = new FileReader();
    reader.onload = () => { out.textContent = String(reader.result).split('\n').slice(0, 6).join('\n'); };
    reader.readAsText(file.slice(0, 4096));
  });

  /* ------------------------------------------- destructive form confirmation */
  qsa('form[data-confirm]').forEach(form => {
    form.addEventListener('submit', event => {
      if (!window.confirm(form.dataset.confirm || 'Are you sure?')) event.preventDefault();
    });
  });

  /* ------------------------------------------------- generic copy-to-clipboard */
  qsa('[data-copy]').forEach(btn => {
    btn.addEventListener('click', async () => {
      const text = btn.dataset.copy || '';
      if (!text) return;
      try {
        if (navigator.clipboard && window.isSecureContext) await navigator.clipboard.writeText(text);
        else fallbackCopy(text);
        const original = btn.innerHTML;
        btn.innerHTML = '<span style="display:inline-flex;align-items:center;gap:6px">✓ Copied</span>';
        window.setTimeout(() => { btn.innerHTML = original; }, 1600);
        window.AllStore?.toast?.('success', 'Copied to clipboard.');
      } catch (_) {
        fallbackCopy(text);
        window.AllStore?.toast?.('error', 'Copy failed. Select the text manually.');
      }
    });
  });

  /* --------------------------------------------------- media upload (Cloudinary) */
  qsa('[data-media-upload]').forEach(input => {
    input.addEventListener('change', async () => {
      const files = Array.from(input.files || []);
      if (!files.length) return;
      const endpoint = input.dataset.mediaEndpoint || '/api/admin/media/upload';
      const target = input.dataset.mediaTarget ? qs(input.dataset.mediaTarget) : null;
      const box = input.dataset.mediaPreview ? qs(input.dataset.mediaPreview) : null;
      const token = input.dataset.mediaCsrf || document.body.dataset.csrf || '';
      /* Phone photos are 3–12 MB and often HEIC: shrink them in the browser
         (max 1600px, JPEG) so an upload always fits the server limits. */
      const shrink = async (file) => {
        if (!file.type || !file.type.startsWith('image/') || file.type === 'image/gif') return file;
        try {
          const bmp = typeof createImageBitmap === 'function' ? await createImageBitmap(file) : null;
          if (!bmp) return file;
          const biggest = Math.max(bmp.width || 1, bmp.height || 1);
          const scale = Math.min(1, 1600 / biggest);
          if (scale === 1 && file.size < 1200 * 1024) { if (bmp.close) bmp.close(); return file; }
          const w = Math.max(1, Math.round((bmp.width || 1) * scale));
          const h = Math.max(1, Math.round((bmp.height || 1) * scale));
          const canvas = document.createElement('canvas');
          canvas.width = w; canvas.height = h;
          canvas.getContext('2d').drawImage(bmp, 0, 0, w, h);
          if (bmp.close) bmp.close();
          const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.82));
          if (!blob) return file;
          return new File([blob], (file.name || 'photo').replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' });
        } catch (err) {
          return file;
        }
      };
      const prepared = await Promise.all(files.slice(0, 12).map(shrink));
      const form = new FormData();
      prepared.forEach(f => form.append('files[]', f, f.name));
      if (box) {
        box.hidden = false;
        box.innerHTML = '<span class="field-hint">Uploading ' + files.length + ' image(s)…</span>';
      }
      input.disabled = true;
      try {
        const res = await fetch(endpoint, {
          method: 'POST',
          body: form,
          headers: { 'X-CSRF-TOKEN': token, 'Accept': 'application/json' },
          credentials: 'same-origin'
        });
        const data = await res.json().catch(() => null);
        if (!res.ok || !data || data.success !== true) {
          throw new Error((data && data.message) || 'Upload failed.');
        }
        const images = (data.data && data.data.images) || [];
        if (!images.length) throw new Error('No image URL was returned.');
        if (target) {
          const existing = target.value.trim();
          const added = images.map(i => i.url).join('\n');
          target.value = existing ? existing + '\n' + added : added;
          target.dispatchEvent(new Event('change', { bubbles: true }));
        }
        if (box) {
          box.innerHTML = '<span class="field-hint">Uploaded to ' + (data.data.provider === 'cloudinary' ? 'Cloudinary' : data.data.provider) + ' — only the secure URL is saved.</span>' +
            '<div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:8px">' + images.map(i =>
              '<img src="' + i.url + '" alt="" style="width:64px;height:64px;object-fit:cover;border-radius:8px;border:1px solid var(--c-border)">').join('') + '</div>';
        }
        // Uploaded through the API already: clear the picker so the form POST
        // does not upload the same file a second time.
        input.value = '';
        window.AllStore?.toast?.('success', images.length + ' image(s) uploaded.');
      } catch (err) {
        // Leave the files selected: the normal form submit still uploads them
        // server-side, so the admin is never blocked.
        if (box) box.innerHTML = '<span class="field-hint" style="color:var(--c-danger,#b42318)">' + (err && err.message ? err.message : 'Upload failed.') + '</span>';
        window.AllStore?.toast?.('error', err && err.message ? err.message : 'Upload failed.');
      } finally {
        input.disabled = false;
      }
    });
  });

  /* ------------------------------------------- product gallery: preview + remove */
  const galleryField = qs('#gallery_urls');
  if (galleryField) {
    const grid = document.createElement('div');
    grid.className = 'gallery-manage';
    grid.style.cssText = 'display:flex;flex-wrap:wrap;gap:10px;margin-top:10px';
    galleryField.insertAdjacentElement('afterend', grid);
    const urls = () => galleryField.value.split('\n').map(v => v.trim()).filter(Boolean);
    const render = () => {
      grid.innerHTML = '';
      urls().forEach((url, index) => {
        const cell = document.createElement('div');
        cell.style.cssText = 'position:relative;width:72px;height:72px';
        const img = document.createElement('img');
        img.src = url; img.alt = '';
        img.style.cssText = 'width:72px;height:72px;object-fit:cover;border-radius:8px;border:1px solid var(--c-border)';
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.textContent = '×';
        remove.title = 'Remove this image';
        remove.setAttribute('aria-label', 'Remove image ' + (index + 1));
        remove.style.cssText = 'position:absolute;top:-7px;right:-7px;width:22px;height:22px;border-radius:50%;border:none;background:#b42318;color:#fff;font-size:15px;line-height:19px;cursor:pointer;padding:0';
        remove.addEventListener('click', () => {
          const list = urls();
          list.splice(index, 1);
          galleryField.value = list.join('\n');
          render();
          window.AllStore?.toast?.('success', 'Image removed from the gallery.');
        });
        cell.append(img, remove);
        grid.appendChild(cell);
      });
      grid.hidden = urls().length === 0;
    };
    galleryField.addEventListener('change', render);
    render();
  }

  /* ------------------------------------------ product "what are you selling" */
  const kindSelect = qs('#product_kind');
  if (kindSelect) {
    const hint = qs('#product_kind_hint');
    const hints = {
      physical: 'Shipped by courier. Stock is reduced when an order is placed.',
      digital: 'No courier. The delivery file is released to the buyer; stock is treated as unlimited.',
      service: 'No courier. Describe the service in the details below; the buyer sees it on the product page.',
      subscription: 'No courier. Describe the plan below; every order is stored with these details.',
      custom: 'Made to order. Use customer order fields to ask for the measurements or text you need.',
      bundle: 'A kit of several products. List the contents below so the packer sees them on the order.',
      variable: 'Has options such as size or colour. After saving, open Variants to give each option its own stock.',
    };
    const syncKind = () => {
      const kind = kindSelect.value;
      if (hint && hints[kind]) { hint.textContent = hints[kind]; }
      qsa('[data-kind-field]').forEach(el => {
        const needs = el.dataset.kindField.split(' ');
        const show = needs.includes(kind) || (needs.includes('digital') && kind === 'subscription');
        // .field sets display:flex, so the hidden attribute alone would not win.
        el.style.display = show ? '' : 'none';
      });
    };
    kindSelect.addEventListener('change', syncKind);
    syncKind();
  }


  /* --------------------------------------------- mobile tables -> cards
     Wide data tables are unusable on a phone. Each <td> gets its column
     header as a data-label so CSS can fold the row into a stacked card.
     Purely progressive: desktop rendering is untouched. */
  const cardifyTables = (root = document) => {
    qsa('.admin-table', root).forEach(table => {
      if (table.dataset.cards === '1') return;
      const heads = qsa('thead th', table).map(th => (th.textContent || '').trim());
      if (!heads.length) return;
      qsa('tbody tr', table).forEach(tr => {
        qsa('td', tr).forEach((td, i) => {
          if (td.hasAttribute('colspan')) return;
          const label = heads[i] || '';
          if (label) {
            td.setAttribute('data-label', label);
          } else if (td.querySelector('input[type="checkbox"]') && td.textContent.trim() === '') {
            td.classList.add('cell-check');
            tr.classList.add('has-check');
          }
        });
      });
      table.classList.add('as-cards');
      table.dataset.cards = '1';
    });
  };
  cardifyTables();
  // Tables injected later (filters, loaders) are picked up on demand.
  document.addEventListener('as:table-refresh', () => cardifyTables());

  /* ------------------------------------------------- payment gateway fields */
  const gatewaySelect = qs('[data-gateway-provider]');
  if (gatewaySelect) {
    const syncGateway = () => {
      qsa('[data-gateway-fields]').forEach(el => { el.hidden = el.dataset.gatewayFields !== gatewaySelect.value; });
    };
    gatewaySelect.addEventListener('change', syncGateway);
    syncGateway();
  }
})();
