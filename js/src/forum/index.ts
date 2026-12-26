import app from 'flarum/forum/app';
import addPushNotifications from './push/addPushNotifications';
import showOptInAlert from './push/showOptInAlert';
import clearAppBadge from './push/clearAppBadge';
import markOpenedNotificationAsRead from './push/markOpenedNotificationAsRead';
import removeReadPushNotifications from './push/removeReadPushNotifications';
import { getServiceWorkerRegistration, pushConfigured, supportsWebPush } from './push/utils';
import { syncPushSubscription } from './push/subscription';
import { usingAppleWebview } from './native/appleWebView';
import loadOptional from './helpers/loadOptional';

export { default as extend } from './extend';

app.initializers.add('fof-pwa', () => {
  addPushNotifications();
  clearAppBadge();
  removeReadPushNotifications();

  app.beforeMount(() => {
    // Core runs beforeMount callbacks synchronously, so a throw in one stops the forum mounting.
    try {
      markOpenedNotificationAsRead();
    } catch (error) {
      console.error('[fof-pwa] Marking the opened notification as read failed:', error);
    }

    if ('share' in navigator && app.forum.attribute<boolean>('fofPwaShareButtons')) {
      loadOptional(() => import('./share/addShareControls'));
    }

    if (usingAppleWebview()) {
      loadOptional(() => import('./native/addFirebasePushNotifications'));
    }

    // The same goes for this one, e.g. with blocked storage.
    try {
      showOptInAlert();
    } catch (error) {
      console.error('[fof-pwa] Push opt-in alert failed:', error);
    }

    // Deferred so that reading navigator.serviceWorker, which can throw, rejects into the catch below.
    void Promise.resolve()
      .then(getServiceWorkerRegistration)
      .then((registration) => {
        if (!registration || !supportsWebPush() || !pushConfigured() || Notification.permission !== 'granted') {
          return;
        }

        return syncPushSubscription(registration);
      })
      .catch((error) => {
        console.error('[fof-pwa] SW initialization failed:', error);
      });
  });
});
