import messageServiceWorker from './messageServiceWorker';

const STORAGE_KEY = 'fof-pwa.badge';

/**
 * iOS does not fire `notificationclose` on dismissal, leaving the badge stale.
 * Clear it when the forum becomes visible, since the worker cannot detect dismissal.
 * The worker is told when that was, as it only counts the notifications shown since.
 * See https://github.com/FriendsOfFlarum/pwa/pull/34#issuecomment-6481424552.
 */
export default function clearAppBadge() {
  if (!('clearAppBadge' in navigator)) {
    return;
  }

  let openedAt = 0;

  const opened = (at: number) => {
    openedAt = at;
    navigator.clearAppBadge().catch(() => {});
    sync();
  };
  const sync = () => messageServiceWorker('fof-pwa.syncAppBadge', { since: openedAt });

  if (document.visibilityState === 'visible') opened(loadedAt());

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      opened(Date.now());
    } else {
      // It doesn't count those that arrive while the forum is on screen.
      sync();
    }
  });

  // Fired before the page is hidden, if it is replaced by another one rather than left in the background.
  window.addEventListener('pagehide', () => {
    if (document.visibilityState !== 'visible') return;

    try {
      sessionStorage.setItem(STORAGE_KEY, JSON.stringify({ openedAt, leftAt: Date.now() }));
    } catch {
      // Blocked storage: the next page counts as opening the forum.
    }
  });
}

/**
 * When the forum was opened, for a page that loads on screen. Reloading it, say, is not opening it again:
 * the notifications that arrived before that must still be counted.
 */
function loadedAt(): number {
  // Not performance.timeOrigin, which can be off from Date.now() after the device slept.
  const startedAt = Date.now() - performance.now();

  try {
    const previous = JSON.parse(sessionStorage.getItem(STORAGE_KEY) ?? '{}');

    // A page stays on screen until the next one has started to arrive. Not so if another site was visited in between.
    if (previous.openedAt && previous.leftAt >= startedAt) return previous.openedAt;
  } catch {
    // Blocked storage.
  }

  return startedAt;
}
