import app from 'flarum/forum/app';
import addPushNotifications from './push/addPushNotifications';
import showOptInAlert from './push/showOptInAlert';
import clearAppBadge from './push/clearAppBadge';
import { getServiceWorkerRegistration, pushConfigured, supportsWebPush } from './push/utils';
import { syncPushSubscription } from './push/subscription';
import { usingAppleWebview } from './native/appleWebView';
import loadOptional from './helpers/loadOptional';

export { default as extend } from './extend';

app.initializers.add('fof-pwa', () => {
  addPushNotifications();
  clearAppBadge();

  app.beforeMount(() => {
    if ('share' in navigator && app.forum.attribute<boolean>('fofPwaShareButtons')) {
      loadOptional(() => import('./share/addShareControls'));
    }

    if (usingAppleWebview()) {
      loadOptional(() => import('./native/addFirebasePushNotifications'));
    }

    // Core runs beforeMount callbacks synchronously, so a throw here (e.g. blocked storage) would stop the forum mounting.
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
