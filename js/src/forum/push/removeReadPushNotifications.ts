import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import Notification from 'flarum/common/models/Notification';
import NotificationListState from 'flarum/forum/states/NotificationListState';
import { getServiceWorkerRegistration, supportsWebPush } from './utils';

const MIN_INTERVAL = 30_000;

let lastRequest = -Infinity;

/**
 * Have the service worker remove this device's push notifications that were read on the forum.
 */
export function requestRemoval(): void {
  // In the background, wait until it is brought to the front.
  if (document.visibilityState !== 'visible') return;

  if (!app.session?.user || !supportsWebPush() || window.Notification.permission !== 'granted') return;

  lastRequest = Date.now();

  // Deferred so that reading navigator.serviceWorker, which can throw, rejects into the catch below.
  void Promise.resolve()
    .then(getServiceWorkerRegistration)
    .then((registration) => registration?.active?.postMessage({ type: 'fof-pwa.removeReadNotifications' }))
    .catch(() => {});
}

/**
 * Nothing can remove them while the forum is closed: browsers don't allow a push that shows nothing,
 * and asking the forum when another one arrives would make the user look online.
 * So do it when the forum comes to the front, and when notifications are read in it.
 */
export default function removeReadPushNotifications(): void {
  const afterwards = (request: unknown) => {
    if (request instanceof Promise) request.then(requestRemoval, () => {});
  };

  extend(Notification.prototype, 'save', afterwards);
  extend(NotificationListState.prototype, 'markAllAsRead', afterwards);

  app.beforeMount(requestRemoval);

  document.addEventListener('visibilitychange', () => {
    // Don't ask again on every switch between tabs or apps.
    if (Date.now() - lastRequest >= MIN_INTERVAL) requestRemoval();
  });
}
