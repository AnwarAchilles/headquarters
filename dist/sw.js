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

// Web Push (core/WebPush.php): a note to HQ, also with every HQ tab closed. A tab in front shows its own popup: no double.
self.addEventListener('push', (e) => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch (err) { d = { body: e.data ? e.data.text() : '' }; }
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
    if (d.tag !== 'hq-test' && list.some((c) => c.visibilityState === 'visible' && c.focused)) return undefined;
    return self.registration.showNotification(d.title || 'Headquarters', {
      body: d.body || '', icon: d.icon || '/assets/brand/headquarters-192.png', badge: '/assets/brand/headquarters-192.png',
      tag: d.tag || undefined, data: { url: d.url || '/' },
    });
  }));
});

// the browser renewed the subscription: tell HQ (the next note still arrives)
self.addEventListener('pushsubscriptionchange', (e) => {
  e.waitUntil(self.registration.pushManager.subscribe(e.oldSubscription ? e.oldSubscription.options : { userVisibleOnly: true })
    .then((sub) => fetch('/api/push/subscribe', { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'include',
      body: JSON.stringify({ subscription: sub.toJSON(), agent: 'renewed' }) })).catch(() => {}));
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
