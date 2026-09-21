/**
 * Minimal PWA install hint — używany przez starszy shell; SPA rejestruje SW w registerPwa.ts.
 */
(function () {
  if (!('serviceWorker' in navigator)) return;
  window.addEventListener('load', function () {
    navigator.serviceWorker.register('/sw.js').catch(function () {});
  });
})();
