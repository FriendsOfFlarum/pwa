declare const self: ServiceWorkerGlobalScope;

/**
 * Remove the notifications on this device that were read on the forum.
 * Without an answer from the forum, all of them stay.
 *
 * Only call this while the forum is open: the request makes the user look online.
 *
 * @returns whether any was removed
 */
export async function removeReadNotifications(): Promise<boolean> {
  try {
    const shown = (await self.registration.getNotifications()).filter(({ data }) => data?.notification && data.readUrl && data.sentAt);

    if (!shown.length) return false;

    const url = new URL(shown[0].data.readUrl);
    new Set<string>(shown.map(({ data }) => data.notification)).forEach((key) => url.searchParams.append('keys[]', key));

    const response = await fetch(url, {
      cache: 'no-store',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      signal: AbortSignal.timeout(10_000),
    });

    if (!response.ok) return false;

    const { read } = (await response.json()) as { read: Record<string, number> };
    // One read before the push was sent is an earlier one about the same subject.
    const done = shown.filter(({ data }) => read[data.notification] >= data.sentAt);

    done.forEach((notification) => notification.close());

    return done.length > 0;
  } catch {
    return false;
  }
}
