/* =====================================================================
   Theme boot — runs before paint so the saved theme never flashes.
   Loaded synchronously in <head> (small, same-origin, CSP safe).
   ===================================================================== */
(function () {
  try {
    var saved = localStorage.getItem('as:theme');
    var system = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    var mode = saved === 'dark' || saved === 'light' ? saved : system;
    document.documentElement.setAttribute('data-theme', mode);
  } catch (e) {
    document.documentElement.setAttribute('data-theme', 'light');
  }
})();
