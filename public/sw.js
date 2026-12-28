/* Yazd Zaban service worker: offline shell and public page cache.
   Only explicitly allowed public assets/pages are cached. Never caches authenticated areas,
   downloads, private files, payments, messages or responses with Content-Disposition. */
const CACHE = 'yz-shell-v2';
const SHELL = ['/', '/offline', '/css/app.css', '/js/app.js', '/manifest.webmanifest', '/icons/icon-192.png', '/fonts/Vazirmatn-Regular.woff2', '/fonts/Vazirmatn-Bold.woff2'];

// Exact public pages that may be cached. Everything else is network-only.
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

function isPrivatePath(pathname) {
  if (PRIVATE_PREFIXES.some((p) => pathname === p || pathname.startsWith(p + '/'))) return true;
  // Never cache download/attachment/audio endpoints or visitor-specific result pages.
  if (/\/(download|attachment|audio|print)(\/|$)/.test(pathname)) return true;
  return false;
}

function isCacheablePublicPage(pathname) {
  if (PUBLIC_PAGES.has(pathname)) return true;
  // Public detail pages only (single path segment after the section).
  return /^\/(courses|resources|blog|free-discussion|community)\/[a-z0-9-]+\/?$/.test(pathname);
}

function isStaticAsset(pathname) {
  return PUBLIC_ASSET_PREFIXES.some((p) => pathname.startsWith(p)) && !pathname.endsWith('/sw.js');
}

function canStore(response) {
  if (!response || !response.ok || response.type !== 'basic') return false;
  if (response.headers.has('content-disposition')) return false;
  if (response.headers.has('set-cookie')) return false;
  // Authenticated responses are personalized; never put them in a shared cache.
  const cookies = response.headers.get('x-private-response');
  if (cookies) return false;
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

  // Static assets: cache first.
  if (isStaticAsset(url.pathname)) {
    event.respondWith(caches.match(req).then((cached) => cached || fetch(req).then((res) => {
      putIfAllowed(req, res);
      return res;
    })));
    return;
  }

  // Only explicitly allow-listed public pages use the offline fallback.
  if (isCacheablePublicPage(url.pathname)) {
    event.respondWith(fetch(req).then((res) => {
      putIfAllowed(req, res);
      return res;
    }).catch(() => caches.match(req).then((cached) => cached || caches.match('/offline'))));
  }
  // All other requests (downloads, personalized data, APIs) go straight to the network and are never cached.
});
