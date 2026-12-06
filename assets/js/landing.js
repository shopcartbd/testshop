/* Landing page behaviour: gallery switching, quantity stepper, live total,
   copy-to-clipboard and a sticky order bar that hides while the form is on
   screen. No inline script anywhere (the site's CSP forbids it). */
(function () {
  'use strict';

  var main = document.querySelector('[data-lp-main]');
  var thumbs = Array.prototype.slice.call(document.querySelectorAll('[data-lp-thumb]'));
  thumbs.forEach(function (btn) {
    btn.addEventListener('click', function () {
      var full = btn.getAttribute('data-full') || '';
      if (!main || full === '') { return; }
      main.removeAttribute('srcset');
      main.removeAttribute('sizes');
      main.src = full;
      thumbs.forEach(function (t) { t.classList.toggle('is-active', t === btn); });
    });
  });

  /* quantity stepper + live total */
  var qtyWrap = document.querySelector('[data-lp-qty]');
  var form = document.getElementById('lpOrderForm');
  var totalEl = document.querySelector('[data-lp-total]');
  var unitCents = 0;
  if (totalEl) {
    var digits = (totalEl.textContent || '').replace(/[^\d.]/g, '');
    unitCents = Math.round(parseFloat(digits || '0') * 100);
  }
  function money(cents) {
    var symbol = (document.body.getAttribute('data-currency-symbol') || '৳');
    return symbol + (cents / 100).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  }
  function refreshTotal() {
    if (!qtyWrap || !totalEl || unitCents <= 0) { return; }
    var input = qtyWrap.querySelector('input');
    var qty = Math.max(1, Math.min(10, parseInt(input.value, 10) || 1));
    totalEl.textContent = money(unitCents * qty);
  }
  if (qtyWrap) {
    qtyWrap.addEventListener('click', function (event) {
      var btn = event.target.closest('[data-step]');
      if (!btn) { return; }
      event.preventDefault();
      var input = qtyWrap.querySelector('input');
      var next = (parseInt(input.value, 10) || 1) + parseInt(btn.getAttribute('data-step'), 10);
      input.value = Math.max(1, Math.min(10, next));
      refreshTotal();
    });
    qtyWrap.addEventListener('input', refreshTotal);
    refreshTotal();
  }

  /* copy buttons (payment number, share link) */
  document.addEventListener('click', function (event) {
    var el = event.target.closest('[data-copy]');
    if (!el) { return; }
    var value = el.getAttribute('data-copy') || '';
    if (value === '') { return; }
    event.preventDefault();
    var done = function () {
      var label = el.querySelector('span');
      if (label) {
        var original = label.textContent;
        label.textContent = 'কপি হয়েছে';
        setTimeout(function () { label.textContent = original; }, 1600);
      }
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(value).then(done, function () { window.prompt('কপি করুন', value); });
    } else {
      window.prompt('কপি করুন', value);
    }
  });

  /* sticky bar: hide while the order form is visible */
  var bar = document.querySelector('.lp-stickybar');
  if (bar && form && 'IntersectionObserver' in window) {
    new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        bar.classList.toggle('is-hidden', entry.isIntersecting);
      });
    }, { threshold: 0.12 }).observe(form);
  }

  /* smooth scroll for the sticky CTA */
  document.querySelectorAll('.lp-stickybar a[href^="#"]').forEach(function (link) {
    link.addEventListener('click', function (event) {
      var target = document.querySelector(link.getAttribute('href'));
      if (!target) { return; }
      event.preventDefault();
      target.scrollIntoView({ behavior: 'smooth', block: 'center' });
      var input = target.querySelector('input[name="name"]');
      if (input) { setTimeout(function () { input.focus({ preventScroll: true }); }, 380); }
    });
  });
})();
