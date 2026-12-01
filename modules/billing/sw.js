/*
 * Storefront service worker.
 *
 * It makes the site installable and shows a friendly page when the visitor is offline. It never keeps
 * pages: carts, invoices, accounts and tickets always come from the server. Only the shared look
 * (css, images, scripts the site itself serves) is kept as a fallback for when the network is gone.
 *
 * Shared files are always asked for from the server first, so a published image or stylesheet shows
 * on the next visit. The saved copy is used only when the server cannot be reached. Responses that
 * say private or no-store are never saved.
 */
const VERSION = 'gsw-pwa-2';
const SHELL = VERSION + '-shell';
const OFFLINE_URL = new URL('offline.html', self.registration.scope).href;
const ASSET_PATHS = ['/css/', '/images/', '/js/'];

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(SHELL).then((cache) => cache.add(OFFLINE_URL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((key) => key.indexOf('gsw-pwa-') === 0 && key.indexOf(VERSION) !== 0).map((key) => caches.delete(key))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (url.origin !== self.location.origin) return;

  if (request.mode === 'navigate') {
    event.respondWith(fetch(request).catch(() => caches.match(OFFLINE_URL)));
    return;
  }

  const scopePath = new URL(self.registration.scope).pathname;
  const inAssets = ASSET_PATHS.some((p) => url.pathname.indexOf(scopePath.replace(/\/$/, '') + p) === 0);
  if (!inAssets) return;
  // Ask the server first, so a published change shows at once. The saved copy is used only when the server cannot be reached.
  event.respondWith(
    fetch(request)
      .then((response) => {
        if (response && response.ok && canKeep(response)) {
          const copy = response.clone();
          caches.open(VERSION + '-assets').then((cache) => cache.put(request, copy));
        }
        return response;
      })
      .catch(() => caches.match(request))
  );
});

// Responses marked private or no-store belong to one visitor, so they are never saved for later.
function canKeep(response) {
  const control = (response.headers.get('Cache-Control') || '').toLowerCase();
  return control.indexOf('private') === -1 && control.indexOf('no-store') === -1;
}
