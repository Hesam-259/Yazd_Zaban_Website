/* Yazd Zaban service worker: offline shell and public page cache.
   Never caches authenticated areas, payments, messages or private media. */
const CACHE = 'yz-shell-v1';
const SHELL = ['/', '/offline', '/css/app.css', '/js/app.js', '/manifest.webmanifest', '/icons/icon-192.png', '/fonts/Vazirmatn-Regular.woff2', '/fonts/Vazirmatn-Bold.woff2'];

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim())
  );
});

function isPrivatePath(url) {
  return /^\/(admin|teacher|dashboard|learn|exercises|submissions|vocabulary|bookings|orders|profile|notifications|messages|my|payments|auth|logout|placement\/result)/.test(url.pathname)
    || url.pathname.startsWith('/certificates/') && url.pathname.endsWith('/print');
}

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin || isPrivatePath(url)) return;

  // Static assets: cache first.
  if (url.pathname.startsWith('/css/') || url.pathname.startsWith('/js/') || url.pathname.startsWith('/fonts/') || url.pathname.startsWith('/icons/')) {
    event.respondWith(caches.match(req).then((cached) => cached || fetch(req).then((res) => {
      if (res.ok) caches.open(CACHE).then((c) => c.put(req, res.clone()));
      return res;
    })));
    return;
  }

  // Public pages: network first, cached copy or offline page as fallback.
  event.respondWith(fetch(req).then((res) => {
    if (res.ok) caches.open(CACHE).then((c) => c.put(req, res.clone()));
    return res;
  }).catch(() => caches.match(req).then((cached) => cached || caches.match('/offline'))));
});
