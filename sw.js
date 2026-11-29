self.addEventListener('install', (e) => {
  self.skipWaiting();
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys().then((keys) =>
      Promise.all(keys.map((k) => caches.delete(k)))
    )
  );
  self.clients.claim();
});

self.addEventListener('fetch', (e) => {
  // Only intercept simple GET navigations/assets. POST/PUT/DELETE (e.g. form
  // submissions like saving attendance) must go straight to the network
  // untouched, and any failure must not surface as an uncaught rejection.
  if (e.request.method !== 'GET') {
    return;
  }
  e.respondWith(
    fetch(e.request).catch(() => {
      return new Response('', { status: 503, statusText: 'Offline' });
    })
  );
});
