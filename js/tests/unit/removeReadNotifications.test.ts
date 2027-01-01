import { jest, beforeEach, afterEach, test, expect } from '@jest/globals';
import cacheStorage, { FakeResponse } from '../helpers/cacheStorage';
import startWorker from '../helpers/startWorker';

const READ_URL = 'https://forum.test/api/pwa/notifications/read';
const calls: string[] = [];
let shown: { data?: Record<string, unknown>; close: () => void }[] = [];
const RAISED_AT = 1_800_000_000;
const SENT_AT = RAISED_AT + 60;
let read: Record<string, { readAt: number; unread: boolean }> = {};
const readAt = (time: number, unread = false) => ({ readAt: time, unread });

// As the forum does, only answer for the ones asked about.
const answer = (url: URL) => {
  const asked = url.searchParams.getAll('keys[]');

  return { ok: true, json: async () => ({ read: Object.fromEntries(Object.entries(read).filter(([key]) => asked.includes(key))) }) } as Response;
};
const request = jest.fn(async (url: URL, _options: RequestInit) => answer(url));

const show = (data?: Record<string, unknown>) => {
  const notification = { data, close: () => void (shown = shown.filter((n) => n !== notification)) };
  shown.push(notification);
  return notification;
};
const pushed = (notification?: string) => show({ notification, readUrl: READ_URL, raisedAt: RAISED_AT, sentAt: SENT_AT });

