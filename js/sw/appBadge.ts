declare const self: ServiceWorkerGlobalScope;

let pending: Promise<void> = Promise.resolve();

/**
 * Counts the notifications shown, or clears the badge while the forum is on screen, as the page does when it is opened.
 *
 * iOS and iPadOS home screen apps need an explicit badge update.
 * Android already badges installed apps from their notifications.
 */
export function syncAppBadge(): Promise<void> {
  // Serialize recounts so an older count cannot overwrite a newer one.
  return (pending = pending.then(recount));
}

async function recount(): Promise<void> {
  if (!('setAppBadge' in self.navigator)) {
    return;
  }

  try {
    const shown = await self.registration.getNotifications();
    // Checked last, as the forum may have been opened in the meantime.
    const count = (await isForumVisible()) ? 0 : shown.length;

    await (count > 0 ? self.navigator.setAppBadge(count) : self.navigator.clearAppBadge());
  } catch {
    // Ignore badge errors so later recounts can still run.
  }
}

async function isForumVisible(): Promise<boolean> {
  // The page that installed the worker is not controlled by it yet.
  const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });

  return windows.some(({ url, visibilityState }) => url.startsWith(self.registration.scope) && visibilityState === 'visible');
}
