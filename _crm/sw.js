// Notifications only. No page caching, so the app is always the newest version.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', e => e.waitUntil(self.clients.claim()));
self.addEventListener('push', e => e.waitUntil((async () => {
  let list = [];
  try {
    const s = await self.registration.pushManager.getSubscription();
    const r = await fetch('api.php?a=push_next', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-Mula': '1' }, body: JSON.stringify({ endpoint: s ? s.endpoint : '' }) });
    if (r.ok) list = (await r.json()).list || [];
  } catch (x) {}
  if (!list.length) list = [{ title: 'מולה דיגיטל', body: 'יש עדכון חדש במערכת', url: './', tag: 'generic' }];
  for (const n of list) await self.registration.showNotification(n.title, { body: n.body, tag: n.tag, icon: 'icon.php?s=192', badge: 'icon.php?s=badge', dir: 'rtl', lang: 'he', data: { url: n.url } });
})()));
self.addEventListener('notificationclick', e => {
  e.notification.close();
  const url = new URL((e.notification.data && e.notification.data.url) || './', self.registration.scope);
  if (url.origin !== self.location.origin) return;
  e.waitUntil((async () => {
    const all = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const c = all.find(w => { const p = new URL(w.url).pathname; return p === '/' || p === '/index.html'; });
    if (c && url.pathname === '/') { await c.focus(); c.postMessage({ go: url.hash.slice(1) }); return; }
    await self.clients.openWindow(url.href);
  })());
});

// "Share" from WhatsApp or any other app: keep the text for a moment, then open the system with it.
self.addEventListener('fetch', e => {
  if (e.request.method !== 'POST' || new URL(e.request.url).pathname !== '/share') return;
  e.respondWith((async () => {
    try {
      const f = await e.request.formData(), t = ['title', 'text', 'url'].map(k => String(f.get(k) || '').trim()).filter((x, i, a) => x && a.indexOf(x) === i).join('\n').slice(0, 4000);
      await (await caches.open('mula-share')).put('/shared-text', new Response(t));
    } catch (x) {}
    return Response.redirect('/?shared=1', 303);
  })());
});
