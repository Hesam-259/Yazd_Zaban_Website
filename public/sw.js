/* Yazd Zaban service worker: offline shell and public page cache.
   Positive public-cache policy: a response is cached ONLY when the server explicitly sends
   X-Public-Cache: 1 and does not mark it private. Authenticated/personalized responses are
   marked X-Private-Response: 1 with Cache-Control: private, no-store and are never cached.
   Installation precaches only static assets. The homepage is fetched at runtime and cached
   only when the server sends the public cache marker. */
const CACHE = 'yz-shell-v4';
const SHELL = ['/offline', '/css/app.css', '/js/app.js', '/manifest.webmanifest', '/icons/icon-192.png', '/fonts/Vazirmatn-Regular.woff2', '/fonts/Vazirmatn-Bold.woff2'];

const PUBLIC_PAGES = new Set([
  '/', '/offline', '/about', '/contact', '/faq', '/courses', '/resources', '/blog',
  '/free-discussion', '/classes', '/placement', '/community',
]);

const PUBLIC_ASSET_PREFIXES = ['/css/', '/js/', '/fonts/', '/icons/'];

const PRIVATE_PREFIXES = [
  '/admin', '/teacher', '/dashboard', '/learn', '/exercises', '/submissions', '/vocabulary',
  '/bookings', '/orders', '/profile', '/notifications', '/messages', '/my', '/payments',
  '/auth', '/logout', '/report', '/newsletter', '/certificates',
];

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim())
  );
});

self.addEventListener('message', (event) => {
  if (event.data && event.data.type === 'CLEAR_CACHES') {
    event.waitUntil(caches.keys().then((keys) => Promise.all(keys.map((k) => caches.delete(k)))));
  }
});

function isPrivatePath(pathname) {
  if (PRIVATE_PREFIXES.some((p) => pathname === p || pathname.startsWith(p + '/'))) return true;
  if (/\/(download|attachment|audio|print)(\/|$)/.test(pathname)) return true;
  return false;
}

function isCacheablePublicPage(pathname) {
  if (PUBLIC_PAGES.has(pathname)) return true;
  return /^\/(courses|resources|blog|free-discussion|community)\/[a-z0-9-]+\/?$/.test(pathname);
}

function isStaticAsset(pathname) {
  return PUBLIC_ASSET_PREFIXES.some((p) => pathname.startsWith(p)) && !pathname.endsWith('/sw.js');
}

function canStore(response) {
  if (!response || !response.ok || response.type !== 'basic') return false;
  if (response.headers.has('content-disposition')) return false;
  if (response.headers.has('set-cookie')) return false;
  if (response.headers.get('x-private-response')) return false;
  // Positive policy: require the server's explicit public cache marker.
  if (response.headers.get('x-public-cache') !== '1') return false;
  const cacheControl = (response.headers.get('cache-control') || '').toLowerCase();
  if (cacheControl.includes('no-store') || cacheControl.includes('private')) return false;
  return true;
}

function putIfAllowed(request, response) {
  if (!canStore(response)) return;
  const copy = response.clone();
  caches.open(CACHE).then((c) => c.put(request, copy)).catch(() => {});
}

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;
  if (req.headers.has('authorization') || req.headers.has('range')) return;
  if (isPrivatePath(url.pathname)) return;

  if (isStaticAsset(url.pathname)) {
    event.respondWith(caches.match(req).then((cached) => cached || fetch(req).then((res) => {
      putIfAllowed(req, res);
      return res;
    })));
    return;
  }

  if (isCacheablePublicPage(url.pathname)) {
    event.respondWith(fetch(req).then((res) => {
      putIfAllowed(req, res);
      return res;
    }).catch(() => caches.match(req).then((cached) => cached || caches.match('/offline'))));
  }
});
