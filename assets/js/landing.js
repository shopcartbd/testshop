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
  var areaSelect = form ? form.querySelector('select[name="area"]') : null;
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

  function deliveryCents() {
    if (freeDelivery) { return 0; }
    if (!areaSelect) { return insideCents; }
    return areaSelect.value === 'outside' ? outsideCents : insideCents;
  }

  function setText(selector, value) {
    var el = document.querySelector(selector);
    if (el) { el.textContent = value; }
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
  if (areaSelect) { areaSelect.addEventListener('change', refresh); }
  optionInputs.forEach(function (input) { input.addEventListener('change', refresh); });

  /* -------------------------------------------------------- payment switching */
  var payInputs = form ? Array.prototype.slice.call(form.querySelectorAll('input[name="payment_method"]')) : [];
  var walletBoxes = Array.prototype.slice.call(document.querySelectorAll('[data-lp-wallet]'));
  var trxField = document.querySelector('[data-lp-trx]');
  function refreshPayment() {
    var selected = 'cod';
    payInputs.forEach(function (i) { if (i.checked) { selected = i.value; } });
    walletBoxes.forEach(function (box) {
      box.classList.toggle('lp-hidden', box.getAttribute('data-lp-wallet') !== selected);
    });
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
