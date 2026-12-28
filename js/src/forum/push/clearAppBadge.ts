import messageServiceWorker from './messageServiceWorker';

/**
 * iOS does not fire `notificationclose` on dismissal, leaving the badge stale.
 * Clear it when the forum becomes visible, since the worker cannot detect dismissal.
 * When it is left, the worker counts those that arrived meanwhile. Earlier ones must not bring the badge back:
 * some can't be removed once read, such as those for private messages.
 * See https://github.com/FriendsOfFlarum/pwa/pull/34#issuecomment-6481424552.
 */
export default function clearAppBadge() {
  if (!('clearAppBadge' in navigator)) {
    return;
  }

  let openedAt = Date.now();

  const clear = () => {
    if (document.visibilityState === 'visible') {
      openedAt = Date.now();
      navigator.clearAppBadge().catch(() => {});
    }
  };

  clear();

  document.addEventListener('visibilitychange', () => {
    clear();

    if (document.visibilityState === 'hidden') {
      messageServiceWorker('fof-pwa.syncAppBadge', { since: openedAt });
    }
  });
}
