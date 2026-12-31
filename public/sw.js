/* Yazd Zaban service worker: offline document and public page cache.
   A dynamic response is cached ONLY when the server sends X-Public-Cache: 1 and does
   not mark it private. Authenticated/personalized responses are never cached.
   `/offline` is a standalone static document with no CSRF token, user data or layout. */
const SHELL_CACHE = 'yz-shell-v6';
const PAGE_CACHE = 'yz-public-v6';
const SHELL = ['/offline', '/css/app.css', '/js/app.js', '/manifest.webmanifest', '/icons/icon-192.png', '/fonts/Vazirmatn-Regular.woff2', '/fonts/Vazirmatn-Bold.woff2'];

const PUBLIC_PAGES = new Set([
  '/', '/offline', '/about', '/contact', '/faq', '/courses', '/resources', '/blog',
  '/free-discussion', '/classes', '/placement', '/community',
]);

const PUBLIC_ASSET_PREFIXES = ['/css/', '/js/', '/fonts/', '/icons/'];

const PRIVATE_PREFIXES = [
  '/admin', '/teacher', '/dashboard', '/learn', '/exercises', '/submissions', '/vocabulary',
  '/bookings', '/orders', '/profile', '/notifications', '/messages', '/my', '/payments',
  '/auth', '/logout', '/report', '/newsletter', '/certificates', '/media/protected',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(SHELL_CACHE)
      // Cache each static asset independently. One missing asset must not break installation.
      .then((cache) => Promise.allSettled(SHELL.map((url) => cache.add(url))))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== SHELL_CACHE && k !== PAGE_CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim())
  );
});

self.addEventListener('message', (event) => {
  if (event.data && event.data.type === 'CLEAR_CACHES') {
    // Logout purges every potentially user-specific/public page cache, but keeps the
    // static shell so the offline page and public assets continue to work.
    // Do not refetch shell assets during logout: an unauthenticated fetch can rotate the
    // session cookie while the user is already opening the login page. Keep the existing
    // shell cache (installed at registration) and delete every other cache.
    event.waitUntil(
      caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== SHELL_CACHE).map((k) => caches.delete(k))))
    );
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
  caches.open(PAGE_CACHE).then((c) => c.put(request, copy)).catch(() => {});
}

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;
  if (req.headers.has('authorization') || req.headers.has('range')) return;
  if (isPrivatePath(url.pathname)) return;

  if (isStaticAsset(url.pathname)) {
    event.respondWith(
      fetch(req).then((res) => {
        putIfAllowed(req, res);
        return res;
      }).catch(() => caches.match(req).then((cached) => cached || new Response('', { status: 503, statusText: 'Offline' })))
    );
    return;
  }

  if (isCacheablePublicPage(url.pathname)) {
    event.respondWith(
      fetch(req).then((res) => {
        putIfAllowed(req, res);
        return res;
      }).catch(() => caches.match(req).then((cached) => cached || caches.match('/offline')))
    );
  }
});
