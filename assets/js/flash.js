/* Flash sale page: the sticky timer only appears once the hero has scrolled
   away, so the two timers never shout at the same time. */
(() => {
  'use strict';
  const bar = document.querySelector('.flash-sticky');
  const hero = document.querySelector('.flash-hero');
  if (!bar) return;
  if (!hero || !('IntersectionObserver' in window)) { bar.classList.add('is-visible'); return; }
  const io = new IntersectionObserver((entries) => {
    entries.forEach((entry) => {
      bar.classList.toggle('is-visible', !entry.isIntersecting);
    });
  }, { rootMargin: '-72px 0px 0px 0px', threshold: 0 });
  io.observe(hero);
})();
