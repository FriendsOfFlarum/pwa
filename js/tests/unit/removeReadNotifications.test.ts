import { jest, beforeAll, beforeEach, test, expect } from '@jest/globals';

const READ_URL = 'https://forum.test/api/pwa/notifications/read';
const calls: string[] = [];
let shown: { data?: Record<string, unknown>; close: () => void }[] = [];
const RAISED_AT = 1_800_000_000;
let read: Record<string, number> = {};

const request = jest.fn(async (_url: URL, _options: RequestInit) => ({ ok: true, json: async () => ({ read }) }) as Response);

const show = (data?: Record<string, unknown>) => {
  const notification = { data, close: () => void (shown = shown.filter((n) => n !== notification)) };
  shown.push(notification);
  return notification;
};
const pushed = (notification?: string, raisedAt = RAISED_AT) => show({ notification, readUrl: READ_URL, raisedAt });

Object.assign(navigator, {
  setAppBadge: async (n: number) => void calls.push(`set ${n}`),
  clearAppBadge: async () => void calls.push('clear'),
});
Object.assign(globalThis, { fetch: request });
Object.assign(AbortSignal, { timeout: () => new AbortController().signal });
let visibility = 'visible';
Object.assign(self, {
  clients: { matchAll: async () => [{ url: 'https://forum.test/d/1', visibilityState: visibility }] },
  registration: {
    scope: 'https://forum.test/',
    showNotification: async (_title: string, { data }: NotificationOptions) => void show(data),
    getNotifications: async () => [...shown],
  },
});

async function dispatch(type: string, props: object) {
  const waits: Promise<unknown>[] = [];
  self.dispatchEvent(Object.assign(new Event(type), props, { waitUntil: (p: Promise<unknown>) => waits.push(p) }));
  await Promise.all(waits);
}
const forumAsks = () => dispatch('message', { data: { type: 'fof-pwa.removeReadNotifications' } });

beforeAll(async () => {
  await import('../../sw/sw');
});

beforeEach(() => {
  calls.length = 0;
  shown = [];
  read = {};
  visibility = 'visible';
  request.mockClear();
});

test('the forum has the ones read on it removed, and the rest stay', async () => {
  pushed('postLiked-1');
  pushed('postLiked-1');
  const unread = pushed('postMentioned-2');
  const withoutKey = pushed();
  const beforeTheUpdate = show();
  read = { 'postLiked-1': RAISED_AT + 60 };

  await forumAsks();

  expect(shown).toEqual([unread, withoutKey, beforeTheUpdate]);
  const [url, options] = request.mock.calls[0];
  expect(url.searchParams.getAll('keys[]')).toEqual(['postLiked-1', 'postMentioned-2']);
  expect(options).toMatchObject({ credentials: 'same-origin', cache: 'no-store' });
  // The page cleared the badge when it was opened, and it stays so.
  expect(calls).toEqual(['clear']);
});

test('a push that arrives during the request keeps its badge if the forum was left', async () => {
  pushed('postLiked-1');
  read = { 'postLiked-1': RAISED_AT + 60 };
  request.mockImplementationOnce(async () => {
    visibility = 'hidden';
    await dispatch('push', { data: { json: () => ({ title: 'new' }) } });
    return { ok: true, json: async () => ({ read }) } as Response;
  });

  await forumAsks();

  expect(shown).toHaveLength(1);
  expect(calls.at(-1)).toBe('set 1');
});

test('many are asked about in batches, and one without an answer keeps them all', async () => {
  const keys = Array.from({ length: 120 }, (_, i) => `postLiked-${i}`);
  keys.forEach((key) => pushed(key));
  read = Object.fromEntries(keys.map((key) => [key, RAISED_AT + 60]));

  request.mockResolvedValueOnce({ ok: false } as Response);
  await forumAsks();
  expect(shown).toHaveLength(120);

  request.mockClear();
  await forumAsks();
  const asked = request.mock.calls.map(([url]) => url.searchParams.getAll('keys[]'));
  expect(asked.map((batch) => batch.length)).toEqual([50, 50, 20]);
  expect(asked.flat()).toEqual(keys);
  expect(shown).toEqual([]);
});

test('one raised after the last read is new, and stays along with the badge', async () => {
  const later = pushed('postLiked-1', RAISED_AT + 120);
  read = { 'postLiked-1': RAISED_AT + 60 };

  await forumAsks();

  expect(shown).toEqual([later]);
  expect(calls).toEqual([]);
});

// The request would make the user look online.
test('a push asks the forum nothing, and keeps what is needed to ask later', async () => {
  pushed('postLiked-1');
  const payload = { title: 'a', notification: 'postLiked-2', readUrl: READ_URL, raisedAt: RAISED_AT };

  await dispatch('push', { data: { json: () => payload } });

  expect(request).not.toHaveBeenCalled();
  expect(shown[1].data).toMatchObject({ notification: 'postLiked-2', readUrl: READ_URL, raisedAt: RAISED_AT });
});

test('without an answer everything stays', async () => {
  pushed('postLiked-1');
  read = { 'postLiked-1': RAISED_AT + 60 };

  request.mockResolvedValueOnce({ ok: false } as Response);
  await forumAsks();
  request.mockRejectedValueOnce(new TypeError('offline'));
  await forumAsks();

  expect(shown).toHaveLength(1);
});

test('nothing is asked when there is nothing to remove, or for other messages', async () => {
  show();
  await forumAsks();
  pushed('postLiked-1');
  await dispatch('message', { data: null });
  await dispatch('message', { data: { type: 'other' } });

  expect(request).not.toHaveBeenCalled();
});
