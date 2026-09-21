/** Rejestracja service workera + link do manifestu (instalacja PWA). */
export function registerPwa(): void {
  if (typeof document !== 'undefined') {
    void fetch('/manifest.webmanifest', { credentials: 'same-origin' })
      .then((r) => {
        if (!r.ok) return;
        if (document.querySelector('link[rel="manifest"]')) return;
        const link = document.createElement('link');
        link.rel = 'manifest';
        link.href = '/manifest.webmanifest';
        document.head.appendChild(link);
      })
      .catch(() => {
        /* Basic Auth / brak manifestu — ignoruj */
      });
    if (!document.querySelector('meta[name="theme-color"]')) {
      const meta = document.createElement('meta');
      meta.name = 'theme-color';
      meta.content = '#00AB35';
      document.head.appendChild(meta);
    }
  }

  if (!('serviceWorker' in navigator)) return;
  const register = () => {
    void navigator.serviceWorker.register('/sw.js').catch(() => {
      /* hosting / dev bez SW — OK */
    });
  };
  if (document.readyState === 'complete') register();
  else window.addEventListener('load', register, { once: true });
}
