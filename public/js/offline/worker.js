/*
 * Opens the offline screen when a register page cannot load. It never keeps normal pages, so nobody sees old ones.
 * The server names the version in this file's address; a new version fetches all files again.
 */
'use strict';

const VERSION = new URL(self.location.href).searchParams.get('v');
const CACHE_PREFIX = 'cloudpos-offline-';
const CACHE = CACHE_PREFIX + VERSION;
const ROOT = new URL(self.registration.scope).pathname;
const FILES = ['screen.html', 'screen.css', 'money.js', 'receipt.js', 'store.js', 'screen.js'].map((name) => ROOT + 'js/offline/' + name);
const PAGE = FILES[0];
// Answers of a proxy that cannot reach the register. Anything the register says itself is shown as it is.
const DOWN = [502, 503, 504, 520, 521, 522, 523, 524, 530];
const PATIENCE = 12000;

self.addEventListener('install', (event) => {
    const requests = FILES.map((file) => new Request(file + '?v=' + VERSION, {cache: 'reload'}));
    event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(requests)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(caches.keys()
        .then((names) => Promise.all(names.filter((name) => name.startsWith(CACHE_PREFIX) && name !== CACHE).map((name) => caches.delete(name))))
        .then(() => self.clients.claim()));
});

function isRegisterPage(path) {
    return /^(index\.php\/?)?($|(sales|home|login)(\/|$))/.test(path.slice(ROOT.length));
}

async function kept(file) {
    return (await caches.open(CACHE)).match(file, {ignoreSearch: true});
}

async function offlinePage() {
    const page = await kept(PAGE);
    if (!page) {
        return Response.error();
    }
    // The page can open under any address, so its files are looked up from the root of the shop.
    const html = (await page.text()).replace('<base href="/">', '<base href="' + ROOT + '">');
    return new Response(html, {headers: {'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store'}});
}

async function openPage(request) {
    const answer = fetch(request).then((response) => (DOWN.includes(response.status) ? offlinePage() : response), offlinePage);
    // A page that is only read may be given up on. A form may be saving a sale, so its answer is always awaited.
    if (request.method !== 'GET') {
        return answer;
    }
    let timer;
    const tooSlow = new Promise((resolve) => {
        timer = setTimeout(() => resolve(offlinePage()), PATIENCE);
    });
    return Promise.race([answer, tooSlow]).finally(() => clearTimeout(timer));
}

self.addEventListener('fetch', (event) => {
    const url = new URL(event.request.url);
    if (url.origin !== self.location.origin) {
        return;
    }
    if (event.request.mode === 'navigate') {
        if (isRegisterPage(url.pathname)) {
            event.respondWith(openPage(event.request));
        }
    } else if (FILES.includes(url.pathname) && url.search === '') {
        event.respondWith(kept(url.pathname).then((file) => file ?? fetch(event.request)));
    }
});
