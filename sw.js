// Vexa Asistan service worker. Sürüm her güncellemede değişir, eski önbellek silinir.
const VERSION = '1.3.2';
const CACHE = 'vexa-' + VERSION;
const SHELL = [
  'assets/app.css?v=' + VERSION,
  'assets/app.js?v=' + VERSION,
  'assets/icons/logo.svg',
  'assets/icons/icon-192.png',
  'assets/icons/apple-touch-icon.png',
  'manifest.webmanifest',
];

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(CACHE).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k.startsWith('vexa-') && k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (e) => {
  const req = e.request;
  const url = new URL(req.url);
  if (req.method !== 'GET' || url.origin !== location.origin) return;
  // API ve sayfa her zaman ağdan gelir (veriler ve giriş durumu güncel kalsın).
  if (url.searchParams.has('api') || req.mode === 'navigate') {
    if (req.mode === 'navigate') {
      e.respondWith(fetch(req).catch(() => new Response(
        '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' +
        '<body style="background:#0f1115;color:#eef0f4;font-family:sans-serif;display:grid;place-items:center;height:100vh;margin:0;text-align:center">' +
        '<div><h2>İnternet yok</h2><p>Vexa çalışmak için bağlantıya ihtiyaç duyuyor.</p><button onclick="location.reload()" style="padding:10px 18px;border-radius:10px;border:0">Tekrar dene</button></div>',
        { headers: { 'Content-Type': 'text/html; charset=utf-8' } }
      )));
    }
    return;
  }
  // Statik dosyalar: önce önbellek.
  e.respondWith(caches.match(req).then((hit) => hit || fetch(req)));
});

// ---------- Bildirimler ----------
self.addEventListener('push', (e) => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch { d = { body: e.data ? e.data.text() : '' }; }
  e.waitUntil(self.registration.showNotification(d.title || 'Vexa', {
    body: d.body || '',
    icon: 'assets/icons/icon-192.png',
    badge: 'assets/icons/favicon-32.png',
    tag: d.tag || 'vexa',
    data: { url: d.url || './' },
  }));
});

self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const target = new URL((e.notification.data && e.notification.data.url) || './', self.registration.scope).href;
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
    for (const c of list) {
      if (c.url.startsWith(self.registration.scope) && 'focus' in c) {
        c.navigate(target).catch(() => {});
        return c.focus();
      }
    }
    return self.clients.openWindow(target);
  }));
});
