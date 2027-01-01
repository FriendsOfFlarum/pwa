declare const self: ServiceWorkerGlobalScope;

// The forum answers for up to 100 at a time.
const BATCH = 50;

interface Read {
  readAt: number;
  unread: boolean;
}

/**
 * The forum notification may have been read while its push was still waiting to be sent, but so may
 * an earlier one about the same subject. Then an unread one says that the push is about that one.
 * The times are in seconds, so a read in the same one as the push may also have come first.
 */
const isDone = ({ raisedAt, sentAt }: { raisedAt: number; sentAt: number }, read?: Read): boolean =>
  !!read && (read.readAt > sentAt || (read.readAt >= raisedAt && !read.unread));

/**
 * Whether a push says that this notification was read after it was sent.
 *
 * @param read when each was read, in seconds, by the signature that ends the notification key
 */
export const isRead = ({ data }: Notification, read: Record<string, number> = {}): boolean =>
  read[data?.notification?.split('-').pop()] > data?.sentAt;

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
    const shown = (await self.registration.getNotifications()).filter(
      ({ data }) => data?.notification && data.readUrl && data.raisedAt && data.sentAt
    );

    if (!shown.length) return false;

    const keys = [...new Set<string>(shown.map(({ data }) => data.notification))];
    const batches = Array.from({ length: Math.ceil(keys.length / BATCH) }, (_, i) => keys.slice(i * BATCH, (i + 1) * BATCH));
    const read: Record<string, Read> = Object.assign({}, ...(await Promise.all(batches.map((batch) => fetchRead(shown[0].data.readUrl, batch)))));

    const done = shown.filter(({ data }) => isDone(data, read[data.notification]));

    done.forEach((notification) => notification.close());

    return done.length > 0;
  } catch {
    return false;
  }
}

async function fetchRead(readUrl: string, keys: string[]): Promise<Record<string, Read>> {
  const url = new URL(readUrl);
  keys.forEach((key) => url.searchParams.append('keys[]', key));

  const response = await fetch(url, {
    cache: 'no-store',
    credentials: 'same-origin',
    headers: { Accept: 'application/json' },
    signal: AbortSignal.timeout(10_000),
  });

  if (!response.ok) throw new Error(`The forum answered ${response.status}`);

  return ((await response.json()) as { read: Record<string, Read> }).read;
}
