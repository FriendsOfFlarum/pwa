declare const self: ServiceWorkerGlobalScope;

// The forum answers for up to 100 at a time.
const BATCH = 50;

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
    const shown = (await self.registration.getNotifications()).filter(({ data }) => data?.notification && data.readUrl && data.raisedAt);

    if (!shown.length) return false;

    const keys = [...new Set<string>(shown.map(({ data }) => data.notification))];
    const batches = Array.from({ length: Math.ceil(keys.length / BATCH) }, (_, i) => keys.slice(i * BATCH, (i + 1) * BATCH));
    const read: Record<string, number> = Object.assign({}, ...(await Promise.all(batches.map((batch) => fetchRead(shown[0].data.readUrl, batch)))));

    // One read before the push was raised is an earlier one about the same subject.
    const done = shown.filter(({ data }) => read[data.notification] >= data.raisedAt);

    done.forEach((notification) => notification.close());

    return done.length > 0;
  } catch {
    return false;
  }
}

async function fetchRead(readUrl: string, keys: string[]): Promise<Record<string, number>> {
  const url = new URL(readUrl);
  keys.forEach((key) => url.searchParams.append('keys[]', key));

  const response = await fetch(url, {
    cache: 'no-store',
    credentials: 'same-origin',
    headers: { Accept: 'application/json' },
    signal: AbortSignal.timeout(10_000),
  });

  if (!response.ok) throw new Error(`The forum answered ${response.status}`);

  return ((await response.json()) as { read: Record<string, number> }).read;
}
