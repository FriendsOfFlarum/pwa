import { getServiceWorkerRegistration, supportsWebPush } from './utils';

/**
 * Ask fof/pwa's part of the service worker for something, where it can have shown push notifications.
 */
export default function messageServiceWorker(
  type: 'fof-pwa.removeReadNotifications' | 'fof-pwa.syncAppBadge',
  data: { since?: number; visible?: boolean } = {}
): void {
  if (!supportsWebPush() || window.Notification.permission !== 'granted') return;

  // Deferred so that reading navigator.serviceWorker, which can throw, rejects into the catch below.
  void Promise.resolve()
    .then(getServiceWorkerRegistration)
    .then((registration) => registration?.active?.postMessage({ ...data, type }))
    .catch(() => {});
}
