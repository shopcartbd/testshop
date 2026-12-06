/* AllStore landing page.
   Everything here is progressive: the order form works without JavaScript
   (the server recalculates every total). This file only adds the live summary,
   photo lightbox, gallery, countdown and payment hints. No inline script — the
   site's CSP forbids it. */
(function () {
  'use strict';

  var body = document.body;
  var symbol = body.getAttribute('data-currency-symbol') || '৳';

  function money(cents) {
    var value = (Math.round(cents) / 100).toFixed(2);
    return symbol + value.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  }

  function setText(selector, value) {
    Array.prototype.forEach.call(document.querySelectorAll(selector), function (el) {
      el.textContent = value;
    });
  }

  /* ------------------------------------------------------------------ gallery */
  var mainImg = document.querySelector('[data-lp-main]');
  var thumbs = Array.prototype.slice.call(document.querySelectorAll('[data-lp-thumb]'));

  /* --------------------------------------------------------------- lightbox */
  var box = document.querySelector('[data-lp-lightbox]');
  var lbImage = box ? box.querySelector('[data-lb-image]') : null;
  var lbCount = box ? box.querySelector('[data-lb-count]') : null;
  var lbPrev = box ? box.querySelector('[data-lb-prev]') : null;
  var lbNext = box ? box.querySelector('[data-lb-next]') : null;
  var lightboxIndex = 0;
  var shotUrls = thumbs.length
    ? thumbs.map(function (t) { return t.getAttribute('data-full') || ''; }).filter(Boolean)
    : (mainImg ? [mainImg.currentSrc || mainImg.src] : []);

  function showAt(index) {
    if (!box || !lbImage || shotUrls.length === 0) { return; }
    lightboxIndex = (index + shotUrls.length) % shotUrls.length;
    lbImage.removeAttribute('srcset');
    lbImage.removeAttribute('sizes');
    lbImage.src = shotUrls[lightboxIndex];
    if (lbCount) { lbCount.textContent = (lightboxIndex + 1) + ' / ' + shotUrls.length; }
    if (lbPrev) { lbPrev.disabled = shotUrls.length < 2; }
    if (lbNext) { lbNext.disabled = shotUrls.length < 2; }
  }

  function openLightbox(index) {
    if (!box) { return; }
    showAt(index || 0);
    box.hidden = false;
    body.style.overflow = 'hidden';
    var closeBtn = box.querySelector('[data-lb-close]');
    if (closeBtn) { closeBtn.focus(); }
  }

  function closeLightbox() {
    if (!box) { return; }
    box.hidden = true;
    body.style.overflow = '';
  }

  if (box) {
    var zoomBtn = document.querySelector('[data-lp-zoom]');
    if (zoomBtn) { zoomBtn.addEventListener('click', function () { openLightbox(lightboxIndex); }); }
    thumbs.forEach(function (thumb, i) {
      thumb.addEventListener('click', function () {
        var full = thumb.getAttribute('data-full') || '';
        if (mainImg && full !== '') {
          mainImg.removeAttribute('srcset');
          mainImg.removeAttribute('sizes');
          mainImg.src = full;
        }
        thumbs.forEach(function (t) { t.setAttribute('aria-current', t === thumb ? 'true' : 'false'); });
        lightboxIndex = i;
      });
    });
    box.addEventListener('click', function (event) {
      if (event.target === box) { closeLightbox(); }
    });
    var closeEl = box.querySelector('[data-lb-close]');
    if (closeEl) { closeEl.addEventListener('click', closeLightbox); }
    if (lbPrev) { lbPrev.addEventListener('click', function () { showAt(lightboxIndex - 1); }); }
    if (lbNext) { lbNext.addEventListener('click', function () { showAt(lightboxIndex + 1); }); }
    document.addEventListener('keydown', function (event) {
      if (box.hidden) { return; }
      if (event.key === 'Escape') { closeLightbox(); }
      if (event.key === 'ArrowLeft') { showAt(lightboxIndex - 1); }
      if (event.key === 'ArrowRight') { showAt(lightboxIndex + 1); }
    });
    // Swipe on phones.
    var touchX = 0;
    box.addEventListener('touchstart', function (e) { touchX = e.changedTouches[0].clientX; }, { passive: true });
    box.addEventListener('touchend', function (e) {
      var dx = e.changedTouches[0].clientX - touchX;
      if (Math.abs(dx) > 40) { showAt(lightboxIndex + (dx < 0 ? 1 : -1)); }
    }, { passive: true });
  }

  /* --------------------------------------------------------- totals + summary */
  var form = document.getElementById('lpForm');
  var qtyWrap = document.querySelector('[data-lp-qty]');
  var optionInputs = form ? Array.prototype.slice.call(form.querySelectorAll('input[name="option"]')) : [];
  var payInputs = form ? Array.prototype.slice.call(form.querySelectorAll('input[name="payment_method"]')) : [];

  var locWrap = document.querySelector('[data-lp-loc]');
  var divisionSel = document.getElementById('lpDivision');
  var districtSel = document.getElementById('lpDistrict');
  var thanaSel = document.getElementById('lpThana');
  var zoneNote = document.querySelector('[data-lp-zone]');
  var areasByDistrict = null;          // lazily filled from /api/locations
  var areasLoading = false;
  // Keep every district option in memory: rebuilding the visible list must not
  // throw away the other divisions' districts.
  var allDistricts = districtSel
    ? Array.prototype.slice.call(districtSel.options).filter(function (o) { return o.value !== ''; })
        .map(function (o) {
          return { value: o.value, division: o.getAttribute('data-division') || '', text: o.textContent };
        })
    : [];

  var base = form ? parseInt(form.getAttribute('data-base') || '0', 10) : 0;
  var insideCents = form ? parseInt(form.getAttribute('data-inside') || '0', 10) : 0;
  var outsideCents = form ? parseInt(form.getAttribute('data-outside') || '0', 10) : 0;
  var freeDelivery = form ? form.getAttribute('data-free') === '1' : false;

  function currentDelta() {
    for (var i = 0; i < optionInputs.length; i++) {
      if (optionInputs[i].checked) {
        return parseInt(optionInputs[i].getAttribute('data-delta') || '0', 10) || 0;
      }
    }
    return 0;
  }

  function currentQty() {
    if (!qtyWrap) { return 1; }
    var n = parseInt(qtyWrap.querySelector('input').value, 10);
    if (!n || n < 1) { n = 1; }
    if (n > 10) { n = 10; }
    return n;
  }

  /** Nothing about the delivery charge is shown until the area is known. */
  function areaChosen() {
    if (!locWrap) { return true; }
    if (!thanaSel) { return true; }
    return thanaSel.value !== '';
  }

  function isInsideZone() {
    if (!divisionSel || divisionSel.value === '') { return true; }
    return divisionSel.value === 'BD30';
  }

  function deliveryCents() {
    if (!areaChosen()) { return 0; }
    if (freeDelivery) { return 0; }
    return isInsideZone() ? insideCents : outsideCents;
  }

  function selectedPay() {
    for (var i = 0; i < payInputs.length; i++) {
      if (payInputs[i].checked) { return payInputs[i].value; }
    }
    return 'cod';
  }

  function paintZone() {
    if (!zoneNote) { return; }
    var picked = divisionSel && divisionSel.value !== '' && districtSel && districtSel.value !== '';
    if (!picked) { zoneNote.hidden = true; return; }
    var fee = freeDelivery ? 0 : (isInsideZone() ? insideCents : outsideCents);
    zoneNote.hidden = false;
    zoneNote.className = 'lp-zone ' + (isInsideZone() ? 'is-inside' : 'is-outside');
    zoneNote.textContent = (isInsideZone() ? 'Inside Dhaka' : 'Outside Dhaka (nationwide)')
      + ' · Delivery charge ' + (fee > 0 ? money(fee) : 'free');
  }

  function fillDistricts() {
    if (!divisionSel || !districtSel) { return; }
    var division = divisionSel.value;
    var keep = districtSel.getAttribute('data-selected') || '';
    districtSel.innerHTML = '<option value="">' + (division === '' ? 'Select division first' : 'Select district') + '</option>';
    allDistricts.forEach(function (d) {
      if (division === '' || d.division === division) {
        var opt = document.createElement('option');
        opt.value = d.value;
        opt.textContent = d.text;
        if (d.value === keep) { opt.selected = true; }
        districtSel.appendChild(opt);
      }
    });
    districtSel.disabled = division === '';
    districtSel.removeAttribute('data-selected');
  }

  function loadAreas(done) {
    if (areasByDistrict) { done(); return; }
    if (areasLoading) { return; }
    areasLoading = true;
    fetch('/api/locations', { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (payload) {
        var data = (payload && payload.data) || {};
        var map = {};
        (data.divisions || []).forEach(function (d) {
          (d.districts || []).forEach(function (x) { map[x.id] = x.areas || []; });
        });
        areasByDistrict = map;
      })
      .catch(function () { areasByDistrict = {}; })
      .then(function () { areasLoading = false; done(); });
  }

  function fillAreas() {
    if (!thanaSel || !districtSel) { return; }
    var district = districtSel.value;
    var keep = thanaSel.getAttribute('data-selected') || '';
    if (district === '') {
      thanaSel.innerHTML = '<option value="">Select district first</option>';
      thanaSel.disabled = true;
      paintZone();
      refresh();
      return;
    }
    thanaSel.disabled = true;
    thanaSel.innerHTML = '<option value="">Loading…</option>';
    loadAreas(function () {
      var list = (areasByDistrict && areasByDistrict[district]) || [];
      if (list.length === 0) {
        thanaSel.innerHTML = '<option value="">No thana found for this district</option>';
        return;
      }
      thanaSel.innerHTML = '<option value="">Select thana / upazila</option>';
      list = list.slice().sort(function (a, b) {
        var rank = function (x) { return (x === 'thana' || x === 'city') ? 0 : 1; };
        return rank(a.type) - rank(b.type);
      });
      list.forEach(function (a) {
        var opt = document.createElement('option');
        opt.value = a.id;
        opt.textContent = a.en || a.name;
        if (a.id === keep) { opt.selected = true; }
        thanaSel.appendChild(opt);
      });
      thanaSel.disabled = false;
      thanaSel.removeAttribute('data-selected');
      paintZone();
      refresh();
    });
  }

  if (divisionSel) {
    fillDistricts();
    fillAreas();
    divisionSel.addEventListener('change', function () { fillDistricts(); fillAreas(); paintZone(); refresh(); });
    districtSel.addEventListener('change', function () { fillAreas(); paintZone(); refresh(); });
    thanaSel.addEventListener('change', function () { paintZone(); refresh(); });
  }

  function refresh() {
    if (!form) { return; }
    var qty = currentQty();
    var unit = Math.max(0, base + currentDelta());
    var subtotal = unit * qty;
    var known = areaChosen();
    var delivery = deliveryCents();
    var total = subtotal + delivery;

    setText('[data-lp-unit]', money(unit));
    setText('[data-lp-subtotal]', money(subtotal));
    setText('[data-lp-total]', money(known ? total : subtotal));
    setText('[data-lp-sticky-total]', money(known ? total : subtotal));

    var deliveryEl = document.querySelector('[data-lp-delivery]');
    if (deliveryEl) {
      if (!known) {
        deliveryEl.textContent = 'Select your area';
        deliveryEl.classList.add('lp-muted');
      } else {
        deliveryEl.textContent = delivery > 0 ? money(delivery) : 'Free';
        deliveryEl.classList.remove('lp-muted');
      }
    }
    var totalNote = document.querySelector('[data-lp-total-note]');
    if (totalNote) { totalNote.hidden = known; }

    var method = selectedPay();
    var payNow = method === 'cod' ? 0 : (method === 'cod_advance' ? delivery : total);
    var dueLater = Math.max(0, total - payNow);

    setText('[data-lp-pay-now]', known || method === 'cod' ? money(payNow) : '—');
    setText('[data-lp-due-later]', money(dueLater));
    setText('[data-lp-advance-tag]', delivery > 0 ? 'Pay ' + money(delivery) + ' now' : 'Pay now');
    setText('[data-lp-full-tag]', 'Pay ' + money(total) + ' now');
  }

  if (qtyWrap) {
    qtyWrap.addEventListener('click', function (event) {
      var btn = event.target.closest('[data-step]');
      if (!btn) { return; }
      event.preventDefault();
      var input = qtyWrap.querySelector('input');
      input.value = Math.max(1, Math.min(10, currentQty() + parseInt(btn.getAttribute('data-step'), 10)));
      refresh();
    });
    qtyWrap.addEventListener('input', refresh);
  }
  optionInputs.forEach(function (input) { input.addEventListener('change', refresh); });

  /* -------------------------------------------------------- payment switching */
  var walletBoxes = Array.prototype.slice.call(document.querySelectorAll('[data-lp-wallet]'));
  var advanceBox = document.querySelector('[data-lp-advance]');
  var trxField = document.querySelector('[data-lp-trx]');

  function refreshPayment() {
    var selected = selectedPay();
    walletBoxes.forEach(function (hint) {
      hint.classList.toggle('lp-hidden', hint.getAttribute('data-lp-wallet') !== selected);
    });
    if (advanceBox) { advanceBox.classList.toggle('lp-hidden', selected !== 'cod_advance'); }
    if (trxField) { trxField.classList.toggle('lp-hidden', selected === 'cod'); }
    refresh();
  }
  payInputs.forEach(function (input) { input.addEventListener('change', refreshPayment); });
  refreshPayment();
  refresh();

  /* --------------------------------------------------------------- countdown */
  var countEl = document.querySelector('[data-lp-countdown]');
  if (countEl) {
    var ends = parseInt(countEl.getAttribute('data-ends') || '0', 10) * 1000;
    var hEl = countEl.querySelector('[data-cd-h]');
    var mEl = countEl.querySelector('[data-cd-m]');
    var sEl = countEl.querySelector('[data-cd-s]');
    var dEl = countEl.querySelector('[data-cd-d]');
    var tick = function () {
      var left = Math.max(0, ends - Date.now());
      var sec = Math.floor(left / 1000);
      var days = Math.floor(sec / 86400);
      if (dEl) { dEl.textContent = String(days); }
      if (hEl) { hEl.textContent = String(Math.floor((sec % 86400) / 3600)).padStart(2, '0'); }
      if (mEl) { mEl.textContent = String(Math.floor((sec % 3600) / 60)).padStart(2, '0'); }
      if (sEl) { sEl.textContent = String(sec % 60).padStart(2, '0'); }
    };
    tick();
    setInterval(tick, 1000);
  }

  /* ------------------------------------------------------------ copy buttons */
  document.addEventListener('click', function (event) {
    var el = event.target.closest('[data-copy]');
    if (!el) { return; }
    var text = el.getAttribute('data-copy') || '';
    if (text === '') { return; }
    var label = el.querySelector('[data-copy-label]');
    var done = function () {
      if (label) {
        var previous = label.textContent;
        label.textContent = 'Copied';
        setTimeout(function () { label.textContent = previous; }, 1600);
        return;
      }
      var own = el.textContent;
      el.setAttribute('data-copied', '1');
      el.textContent = 'Copied';
      setTimeout(function () {
        el.removeAttribute('data-copied');
        el.textContent = own;
      }, 1600);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(done).catch(function () {});
    } else {
      var ta = document.createElement('textarea');
      ta.value = text;
      document.body.appendChild(ta);
      ta.select();
      try { document.execCommand('copy'); done(); } catch (e) {}
      document.body.removeChild(ta);
    }
  });

  /* ------------------------------------------------------ scroll-to-form CTA */
  Array.prototype.forEach.call(document.querySelectorAll('[data-lp-scroll]'), function (link) {
    link.addEventListener('click', function () {
      var target = document.getElementById('lpForm');
      if (!target) { return; }
      var y = target.getBoundingClientRect().top + window.pageYOffset - 70;
      window.scrollTo({ top: y, behavior: 'smooth' });
      var first = target.querySelector('input[name="name"]');
      if (first) { setTimeout(function () { first.focus({ preventScroll: true }); }, 350); }
    });
  });

  /* ------------------------------------------------------ submit guard + label */
  if (form) {
    form.addEventListener('submit', function () {
      var started = form.querySelector('input[name="form_started"]');
      if (started && !started.value) { started.value = String(Math.floor(Date.now() / 1000) - 5); }
      var btn = form.querySelector('button[type="submit"]');
      if (!btn || btn.disabled) { return; }
      btn.disabled = true;
      btn.classList.add('is-busy');
      var label = btn.querySelector('[data-submit-label]');
      if (label) { label.textContent = 'Placing order…'; }
      setTimeout(function () { btn.disabled = false; btn.classList.remove('is-busy'); }, 6000);
    });
  }
})();
