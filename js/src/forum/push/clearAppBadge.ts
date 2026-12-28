import app from 'flarum/forum/app';
import messageServiceWorker from './messageServiceWorker';

interface Visit {
  /** The page of the forum that is or was on screen. */
  page: number;
  openedAt: number;
  /** When it was replaced by another page, as far as it was told. */
  leftAt?: number;
}

// Safari shows an earlier page again right after it hid the one before.
const RESTORE_TIME = 1000;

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

  const page = Math.random();
  let openedAt = 0;
  let replaced = false;

  // Safari tells the worker that a page shown again by going back is hidden, so the page says it itself.
  const sync = () => messageServiceWorker('fof-pwa.syncAppBadge', { since: openedAt, visible: document.visibilityState === 'visible' });
  const opened = (at: number) => {
    openedAt = at;
    navigator.clearAppBadge().catch(() => {});
    store({ page, openedAt });
    sync();
  };

  // The forum's address isn't known any earlier.
  app.beforeMount(() => {
    if (document.visibilityState !== 'visible') return;

    // Core runs beforeMount callbacks synchronously, so a throw in one stops the forum mounting.
    try {
      // Not performance.timeOrigin, which can be off from Date.now() after the device slept.
      const startedAt = Date.now() - performance.now();
      const { leftAt = 0 } = stored();
      opened(continued(leftAt >= startedAt) ?? startedAt);
    } catch (error) {
      console.error('[fof-pwa] Clearing the app badge failed:', error);
    }
  });

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      const now = Date.now();
      // Going back can show this page again as it was left, without loading it.
      // If this page was the last one of the forum on screen, it comes back from another site,
      // or from a page of the forum that hadn't started yet, which can't be told apart.
      const { page: last, leftAt = now } = stored();
      opened(continued(replaced && last !== page && leftAt >= now - RESTORE_TIME) ?? now);
      replaced = false;
    } else {
      // The worker keeps the badge clear while the forum is on screen, so count those that arrived meanwhile now.
      sync();
    }
  });

  // Fired before the page is hidden, if it is replaced by another one rather than left in the background.
  window.addEventListener('pagehide', () => {
    replaced = true;

    // When going back, Chrome only tells this page after the earlier one is on screen.
    if (document.visibilityState === 'visible' && stored().page === page) {
      store({ page, openedAt, leftAt: Date.now() });
    }
  });
}

/**
 * When the forum was opened, if another page of it was on screen until this one. Reloading it, say, is not opening it
 * again: the notifications that arrived before that must still be counted.
 */
function continued(wasOnScreen: boolean): number | undefined {
  const { openedAt = Infinity } = stored();

  // One to come is from before the clock was set back.
  return wasOnScreen && openedAt <= Date.now() ? openedAt : undefined;
}

// Another forum can be on the same host.
const storageKey = () => `fof-pwa.badge:${app.forum.attribute<string>('baseUrl')}`;

function stored(): Partial<Visit> {
  try {
    return JSON.parse(sessionStorage.getItem(storageKey()) ?? '{}');
  } catch {
    return {};
  }
}

function store(visit: Visit): void {
  try {
    sessionStorage.setItem(storageKey(), JSON.stringify(visit));
  } catch {
    // Blocked storage: every page counts as opening the forum.
  }
}
