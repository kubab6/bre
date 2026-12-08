// Service Worker für die Home-Bildschirm-App.
// Bewusst minimal: Es wird nichts zwischengespeichert außer der Offline-Seite.
// Alle Seiten, Daten, JS und CSS kommen immer direkt vom Server. Nur wenn eine
// Seite gar nicht geladen werden kann (kein Netz, Server nicht erreichbar),
// erscheint statt einer leeren Seite die Offline-Seite mit „Erneut versuchen“.
const CACHE = 'offline-v1';
const OFFLINE_URL = '/offline.html';

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE)
            .then((c) => c.add(new Request(OFFLINE_URL, { cache: 'reload' })))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const req = event.request;
    // Nur Seitenaufrufe per GET; Formulare (POST), API-Aufrufe, PDFs usw. laufen unverändert.
    if (req.mode !== 'navigate' || req.method !== 'GET') return;
    event.respondWith(
        fetch(req).catch(() => caches.match(OFFLINE_URL).then((r) => r || Response.error()))
    );
});

// Push-Erinnerungen aus dem Planer. Jede Nachricht muss sichtbar angezeigt
// werden (iOS beendet sonst das Abo).
self.addEventListener('push', (event) => {
    let d = {};
    try {
        d = event.data ? event.data.json() : {};
    } catch (_) {
        d = { body: event.data ? event.data.text() : '' };
    }
    event.waitUntil(self.registration.showNotification(d.title || 'Zeiterfassung', {
        body: d.body || '',
        tag: d.tag || undefined,
        icon: '/favicon/apple-touch-icon.png',
        data: { url: d.url || '/planner.php' },
    }));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = new URL((event.notification.data && event.notification.data.url) || '/planner.php', self.location.origin).href;
    event.waitUntil((async () => {
        const list = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        for (const c of list) {
            try {
                await c.focus();
                if ('navigate' in c) await c.navigate(url);
                return;
            } catch (_) { /* nächstes Fenster oder neues öffnen */ }
        }
        await self.clients.openWindow(url);
    })());
});