Object.assign(navigator, {
  setAppBadge: async (n: number) => void calls.push(`set ${n}`),
  clearAppBadge: async () => void calls.push('clear'),
});
const caches = cacheStorage();
Object.assign(globalThis, { fetch: request, caches, Response: FakeResponse });
Object.assign(AbortSignal, { timeout: () => new AbortController().signal });
let visibility = 'visible';
Object.assign(self, {
  clients: { matchAll: async () => [{ id: 'page', url: 'https://forum.test/d/1', visibilityState: visibility }] },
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

beforeEach(async () => {
  await startWorker();
  calls.length = 0;
  shown = [];
  read = {};
  caches.clear();
  visibility = 'visible';
  request.mockClear();
});

afterEach(() => {
  jest.restoreAllMocks();
});

test('the forum has the ones read on it removed, and the rest stay', async () => {
  pushed('postLiked-1');
  pushed('postLiked-1');
  const unread = pushed('postMentioned-2');
  const withoutKey = pushed();
  const beforeTheUpdate = show();
  read = { 'postLiked-1': readAt(SENT_AT + 60) };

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
  read = { 'postLiked-1': readAt(SENT_AT + 60) };
  request.mockImplementationOnce(async (url) => {
    visibility = 'hidden';
    await dispatch('push', { data: { json: () => ({ title: 'new' }) } });
    return answer(url);
  });

  await forumAsks();

  expect(shown).toHaveLength(1);
  expect(calls.at(-1)).toBe('set 1');
});

test('removing one does not bring the badge up on a page that says that it is on screen', async () => {
  pushed('postLiked-1');
  pushed('postMentioned-2');
  read = { 'postLiked-1': readAt(SENT_AT + 60) };
  // Safari reports it as hidden after going back to it.
  visibility = 'hidden';
  await dispatch('message', { data: { type: 'fof-pwa.syncAppBadge', since: 1, visible: true }, source: { id: 'page' } });

  await forumAsks();

  expect(shown).toHaveLength(1);
  expect(calls).toEqual(['clear', 'clear']);
});

test('many are asked about in batches, and one without an answer keeps them all', async () => {
  const keys = Array.from({ length: 120 }, (_, i) => `postLiked-${i}`);
  keys.forEach((key) => pushed(key));
  read = Object.fromEntries(keys.map((key) => [key, readAt(SENT_AT + 60)]));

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

test.each([
  ['before the push was raised', RAISED_AT - 1, false, false],
  ['while the push waited to be sent', RAISED_AT, false, true],
  // That one is what the push is about.
  ['while the push waited, with an unread one', RAISED_AT, true, false],
  ['in the second the push was sent, with an unread one', SENT_AT, true, false],
  // That one is newer than the push.
  ['after the push was sent, with an unread one', SENT_AT + 1, true, true],
])('one read %s', async (_when, time, unread, removed) => {
  pushed('postLiked-1');
  read = { 'postLiked-1': readAt(time, unread) };

  await forumAsks();

  expect(shown).toHaveLength(removed ? 0 : 1);
  expect(calls).toEqual(removed ? ['clear'] : []);
});

const receive = (title: string) => dispatch('push', { data: { json: () => ({ title }) } });
const leave = (since?: number) => {
  visibility = 'hidden';
  return dispatch('message', { data: { type: 'fof-pwa.syncAppBadge', since } });
};

// Those for private messages can't be removed, for one, as they have no forum notification.
test('leaving the forum counts the ones that arrived while it was on screen, not those from before', async () => {
  const now = jest.spyOn(Date, 'now');
  show(); // From before the update, without a time.
  visibility = 'hidden';
  now.mockReturnValue(1000);
  await receive('earlier');
  expect(calls).toEqual(['set 2']);

  visibility = 'visible';
  now.mockReturnValue(2500);
  await leave(2000);
  expect(calls).toEqual(['set 2', 'clear']);

  visibility = 'visible';
  now.mockReturnValue(4000);
  await receive('meanwhile');
  await leave(3000);

  expect(shown).toHaveLength(3);
  expect(calls).toEqual(['set 2', 'clear', 'clear', 'set 1']);
  expect(request).not.toHaveBeenCalled();
});

test('a removal that ends after the forum was left does not count the earlier ones', async () => {
  pushed('postLiked-1');
  show({ shownAt: 1000 });
  read = { 'postLiked-1': readAt(SENT_AT + 60) };
  request.mockImplementationOnce(async (url) => {
    await leave(2000);
    return answer(url);
  });

  await forumAsks();

  expect(shown).toHaveLength(1);
  expect(calls).toEqual(['clear', 'clear']);
});

test('a page from before the update sends no time: all of them are counted until one that does was opened', async () => {
  show();
  await leave();
  expect(calls.at(-1)).toBe('set 1');

  visibility = 'visible';
  await leave(2000);
  await leave();
  expect(calls.at(-1)).toBe('clear');
});

// The request would make the user look online.
test('a push asks the forum nothing, and keeps what is needed to ask later', async () => {
  pushed('postLiked-1');
  const payload = { title: 'a', notification: 'postLiked-2', readUrl: READ_URL, raisedAt: RAISED_AT, sentAt: SENT_AT };

  await dispatch('push', { data: { json: () => payload } });

  expect(request).not.toHaveBeenCalled();
  expect(shown[1].data).toMatchObject({ notification: 'postLiked-2', readUrl: READ_URL, raisedAt: RAISED_AT, sentAt: SENT_AT });
});

test('without an answer everything stays', async () => {
  pushed('postLiked-1');
  read = { 'postLiked-1': readAt(SENT_AT + 60) };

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

const receiveWith = (read: Record<string, number>) =>
  dispatch('push', {
    data: { json: () => ({ title: 'new', notification: 'postLiked-9-ffff', raisedAt: SENT_AT + 90, sentAt: SENT_AT + 90, read }) },
  });

test('a push removes the ones it says were read, and takes them off the badge', async () => {
  visibility = 'hidden';
  pushed('postLiked-1-aaaa');
  const unread = pushed('postMentioned-2-bbbb');
  const readBeforeIt = pushed('postLiked-3-cccc');
  const beforeTheUpdate = show();

  await receiveWith({ aaaa: SENT_AT + 60, cccc: SENT_AT });

  expect(shown.slice(0, -1)).toEqual([unread, readBeforeIt, beforeTheUpdate]);
  expect(shown.at(-1)!.data).toMatchObject({ notification: 'postLiked-9-ffff' });
  expect(calls).toEqual(['set 4']);
  expect(request).not.toHaveBeenCalled();
});

// close() did nothing in the iOS simulator.
test('the badge leaves out the ones read that the browser does not remove', async () => {
  visibility = 'hidden';
  pushed('postLiked-1-aaaa').close = () => {};

  await receiveWith({ aaaa: SENT_AT + 60 });

  expect(shown).toHaveLength(2);
  expect(calls).toEqual(['set 1']);
});
