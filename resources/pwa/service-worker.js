// The build supplies SHELL and RELEASE from the exact public bytes.
const prefix = 'dawatrack-locked-';
const cacheName = prefix + RELEASE;
const lockedPage = '/assets/pwa/locked.html';

self.addEventListener('install', event => {
    // One batch. Redirects, changed bytes and missing assets abort the install.
    event.waitUntil(caches.open(cacheName).then(cache => cache.addAll(
        Object.entries(SHELL).map(([url, integrity]) => new Request(url, {
            credentials: 'omit', redirect: 'error', cache: 'no-store', integrity,
        }))
    )));
});

// Let the browser wait for old tabs to close. Never force a reload.
self.addEventListener('activate', event => {
    event.waitUntil(caches.keys().then(keys => Promise.all(
        keys.filter(key => key.startsWith(prefix) && key !== cacheName)
            .map(key => caches.delete(key))
    )));
});

async function lockedResponse() {
    const cache = await caches.open(cacheName);
    const page = await cache.match(lockedPage);
    if (!page) return new Response('Connect to the internet to open your shop.', {
        status: 503, headers: { 'Content-Type': 'text/plain; charset=utf-8' },
    });
    return new Response(page.body, { headers: {
        'Content-Type': 'text/html; charset=utf-8',
        'Cache-Control': 'no-store',
        'Content-Security-Policy': "default-src 'none'; script-src 'self'; connect-src 'self'; style-src 'self'; img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
        'X-Content-Type-Options': 'nosniff',
    } });
}

self.addEventListener('fetch', event => {
    const request = event.request;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin || url.search) return;
    if (request.mode === 'navigate' && url.pathname === '/') {
        event.respondWith(fetch(request).catch(lockedResponse));
    } else if (Object.hasOwn(SHELL, url.pathname) && url.pathname !== lockedPage) {
        event.respondWith(caches.open(cacheName).then(cache =>
            cache.match(request).then(hit => hit || fetch(request))));
    }
});
