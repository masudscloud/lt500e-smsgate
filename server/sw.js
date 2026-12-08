/* SMS Gateway - service worker: makes the dashboard installable and keeps
 * its shell (styles, script, font, icons) available offline. Pages and the
 * API always come from the network, so data is never stale. */
const CACHE = 'smsgate-shell-v3';
const SHELL = [
	'offline.html',
	'assets/app.css',
	'assets/app.js',
	'assets/fonts/inter.woff2',
	'assets/fonts/hind-400.woff2',
	'assets/icons/icon.svg',
	'assets/icons/icon-192.png'
];

self.addEventListener('install', (e) => {
	e.waitUntil(caches.open(CACHE).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (e) => {
	e.waitUntil(caches.keys()
		.then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
		.then(() => self.clients.claim()));
});

self.addEventListener('fetch', (e) => {
	const req = e.request;
	if (req.method !== 'GET')
		return;
	const url = new URL(req.url);
	if (url.origin !== location.origin || url.pathname.endsWith('/api.php'))
		return;

	/* pages: network first, a friendly offline page when there is no network */
	if (req.mode === 'navigate') {
		e.respondWith(fetch(req).catch(() => caches.match('offline.html')));
		return;
	}

	/* static files: answer from the cache, refresh it in the background */
	if (url.pathname.includes('/assets/')) {
		e.respondWith(caches.open(CACHE).then((c) => c.match(req, { ignoreSearch: true }).then((hit) => {
			const net = fetch(req).then((r) => { if (r.ok) c.put(req, r.clone()); return r; }).catch(() => hit);
			return hit || net;
		})));
	}
});
