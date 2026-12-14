/*
 * ZUKO Meet : service worker de l'application installée. Il garde les fichiers de
 * l'interface pour un démarrage rapide et affiche une page « Pas de connexion »
 * hors ligne. Les pages et les échanges de la réunion ne sont jamais mis en cache.
 */
const VERSION = 'v1';
const CACHE = `zukomeet-${VERSION}`;
const OFFLINE = '/hors-ligne';
const ASSETS = [
    OFFLINE,
    '/favicon.svg',
    '/css/zukomeet.css',
    '/vendor/bootstrap/bootstrap.min.css',
    '/vendor/bootstrap/bootstrap.bundle.min.js',
    '/vendor/fontawesome/css/fontawesome.min.css',
    '/vendor/fontawesome/css/solid.min.css',
    '/vendor/fontawesome/webfonts/fa-solid-900.woff2',
    '/fonts/nunito-sans-latin.woff2',
    '/icons/icon-192.png',
];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(ASSETS)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(caches.keys()
        .then((keys) => Promise.all(keys.filter((k) => k.startsWith('zukomeet-') && k !== CACHE).map((k) => caches.delete(k))))
        .then(() => self.clients.claim()));
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin || url.pathname.startsWith('/api/')) return;

    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(() => caches.match(OFFLINE)));
        return;
    }
    // Fichiers de l'interface : le réseau d'abord (versions à jour), le cache si hors ligne.
    if (/\.(css|js|woff2|png|svg)$/.test(url.pathname)) {
        event.respondWith(fetch(request).then((response) => {
            if (response.ok) {
                const copy = response.clone();
                caches.open(CACHE).then((cache) => cache.put(request, copy));
            }
            return response;
        }).catch(() => caches.match(request, { ignoreSearch: true })));
    }
});
