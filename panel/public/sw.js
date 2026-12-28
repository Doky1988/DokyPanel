/* DokyPanel service worker – offline héj és statikus gyorsítótár.
 *
 * Biztonsági elv: bejelentkezett HTML oldal, űrlap, API válasz vagy CSRF token SOHA nem kerül
 * a cache-be. Csak a statikus erőforrások (CSS, JS, ikonok) és az offline oldal tárolódnak.
 * A HTML navigációk mindig a hálózatról jönnek; hálózat hiányában az offline.html jelenik meg.
 */
'use strict';

const VERSION = '0.19.14';
const CACHE = 'dokypanel-static-v' + VERSION;
const OFFLINE_URL = '/offline.html';
const PRECACHE = [
  OFFLINE_URL,
  '/favicon.svg',
  '/pwa/icon-192.png',
  '/pwa/icon-512.png'
];
const STATIC_PREFIXES = ['/css/', '/js/', '/pwa/'];
const STATIC_FILES = ['/favicon.svg', '/favicon.ico'];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE)
      .then((cache) => cache.addAll(PRECACHE))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(
        keys
          .filter((key) => key.startsWith('dokypanel-') && key !== CACHE)
          .map((key) => caches.delete(key))
      ))
      .then(() => self.clients.claim())
  );
});

function isStaticAsset(url) {
  return STATIC_PREFIXES.some((prefix) => url.pathname.startsWith(prefix))
    || STATIC_FILES.includes(url.pathname);
}

async function handleNavigation(request) {
  try {
    // A fetch belsőleg követi az átirányításokat, de a végső HTML-t nem szabad az
    // eredeti URL alá csomagolni (különben a relatív linkek/assetek rossz útvonalra
    // mennek). Átirányítás esetén a böngészőt a végleges URL-re irányítjuk.
    const fresh = new Request(request.url, {
      method: 'GET',
      redirect: 'follow',
      credentials: 'same-origin',
      headers: { Accept: 'text/html,application/xhtml+xml' }
    });
    const response = await fetch(fresh);
    if (response.redirected) {
      return Response.redirect(response.url, 302);
    }
    return response;
  } catch (error) {
    // Csak valódi offline állapotban mutassuk az offline oldalt. Tanúsítvány- vagy
    // szerverhibánál a fetch hibáját továbbdobjuk, hogy a böngésző saját
    // tanúsítvány-figyelmeztetése / hibaoldala jelenjen meg, ne az offline kártya.
    if (typeof navigator !== 'undefined' && navigator.onLine === false) {
      const offline = await caches.match(OFFLINE_URL);
      if (offline) {
        return offline;
      }
    }
    throw error;
  }
}

async function handleStatic(request) {
  const cache = await caches.open(CACHE);
  const cached = await cache.match(request);
  if (cached) {
    return cached;
  }
  const response = await fetch(request);
  if (response && response.ok && response.type === 'basic') {
    cache.put(request, response.clone());
  }
  return response;
}

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') {
    return;
  }
  const url = new URL(request.url);
  if (url.origin !== self.location.origin) {
    return;
  }
  // A phpMyAdmin, az SSO belépő és az ACME kihívások érintetlenül mennek a hálózatra.
  if (url.pathname === '/pma-sso' || url.pathname.startsWith('/phpmyadmin') || url.pathname.startsWith('/.well-known/')) {
    return;
  }

  if (request.mode === 'navigate') {
    event.respondWith(handleNavigation(request));
    return;
  }

  if (isStaticAsset(url)) {
    event.respondWith(handleStatic(request));
  }
});
