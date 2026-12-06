/* AllStore landing page.
   Everything here is progressive: the order form works without JavaScript
   (the server recalculates every total). This file only adds the live summary,
   gallery, countdown and payment hints. No inline script — the site's CSP
   forbids it. */
(function () {
  'use strict';

  var body = document.body;
  var symbol = body.getAttribute('data-currency-symbol') || '৳';

  function money(cents) {
    var value = (Math.round(cents) / 100).toFixed(2);
    return symbol + value.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  }

  /* ------------------------------------------------------------------ gallery */
  var mainImg = document.querySelector('[data-lp-main]');
  var thumbs = Array.prototype.slice.call(document.querySelectorAll('[data-lp-thumb]'));
  thumbs.forEach(function (thumb) {
    thumb.addEventListener('click', function () {
      var full = thumb.getAttribute('data-full') || '';
      if (!mainImg || full === '') { return; }
      mainImg.removeAttribute('srcset');
      mainImg.removeAttribute('sizes');
      mainImg.src = full;
      thumbs.forEach(function (t) { t.setAttribute('aria-current', t === thumb ? 'true' : 'false'); });
    });
  });

  /* --------------------------------------------------------- totals + summary */
  var form = document.getElementById('lpForm');
  var qtyWrap = document.querySelector('[data-lp-qty]');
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
  var AREA_TYPES = { thana: 'থানা', upazila: 'উপজেলা', city: 'সিটি', union: 'ইউনিয়ন' };
  var optionInputs = form ? Array.prototype.slice.call(form.querySelectorAll('input[name="option"]')) : [];

  var base = form ? parseInt(form.getAttribute('data-base') || '0', 10) : 0;
  var insideCents = form ? parseInt(form.getAttribute('data-inside') || '0', 10) : 0;
  var outsideCents = form ? parseInt(form.getAttribute('data-outside') || '0', 10) : 0;
  var freeDelivery = form ? form.getAttribute('data-free') === '1' : false;

  function currentDelta() {
    for (var i = 0; i < optionInputs.length; i++) {
      if (optionInputs[i].checked) {
        var raw = optionInputs[i].getAttribute('data-delta') || '0';
        return parseInt(raw, 10) || 0;
      }
    }
    return 0;
  }

  function currentQty() {
    if (!qtyWrap) { return 1; }
    var input = qtyWrap.querySelector('input');
    var n = parseInt(input.value, 10);
    if (!n || n < 1) { n = 1; }
    if (n > 10) { n = 10; }
    return n;
  }

  /* Dhaka division is the "inside Dhaka" band — the server applies the same rule. */
  function isInsideZone() {
    if (!divisionSel || divisionSel.value === '') { return true; }
    return divisionSel.value === 'BD30';
  }

  function deliveryCents() {
    if (freeDelivery) { return 0; }
    return isInsideZone() ? insideCents : outsideCents;
  }

  function paintZone() {
    if (!zoneNote) { return; }
    var chosen = divisionSel && divisionSel.value !== '' && districtSel && districtSel.value !== '';
    if (!chosen) { zoneNote.hidden = true; return; }
    var fee = deliveryCents();
    var label = isInsideZone() ? 'ঢাকার ভিতরে' : 'ঢাকার বাইরে (সারা বাংলাদেশ)';
    zoneNote.hidden = false;
    zoneNote.textContent = label + ' · ডেলিভারি চার্জ ' + (fee > 0 ? money(fee) : 'ফ্রি');
    zoneNote.className = 'lp-zone ' + (isInsideZone() ? 'is-inside' : 'is-outside');
  }

  function fillDistricts() {
    if (!divisionSel || !districtSel) { return; }
    var division = divisionSel.value;
    var keep = districtSel.getAttribute('data-selected') || '';
    districtSel.innerHTML = '<option value="">' + (division === '' ? 'আগে বিভাগ বেছে নিন' : 'জেলা বেছে নিন') + '</option>';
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

  function loadAreas(districtId, done) {
    if (areasByDistrict) { done(); return; }
    if (areasLoading) { return; }
    areasLoading = true;
    fetch('/api/locations', { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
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
      thanaSel.innerHTML = '<option value="">আগে জেলা বেছে নিন</option>';
      thanaSel.disabled = true;
      paintZone();
      return;
    }
    thanaSel.disabled = true;
    thanaSel.innerHTML = '<option value="">লোড হচ্ছে…</option>';
    loadAreas(district, function () {
      var list = (areasByDistrict && areasByDistrict[district]) || [];
      if (list.length === 0) {
        thanaSel.innerHTML = '<option value="">এই জেলার থানা পাওয়া যায়নি</option>';
        return;
      }
      thanaSel.innerHTML = '<option value="">থানা / উপজেলা বেছে নিন</option>';
      // City thanas first (fastest delivery), then upazilas.
      list = list.slice().sort(function (a, b) {
        var rank = function (x) { return x === 'thana' ? 0 : (x === 'city' ? 0 : 1); };
        return rank(a.type) - rank(b.type) || 0;
      });
      list.forEach(function (a) {
        var opt = document.createElement('option');
        opt.value = a.id;
        opt.textContent = a.name;
        if (a.id === keep) { opt.selected = true; }
        thanaSel.appendChild(opt);
      });
      thanaSel.disabled = false;
      thanaSel.removeAttribute('data-selected');
      paintZone();
    });
  }

  if (divisionSel) {
    fillDistricts();
    fillAreas();
    divisionSel.addEventListener('change', function () {
      fillDistricts();
      fillAreas();
      paintZone();
      refresh();
    });
    districtSel.addEventListener('change', function () {
      fillAreas();
      paintZone();
      refresh();
    });
    thanaSel.addEventListener('change', function () { paintZone(); refresh(); });
  }

  function setText(selector, value) {
    Array.prototype.forEach.call(document.querySelectorAll(selector), function (el) {
      el.textContent = value;
    });
  }

  function refresh() {
    if (!form) { return; }
    var qty = currentQty();
    var unit = Math.max(0, base + currentDelta());
    var subtotal = unit * qty;
    var delivery = deliveryCents();
    var total = subtotal + delivery;
    setText('[data-lp-unit]', money(unit));
    setText('[data-lp-subtotal]', money(subtotal));
    setText('[data-lp-delivery]', delivery > 0 ? money(delivery) : 'ফ্রি');
    setText('[data-lp-total]', money(total));
    setText('[data-lp-sticky-total]', money(total));
    setText('[data-lp-advance-amount]', money(delivery));
    var payMethodNow = 'cod';
    (payInputs || []).forEach(function (i) { if (i.checked) { payMethodNow = i.value; } });
    if (advanceBox) {
      advanceBox.classList.toggle('lp-hidden', payMethodNow !== 'cod_advance');
    }
  }

  if (qtyWrap) {
    qtyWrap.addEventListener('click', function (event) {
      var btn = event.target.closest('[data-step]');
      if (!btn) { return; }
      event.preventDefault();
      var input = qtyWrap.querySelector('input');
      var next = currentQty() + parseInt(btn.getAttribute('data-step'), 10);
      input.value = Math.max(1, Math.min(10, next));
      refresh();
    });
    qtyWrap.addEventListener('input', refresh);
  }
  optionInputs.forEach(function (input) { input.addEventListener('change', refresh); });

  /* -------------------------------------------------------- payment switching */
  var payInputs = form ? Array.prototype.slice.call(form.querySelectorAll('input[name="payment_method"]')) : [];
  var walletBoxes = Array.prototype.slice.call(document.querySelectorAll('[data-lp-wallet]'));
  var advanceBox = document.querySelector('[data-lp-advance]');
  var trxField = document.querySelector('[data-lp-trx]');
  function refreshPayment() {
    var selected = 'cod';
    payInputs.forEach(function (i) { if (i.checked) { selected = i.value; } });
    walletBoxes.forEach(function (box) {
      box.classList.toggle('lp-hidden', box.getAttribute('data-lp-wallet') !== selected);
    });
    if (advanceBox) { advanceBox.classList.toggle('lp-hidden', selected !== 'cod_advance'); }
    if (trxField) { trxField.classList.toggle('lp-hidden', selected === 'cod'); }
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
      var left = ends - Date.now();
      if (left <= 0) {
        countEl.innerHTML = '<strong>অফারের সময় শেষ</strong>';
        if (window.__lpCountdownRun) { window.clearInterval(window.__lpCountdownRun); }
        return;
      }
      var total = Math.floor(left / 1000);
      var days = Math.floor(total / 86400);
      var hours = Math.floor((total % 86400) / 3600);
      var minutes = Math.floor((total % 3600) / 60);
      var seconds = total % 60;
      var pad = function (n) { return (n < 10 ? '0' : '') + n; };
      if (dEl) { dEl.textContent = days; }
      if (hEl) { hEl.textContent = pad(hours); }
      if (mEl) { mEl.textContent = pad(minutes); }
      if (sEl) { sEl.textContent = pad(seconds); }
    };
    tick();
    window.__lpCountdownRun = window.setInterval(tick, 1000);
  }

  /* ------------------------------------------------------------ copy buttons */
  document.addEventListener('click', function (event) {
    var el = event.target.closest('[data-copy]');
    if (!el) { return; }
    var value = el.getAttribute('data-copy') || '';
    if (value === '') { return; }
    event.preventDefault();
    var label = el.querySelector('[data-copy-label]');
    var done = function () {
      if (!label) { return; }
      var original = label.textContent;
      label.textContent = 'কপি হয়েছে ✓';
      window.setTimeout(function () { label.textContent = original; }, 1800);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(value).then(done, function () { window.prompt('কপি করুন', value); });
    } else {
      window.prompt('কপি করুন', value);
    }
  });

  /* -------------------------------------------------------------- sticky bar */
  var sticky = document.querySelector('.lp-sticky');
  if (sticky && form && 'IntersectionObserver' in window) {
    new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        sticky.classList.toggle('is-hidden', entry.isIntersecting);
      });
    }, { threshold: 0.16 }).observe(form);
  }
  Array.prototype.forEach.call(document.querySelectorAll('[data-lp-scroll]'), function (link) {
    link.addEventListener('click', function (event) {
      var target = document.getElementById('lpForm');
      if (!target) { return; }
      event.preventDefault();
      target.scrollIntoView({ behavior: 'smooth', block: 'start' });
      var first = target.querySelector('input[name="name"]');
      if (first) { window.setTimeout(function () { first.focus({ preventScroll: true }); }, 380); }
    });
  });

  /* ------------------------------------------------------------ form submit */
  if (form) {
    var startedField = form.querySelector('input[name="form_started"]');
    if (startedField && !startedField.value) { startedField.value = String(Math.floor(Date.now() / 1000)); }
    form.addEventListener('submit', function () {
      var btn = form.querySelector('.lp-submit');
      if (btn && !btn.disabled) {
        btn.disabled = true;
        var label = btn.querySelector('[data-submit-label]');
        if (label) { label.textContent = 'অর্ডার নেওয়া হচ্ছে…'; }
      }
    });
  }
})();
