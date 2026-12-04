/* AllStore :: live delivery rates and totals for checkout.
   The reusable Bangladesh cascade lives in bd-locations.js and dispatches
   bd-location-change whenever country/division/district/area changes. */
(() => {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const country = $('country');
  const division = $('division_id');
  const district = $('district_id');
  const area = $('area_id');
  const shippingBox = $('checkoutShippingMethods');
  const shippingTitle = $('checkoutShippingTitle');
  const zoneNote = $('checkoutDeliveryZone');
  if (!country || !shippingBox || !division || !district || !area) return;
  let requestSeq = 0;
  let lastKey = '';

  const renderTotals = (totals, shippingKnown) => {
    if (!totals) return;
    ['subtotal', 'discount', 'shipping', 'tax', 'total'].forEach((key) => {
      const el = document.querySelector('[data-checkout-total="' + key + '"]');
      if (el && totals[key] !== undefined) el.textContent = totals[key];
    });
    // The delivery line shows a placeholder until the area is known; as soon as
    // the server returns a real zone charge the placeholder and the hint go away.
    const deliveryCell = document.querySelector('[data-checkout-total="shipping"]');
    const hint = document.querySelector('[data-delivery-hint]');
    if (shippingKnown) {
      if (deliveryCell) delete deliveryCell.dataset.deliveryPending;
      if (hint) hint.hidden = true;
    } else {
      if (deliveryCell) deliveryCell.dataset.deliveryPending = '1';
      if (deliveryCell) deliveryCell.textContent = 'Select area';
      if (hint) {
        hint.hidden = false;
        hint.textContent = 'Delivery charge is added after you choose division, district and thana — the total above is before delivery.';
      }
    }
  };
  const showZone = (zone) => {
    if (!zoneNote || !zone) return;
    const label = zone.label || '';
    const cost = zone.cost_label || '';
    const showCost = cost && label !== 'Select delivery area';
    zoneNote.textContent = label ? (showCost ? label + ' · ' + cost : label) : '';
    zoneNote.hidden = !label;
    if (shippingTitle && label && label !== 'Select delivery area') {
      shippingTitle.textContent = 'Delivery — ' + label;
    }
  };
  const renderRates = (data) => {
    const rates = Array.isArray(data.rates) ? data.rates : [];
    const previous = document.querySelector('input[name="shipping_method"]:checked');
    const previousValue = previous ? previous.value : '';
    shippingBox.textContent = '';
    showZone(data.zone);
    if (rates.length === 0 || (rates.length === 1 && rates[0].method === 'select_area')) {
      const note = document.createElement('div');
      note.className = 'delivery-empty';
      note.textContent = rates[0]?.estimate || 'Select your delivery area to see the exact charge.';
      shippingBox.appendChild(note);
      const hidden = document.createElement('input');
      hidden.type = 'hidden';
      hidden.name = 'shipping_method';
      hidden.value = rates[0]?.method || 'select_area';
      shippingBox.appendChild(hidden);
      return;
    }
    rates.forEach((rate, index) => {
      const element = document.createElement('label');
      element.className = 'method-option';
      const input = document.createElement('input');
      input.type = 'radio';
      input.name = 'shipping_method';
      input.value = rate.method || '';
      input.checked = previousValue ? previousValue === input.value : index === 0;
      input.addEventListener('change', refreshRates);
      const holder = document.createElement('span');
      const strong = document.createElement('strong');
      strong.textContent = rate.cost_cents > 0
        ? rate.name + ' — ' + (rate.cost_label || '')
        : rate.name + ' — Free';
      const small = document.createElement('span');
      small.textContent = rate.estimate || 'Delivery estimate will be confirmed with your order.';
      holder.appendChild(strong);
      holder.appendChild(small);
      element.appendChild(input);
      element.appendChild(holder);
      shippingBox.appendChild(element);
    });
  };

  /** One canonical parameter set. Partial BD cascades are normalised to an
      empty selection so the server returns the “Select delivery area” state
      instead of a 422. This also prevents duplicate custom-event/direct-listener
      requests and stale full-area responses from being ignored. */
  const buildParams = () => {
    const isBd = country.value === 'BD';
    const complete = Boolean(division.value && district.value && area.value);
    const partial = isBd && Boolean(division.value || district.value || area.value) && !complete;
    const values = {
      country: country.value,
      division_id: (isBd && partial) ? '' : (division.value || ''),
      district_id: (isBd && partial) ? '' : (district.value || ''),
      area_id: (isBd && partial) ? '' : (area.value || ''),
    };
    const params = new URLSearchParams(values);
    const chosen = document.querySelector('input[name="shipping_method"]:checked');
    if (chosen && chosen.value && chosen.value !== 'select_area') {
      params.set('shipping_method', chosen.value);
    }
    return params;
  };

  function refreshRates() {
    const params = buildParams();
    const key = params.toString();
    if (key === lastKey) return; // one request per distinct checkout state
    lastKey = key;
    const seq = ++requestSeq; // increment only for an actual in-flight request
    fetch('/api/checkout/shipping-rates?' + key, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
      .then((r) => r.json())
      .then((json) => {
        if (seq !== requestSeq || !json.success || !json.data) return;
        if (shippingTitle) {
          shippingTitle.textContent = json.data.requires_shipping === false
            ? 'Digital delivery — no courier needed'
            : 'Shipping method';
        }
        const rates = Array.isArray(json.data.rates) ? json.data.rates : [];
        const shippingKnown = rates.length > 0 && !(rates.length === 1 && rates[0].method === 'select_area');
        renderRates(json.data);
        renderTotals(json.data.totals, shippingKnown);
        // Payment cards quote an amount, so they must follow the new total.
        if (json.data.totals && json.data.totals.cents) {
          document.dispatchEvent(new CustomEvent('checkout-totals', { detail: json.data.totals.cents }));
          document.dispatchEvent(new CustomEvent('checkout-zone', { detail: json.data.zone || {} }));
        }
      })
      .catch(() => {
        if (lastKey === key) lastKey = ''; // allow a retry after a network error
      });
  }
  document.addEventListener('bd-location-change', refreshRates);
  // Also listen directly: a cached /api/locations response can dispatch the
  // initial custom event before this deferred script attaches its listener.
  [country, division, district, area].forEach((el) => el.addEventListener('change', refreshRates));
  shippingBox.addEventListener('change', (event) => {
    if (event.target && event.target.name === 'shipping_method') refreshRates();
  });
  refreshRates();
})();

/* Payment cards — three choices, wallet pills, live amounts in the summary.
   Only the chosen card keeps its inputs enabled, so exactly one TrxID, one
   sender number and one wallet ever reach the server. */
(() => {
  'use strict';
  const form = document.getElementById('checkoutForm');
  const cards = Array.from(document.querySelectorAll('[data-pay-card]'));
  if (!form || cards.length === 0) return;
  const symbol = form.dataset.currency || '';
  const money = (cents) => symbol + (cents / 100).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  let total = 0;
  let shipping = 0;

  const fieldsIn = (card) => Array.from(card.querySelectorAll('input[name="trx_id"], input[name="sender_number"], input[name="wallet"]'));

  /** Amount a card charges right now, given the live basket total. */
  const amountFor = (card) => {
    const kind = card.dataset.kind;
    if (kind === 'cod') return { now: 0, later: total };
    if (kind === 'advance') return { now: shipping, later: Math.max(0, total - shipping) };
    return { now: total, later: 0 };
  };

  const sync = () => {
    cards.forEach((card) => {
      const radio = card.querySelector('input[name="payment_method"]');
      const open = Boolean(radio && radio.checked);
      card.classList.toggle('is-open', open);
      fieldsIn(card).forEach((input) => {
        input.disabled = !open;
        input.required = Boolean(open) && input.name === 'trx_id';
      });
    });
    const chosen = cards.find((card) => {
      const radio = card.querySelector('input[name="payment_method"]');
      return radio && radio.checked;
    });
    if (chosen) {
      const amount = amountFor(chosen);
      const nowCell = form.querySelector('[data-summary-now]');
      const dueCell = form.querySelector('[data-summary-due]');
      if (nowCell) nowCell.textContent = money(amount.now);
      if (dueCell) dueCell.textContent = money(amount.later);
    }
  };

  const paint = () => {
    if (!total) return;
    cards.forEach((card) => {
      const amount = amountFor(card);
      card.querySelectorAll('[data-pay-now]').forEach((el) => { el.textContent = money(amount.now); });
      card.querySelectorAll('[data-pay-due]').forEach((el) => { el.textContent = money(amount.later); });
    });
    hideAdvanceWhenFree();
    sync();
  };

  /** Nothing to send up front when delivery is free — show plain COD instead. */
  const hideAdvanceWhenFree = () => {
    const advance = cards.find((card) => card.dataset.payCard === 'cod_advance');
    if (!advance) return;
    const hide = shipping <= 0 && total > 0;
    advance.hidden = hide;
    const radio = advance.querySelector('input[name="payment_method"]');
    if (hide && radio && radio.checked) {
      const cod = cards.find((card) => card.dataset.payCard === 'cod');
      const codRadio = cod ? cod.querySelector('input[name="payment_method"]') : null;
      if (codRadio) codRadio.checked = true;
    }
  };

  // Tapping anywhere on a card selects it (labels stay native for the header).
  form.addEventListener('click', (event) => {
    const card = event.target.closest('[data-pay-card]');
    if (!card) return;
    if (event.target.closest('[data-wallet-pick], .pay-copy')) return;
    const radio = card.querySelector('input[name="payment_method"]');
    if (radio && !radio.checked) { radio.checked = true; sync(); }
  });

  form.addEventListener('change', (event) => {
    if (event.target && event.target.name === 'payment_method') sync();
  });

  // Wallet pills inside a card: bKash / Nagad.
  document.querySelectorAll('[data-wallet-pick]').forEach((button) => {
    button.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      const card = button.closest('[data-pay-card]');
      if (!card) return;
      const wallet = button.dataset.walletPick || '';
      const hidden = card.querySelector('[data-wallet-input]');
      if (hidden) hidden.value = wallet;
      card.querySelectorAll('[data-wallet-pick]').forEach((other) => {
        other.classList.toggle('is-on', other === button);
        other.setAttribute('aria-pressed', other === button ? 'true' : 'false');
      });
      card.querySelectorAll('[data-wallet-panel]').forEach((panel) => {
        panel.hidden = panel.dataset.walletPanel !== wallet;
      });
      const radio = card.querySelector('input[name="payment_method"]');
      if (radio && !radio.checked) { radio.checked = true; sync(); }
    });
  });

  document.addEventListener('checkout-totals', (event) => {
    const cents = event.detail || {};
    total = Number(cents.total || 0);
    shipping = Number(cents.shipping || 0);
    paint();
  });

  document.addEventListener('checkout-zone', (event) => {
    const zone = event.detail || {};
    const line = form.querySelector('[data-pay-arrival-wrap]');
    const text = form.querySelector('[data-pay-arrival]');
    if (!line || !text) return;
    const estimate = String(zone.estimate || '');
    const known = estimate !== '' && zone.label && zone.label !== 'Select delivery area';
    text.textContent = known ? estimate : '';
    line.hidden = !known;
  });

  document.querySelectorAll('.pay-copy').forEach((button) => {
    button.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      const value = button.dataset.copy || '';
      const done = () => {
        button.classList.add('is-done');
        const label = button.querySelector('span');
        if (label) {
          const previous = label.textContent;
          label.textContent = 'Copied';
          setTimeout(() => { label.textContent = previous; button.classList.remove('is-done'); }, 1800);
        }
      };
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(value).then(done).catch(() => {});
      } else {
        const helper = document.createElement('textarea');
        helper.value = value;
        helper.setAttribute('readonly', '');
        helper.style.position = 'fixed';
        helper.style.opacity = '0';
        document.body.appendChild(helper);
        helper.select();
        try { document.execCommand('copy'); done(); } catch (error) { /* clipboards are optional */ }
        document.body.removeChild(helper);
      }
    });
  });

  // Amounts available before any delivery request: read them off the summary.
  const readMoney = (selector) => {
    const el = form.querySelector(selector) || document.querySelector(selector);
    if (!el) return 0;
    const digits = (el.textContent || '').replace(/[^\d.]/g, '');
    return digits ? Math.round(parseFloat(digits) * 100) : 0;
  };
  total = readMoney('[data-checkout-total="total"]');
  shipping = readMoney('[data-checkout-total="shipping"]');
  hideAdvanceWhenFree();
  sync();
})();
