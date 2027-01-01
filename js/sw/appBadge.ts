import { isRead } from './removeReadNotifications';

declare const self: ServiceWorkerGlobalScope;

const CACHE_NAME = 'fof-pwa-badge';

interface Page {
  /** The id of its client. */
  id?: string;
  /** When the forum was opened, in milliseconds. */
  openedAt?: number;
  /** Whether it is on screen. */
  visible?: boolean;
}

let pending: Promise<void> = Promise.resolve();
let known = 0;
/** The pages on screen that the browser reports as hidden, as Safari does with one shown again by going back. */
const misreported = new Set<string>();

/**
 * Counts the notifications shown since the forum was last opened, or clears the badge while it is on screen,
 * as the page does when it is opened.
 *
 * Earlier ones must not bring the badge back: some can't be removed once read, such as those for private messages.
 *
 * iOS and iPadOS home screen apps need an explicit badge update.
 * Android already badges installed apps from their notifications.
 *
 * @param page what a page of the forum says about itself, if it asks for this
 * @param read what a push says was read. iOS may still show those after they are closed
 */
export function syncAppBadge(page?: Page, read?: Record<string, number>): Promise<void> {
  // Serialize recounts so an older count cannot overwrite a newer one.
  return (pending = pending.then(() => recount(page, read)));
}

async function recount(page?: Page, read?: Record<string, number>): Promise<void> {
  if (!('setAppBadge' in self.navigator)) {
    return;
  }

  if (page?.id) {
    if (page.visible) misreported.add(page.id);
    else misreported.delete(page.id);
  }

  try {
    const since = await lastOpenedAt(page?.openedAt);
    const shown = (await self.registration.getNotifications()).filter(
      (notification) => (!since || isSince(since, notification.data?.shownAt)) && !isRead(notification, read)
    );
    // Checked last, as the forum may have been opened in the meantime.
    const count = (await isForumVisible(page)) ? 0 : shown.length;

    await (count > 0 ? self.navigator.setAppBadge(count) : self.navigator.clearAppBadge());
  } catch {
    // Ignore badge errors so later recounts can still run.
  }
}

/**
 * Those shown by an earlier version have no time, and one to come is from before the clock was set back.
 */
const isSince = (since: number, shownAt = 0): boolean => shownAt >= since && shownAt <= Date.now();

/**
 * When the forum was last opened, or 0 if that isn't known. Kept in a cache, as the browser stops the worker between events.
 */
async function lastOpenedAt(openedAt = 0): Promise<number> {
  // Another forum can be on the same host. Not the address of a page, which other code could look up in all caches.
  const key = `${self.registration.scope}/fof-pwa-badge`;
  let saved = 0;

  try {
    saved = Number(await (await caches.match(key, { cacheName: CACHE_NAME }))?.text()) || 0;
  } catch {
    // Without storage, it is known until the worker is stopped.
  }

  // Opening another window counts as opening the forum, and one opened earlier can be left last.
  // A time to come is from before the clock was set back, and must not apply again once the clock gets there.
  known = Math.max(0, ...[known, saved, openedAt].filter((time) => time <= Date.now()));

  // Also if it couldn't be saved before.
  if (known !== saved) {
    try {
      await (await caches.open(CACHE_NAME)).put(key, new Response(String(known)));
    } catch {
      // As above.
    }
  }

  return known;
}

async function isForumVisible(page?: Page): Promise<boolean> {
  // The page that installed the worker is not controlled by it yet.
  const windows = (await self.clients.matchAll({ type: 'window', includeUncontrolled: true })).filter(({ url }) =>
    url.startsWith(self.registration.scope)
  );

  // The browser is right about these, and will be when they are left.
  windows.filter(({ visibilityState }) => visibilityState === 'visible').forEach(({ id }) => misreported.delete(id));

  return !!page?.visible || windows.some(({ id, visibilityState }) => visibilityState === 'visible' || misreported.has(id));
}
