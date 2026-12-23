// Alter Service Worker des Museums (bis 2026). Die App benutzt nur noch /sammlung/sw.js.
// Diese Fassung bleibt liegen, damit sich der Service Worker auf Geräten, die ihn noch haben, selbst abmeldet.
self.addEventListener("install", () => self.skipWaiting());

self.addEventListener("activate", (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k.startsWith("museum-pwa-")).map((k) => caches.delete(k))))
      .then(() => self.registration.unregister())
  );
});
