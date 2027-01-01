import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import Notification from 'flarum/common/models/Notification';
import NotificationListState from 'flarum/forum/states/NotificationListState';
import messageServiceWorker from './messageServiceWorker';

const MIN_INTERVAL = 30_000;

let lastRequest = -Infinity;

/**
 * Have the service worker remove this device's push notifications that were read on the forum.
 */
export function requestRemoval(): void {
  // In the background, wait until it is brought to the front, and then don't wait any longer.
  if (document.visibilityState !== 'visible') {
    lastRequest = -Infinity;
    return;
  }

  if (!app.session?.user) return;

  lastRequest = Date.now();
  messageServiceWorker('fof-pwa.removeReadNotifications');
}

/**
 * While the forum is closed, only the next push can remove them, and it only lists the latest:
 * browsers don't allow a push that shows nothing, and asking the forum when one arrives would make the user look online.
 * So also do it when the forum comes to the front, and when notifications are read in it.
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
