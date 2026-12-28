declare const self: ServiceWorkerGlobalScope;

const CACHE_NAME = 'fof-pwa-badge';

let pending: Promise<void> = Promise.resolve();

/**
 * Counts the notifications shown since the forum was last opened, or clears the badge while it is on screen,
 * as the page does when it is opened.
 *
 * Earlier ones must not bring the badge back: some can't be removed once read, such as those for private messages.
 *
 * iOS and iPadOS home screen apps need an explicit badge update.
 * Android already badges installed apps from their notifications.
 *
 * @param openedAt when the forum was opened, in milliseconds, if a page says so
 */
export function syncAppBadge(openedAt?: number): Promise<void> {
  // Serialize recounts so an older count cannot overwrite a newer one.
  return (pending = pending.then(() => recount(openedAt)));
}

async function recount(openedAt?: number): Promise<void> {
  if (!('setAppBadge' in self.navigator)) {
    return;
  }

  try {
    const since = await lastOpenedAt(openedAt);
    // Those shown by an earlier version have no time.
    const shown = (await self.registration.getNotifications()).filter(({ data }) => (data?.shownAt ?? 0) >= since);
    // Checked last, as the forum may have been opened in the meantime.
    const count = (await isForumVisible()) ? 0 : shown.length;

    await (count > 0 ? self.navigator.setAppBadge(count) : self.navigator.clearAppBadge());
  } catch {
    // Ignore badge errors so later recounts can still run.
  }
}

/**
 * When the forum was last opened. Kept in a cache, as the browser stops the worker between events.
 */
async function lastOpenedAt(openedAt = 0): Promise<number> {
  // Another forum can be on the same host.
  const { scope } = self.registration;

  try {
    const stored = Number(await (await caches.match(scope, { cacheName: CACHE_NAME }))?.text()) || 0;

    // With several windows, one opened earlier can be left last. A time to come is from before the clock was set back.
    if (stored >= openedAt && stored <= Date.now()) return stored;

    if (openedAt) await (await caches.open(CACHE_NAME)).put(scope, new Response(String(openedAt)));
  } catch {
    // Without storage, only the recounts that a page asks for know the time.
  }

  return openedAt;
}

async function isForumVisible(): Promise<boolean> {
  // The page that installed the worker is not controlled by it yet.
  const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });

  return windows.some(({ url, visibilityState }) => url.startsWith(self.registration.scope) && visibilityState === 'visible');
}
