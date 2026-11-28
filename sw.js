/* FARE PAY service worker v5 - background Web Push for paid transactions & chargebacks. */
self.addEventListener('install', function (e) { self.skipWaiting(); });
self.addEventListener('activate', function (e) { e.waitUntil(self.clients.claim()); });

var KIND = {
  sale:       { title: '\u2705 PAID TRANSACTION',   body: 'A new payment was received.',      vibrate: [120, 60, 120] },
  chargeback: { title: '\u26A0\uFE0F CHARGEBACK',   body: 'A chargeback was opened.',          vibrate: [250, 100, 250, 100, 250] },
  reminder:   { title: '\u23F0 CHARGEBACK DEADLINE', body: 'A chargeback needs your response.', vibrate: [200, 80, 200] },
  test:       { title: '\uD83D\uDD14 Alerts are ON', body: 'Notifications are working on this phone.', vibrate: [120] },
  info:       { title: 'New update', body: 'You have a new update.', vibrate: [120] }
};

/* Server VAPID key, passed on registration as /sw.js?k=... so the worker can
 * re-subscribe on its own when the push service rotates the subscription. */
function serverKey() {
  try {
    var k = new URL(self.location.href).searchParams.get('k') || '';
    if (!k) { return null; }
    var p = '='.repeat((4 - k.length % 4) % 4);
    var s = (k + p).replace(/-/g, '+').replace(/_/g, '/');
    var r = atob(s), o = new Uint8Array(r.length);
    for (var i = 0; i < r.length; i++) { o[i] = r.charCodeAt(i); }
    return o;
  } catch (e) { return null; }
}

self.addEventListener('push', function (event) {
  var data = {};
  try { data = event.data ? event.data.json() : {}; } catch (e) { data = {}; }
  var k = KIND[data.kind] || KIND.info;
  var title = data.title || k.title;
  var body = data.body || k.body;
  var url = data.url || '/admin';
  var tag = data.tag || ('farepay-' + Date.now());
  event.waitUntil(self.registration.showNotification(title, {
    body: body,
    icon: '/assets/farepay-icon-192.png?v=3',
    badge: '/assets/farepay-icon-192.png?v=3',
    tag: tag,
    renotify: true,
    requireInteraction: data.kind === 'chargeback' || data.kind === 'reminder' || data.kind === 'sale',
    vibrate: k.vibrate,
    timestamp: Date.now(),
    data: { url: url, kind: data.kind || 'info' }
  }));
});

/* The push service expired/rotated this device's subscription: get a new one and
 * tell the server, so alerts keep arriving without the user opening the site. */
self.addEventListener('pushsubscriptionchange', function (event) {
  var key = (event.oldSubscription && event.oldSubscription.options && event.oldSubscription.options.applicationServerKey) || serverKey();
  if (!key) { return; }
  event.waitUntil(
    self.registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key }).then(function (s) {
      return fetch('/admin/push/subscribe', {
        method: 'POST', credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ subscription: s.toJSON(), ua: navigator.userAgent, standalone: false })
      });
    }).catch(function () {})
  );
});

self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  var url = (event.notification.data && event.notification.data.url) || '/admin';
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
      for (var i = 0; i < list.length; i++) {
        if (list[i].url.indexOf(url) >= 0 && 'focus' in list[i]) { return list[i].focus(); }
      }
      if (self.clients.openWindow) { return self.clients.openWindow(url); }
    })
  );
});
