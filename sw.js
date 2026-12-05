/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 *  The service worker of the admin side and the customer portal (registered by ui/ui/sw-register.tpl). It keeps no page and no
 *  private data: pages always come from the server, and when the network is gone the offline page (?_route=offline) is shown
 *  instead of the browser's error. The theme's own files (styles, scripts, images, fonts under ui/) are kept for speed, served
 *  from the cache and refreshed behind. Change the number in VERSION to drop every cache it holds.
 */

const BASE = new URL('./', self.location).href; // the app's root (it may live in a folder)
// two installs in folders of one site share its caches: each names its own after its root, and drops only its own
const INSTALL = 'nuxbill-sw-' + Array.from(BASE).reduce((h, ch) => (Math.imul(h, 31) + ch.charCodeAt(0)) >>> 0, 7).toString(36) + '-';
const VERSION = INSTALL + '1';
const STATIC = VERSION + '-static';
const SHELL = VERSION + '-shell';
const OFFLINE = BASE + '?_route=offline';
const STATIC_MAX = 300; // files kept at most; the oldest go first
const STATIC_PATH = /^ui\/(?!compiled\/)[^?]*\.(?:css|js|png|jpe?g|gif|svg|webp|ico|woff2?|ttf|eot)$/i;

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(SHELL)
      .then((c) => c.add(new Request(OFFLINE, { cache: 'reload' })))
      .catch(() => {}) // no offline page yet: kept on the next visit
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((names) => Promise.all(names.filter((n) => n.startsWith(INSTALL) && n !== STATIC && n !== SHELL).map((n) => caches.delete(n))))
      .then(() => self.clients.claim())
  );
});

// the offline page again, at most once a day (it carries the company name and the language, which may change)
async function refreshOffline() {
  try {
    const c = await caches.open(SHELL);
    const hit = await c.match(OFFLINE);
    const at = hit ? Date.parse(hit.headers.get('date') || '') : 0;
    if (!hit || !at || Date.now() - at > 86400000) {
      const res = await fetch(new Request(OFFLINE, { cache: 'reload' }));
      if (res.ok) await c.put(OFFLINE, res);
    }
  } catch (e) {}
}

async function trim(c) {
  const keys = await c.keys();
  for (let i = 0; i < keys.length - STATIC_MAX; i++) await c.delete(keys[i]);
}

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin || !url.href.startsWith(BASE)) return;

  if (req.mode === 'navigate') {
    // always the server's page (it is signed in, and changes); the offline page only when the server cannot be reached
    event.respondWith(
      fetch(req)
        .then((res) => { event.waitUntil(refreshOffline()); return res; })
        .catch(() => caches.match(OFFLINE, { cacheName: SHELL }).then((r) => r || Response.error()))
    );
    return;
  }

  const path = url.href.slice(BASE.length).split('#')[0];
  if (!STATIC_PATH.test(path.split('?')[0])) return;
  // the theme's files: from the cache at once, refreshed from the server behind (the worker is kept alive until the copy is saved)
  const work = caches.open(STATIC).then(async (c) => {
    const hit = await c.match(req);
    const net = fetch(req);
    const saved = net.then((res) => {
      if (res.ok && res.type === 'basic') return c.put(req, res.clone()).then(() => trim(c));
    }).catch(() => {});
    return { hit, net, saved };
  });
  event.waitUntil(work.then((w) => w.saved).catch(() => {}));
  // the cache could not be used (storage full or blocked): straight from the network. A failed network request is still an error
  event.respondWith(work.then((w) => w.hit || w.net, () => fetch(req)).catch(() => Response.error()));
});
