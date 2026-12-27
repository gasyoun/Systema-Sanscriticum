/* H1488 — cabinet PWA shell service worker
 * Network-first for navigations; offline.html fallback when the network fails.
 * Precaches only the static shell — never HTML authenticated pages.
 */
// Retire the v2 shell, which may contain cached temporary errors.
const CACHE = 'ors-cabinet-shell-v3';
const SHELL = [
  '/offline.html',
  '/manifest.webmanifest',
  '/favicon.ico',
  '/images/logo.png',
];

// CacheStorage is shared by the entire origin. Only retire older numbered
// versions of our own shell, never downloaded lessons or a newer shell on rollback.
const shellVersion = /^ors-cabinet-shell-v(\d+)$/;
function isObsoleteShell(name) {
  const current = shellVersion.exec(CACHE);
  const candidate = shellVersion.exec(name);
  return current && candidate && Number(candidate[1]) < Number(current[1]);
}

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE).then((cache) => cache.addAll(SHELL)).then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) =>
      Promise.all(keys.filter(isObsoleteShell).map((k) => caches.delete(k)))
    ).then(() => self.clients.claim())
  );
});

// An unavailable cache must not prevent a working network request.
function matchShell(request) {
  return caches.match(request, { cacheName: CACHE }).catch(() => undefined);
}

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') {
    return;
  }

  // Navigations: network first, offline shell on failure.
  if (req.mode === 'navigate') {
    event.respondWith(
      fetch(req).catch(async () => (await matchShell('/offline.html')) ?? new Response(
        'Нет подключения к интернету. Попробуйте ещё раз.',
        { status: 503, headers: { 'Content-Type': 'text/plain; charset=UTF-8', 'Cache-Control': 'no-store' } }
      ))
    );
    return;
  }

  // Shell assets: cache first, then network.
  const url = new URL(req.url);
  if (SHELL.includes(url.pathname)) {
    event.respondWith(
      matchShell(req).then((hit) => hit || fetch(req).then((res) => {
        // A temporary 4xx/5xx must not poison future cache-first requests.
        if (!res.ok) return res;
        const copy = res.clone();
        return caches.open(CACHE).then((c) => c.put(req, copy)).catch(() => {
          // A cache write failure must not discard a valid network response.
        }).then(() => res);
      }))
    );
  }
});
