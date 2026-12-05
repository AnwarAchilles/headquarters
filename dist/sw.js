/*
 * Headquarters as an app (PWA): this service worker makes HQ installable and shows its notifications.
 * No cache: the dashboard is always live (it runs on this machine); offline, a page says so.
 */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));

// pages go to the network; when it is down, a short page instead of the browser's error
self.addEventListener('fetch', (e) => {
  if (e.request.mode !== 'navigate') return;
  e.respondWith(fetch(e.request).catch(() => new Response(
    '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Headquarters</title>'
    + '<body style="margin:0;display:grid;place-items:center;height:100vh;background:#050607;color:#e8e8e8;font:15px Inter,system-ui,sans-serif">'
    + '<p>Headquarters is not running. Start it (<code>php cast start</code>), then reload.</p>',
    { headers: { 'Content-Type': 'text/html; charset=utf-8' } })));
});

// a click on a notification brings HQ forward (or opens it)
self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const url = (e.notification.data && e.notification.data.url) || '/';
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
    const open = list.find((c) => new URL(c.url).origin === self.location.origin);
    if (open) return open.focus().then((c) => c && c.navigate ? c.navigate(url) : c);
    return self.clients.openWindow(url);
  }));
});
