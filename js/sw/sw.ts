import { syncAppBadge } from './appBadge';
import { removeReadNotifications } from './removeReadNotifications';

declare const self: ServiceWorkerGlobalScope;

interface PushPayload {
  title: string;
  content?: string;
  icon?: string;
  badge?: string;
  link?: string;
  notification?: string;
  readUrl?: string;
  raisedAt?: number;
  sentAt?: number;
}

// A new worker doesn't remove the caches an earlier version filled.
self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches
      .keys()
      .then((cacheNames) =>
        Promise.all(cacheNames.filter((cacheName) => cacheName.startsWith('fof-pwa-offline')).map((cacheName) => caches.delete(cacheName)))
      )
  );
});

self.addEventListener('push', (event) => {
  if (!event.data) {
    return;
  }

  event.waitUntil(
    (async () => {
      let payload: PushPayload;

      try {
        payload = event.data!.json() as PushPayload;
      } catch (error) {
        console.error('[fof-pwa] Invalid push payload:', error);
        return;
      }

      await self.registration.showNotification(payload.title, {
        body: payload.content,
        icon: payload.icon,
        badge: payload.badge,
        data: {
          link: payload.link,
          notification: payload.notification,
          readUrl: payload.readUrl,
          raisedAt: payload.raisedAt,
          sentAt: payload.sentAt,
          // By this device's clock, as the page's times are. iOS leaves out the notification's own timestamp.
          shownAt: Date.now(),
        },
      });

      // Show the notification before updating the badge in case the update fails.
      await syncAppBadge();
    })()
  );
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();

  const link = event.notification.data?.link;

  event.waitUntil(Promise.all([typeof link === 'string' && link ? self.clients.openWindow(link) : null, syncAppBadge()]));
});

self.addEventListener('notificationclose', (event) => {
  event.waitUntil(syncAppBadge());
});

self.addEventListener('message', (event) => {
  if (event.data?.type === 'fof-pwa.removeReadNotifications') {
    // Closing them here fires no notificationclose.
    event.waitUntil(removeReadNotifications().then((removed) => (removed ? syncAppBadge() : undefined)));
  }

  if (event.data?.type === 'fof-pwa.syncAppBadge') {
    const { since, visible } = event.data;
    event.waitUntil(syncAppBadge({ openedAt: since, visible, id: (event.source as Client | null)?.id }));
  }
});
