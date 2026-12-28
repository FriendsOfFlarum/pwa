import { jest, beforeEach, afterEach, test, expect } from '@jest/globals';
import cacheStorage, { FakeResponse } from '../helpers/cacheStorage';
import startWorker from '../helpers/startWorker';

const calls: string[] = [];
let shown: Notification[] = [];

const openWindow = jest.fn(async () => null);
const getNotifications = jest.fn(async () => [...shown]);
const setAppBadge = jest.fn(async (n: number) => void calls.push(`set ${n}`));
const clearAppBadge = jest.fn(async () => void calls.push('clear'));

Object.assign(navigator, { setAppBadge, clearAppBadge });
let windows: { id?: string; url: string; visibilityState: string }[] = [];
const caches = cacheStorage();
let now: { mockRestore: () => void } | undefined;
Object.assign(globalThis, { caches, Response: FakeResponse });
Object.assign(self, {
  clients: { openWindow, matchAll: async () => windows },
  registration: {
    scope: 'https://forum.test/community/',
    showNotification: async (title: string, options: NotificationOptions) => {
      const notification = {
        title,
        data: options.data,
        close: () => void (shown = shown.filter((n) => n !== notification)),
      } as unknown as Notification;
      shown.push(notification);
      calls.push(`show ${title}`);
    },
    getNotifications,
  },
});

async function dispatch(type: string, props: object) {
  const waits: Promise<unknown>[] = [];
  self.dispatchEvent(Object.assign(new Event(type), props, { waitUntil: (p: Promise<unknown>) => waits.push(p) }));
  await Promise.all(waits);
}

const push = (title: string, link?: string) => dispatch('push', { data: { json: () => ({ title, link }) } });
const click = (notification: Notification) => dispatch('notificationclick', { notification });
// The browser removes dismissed notifications before firing notificationclose.
const dismiss = (notification: Notification) => {
  notification.close();
  return dispatch('notificationclose', { notification });
};

const flush = () => new Promise((resolve) => setTimeout(resolve));

beforeEach(async () => {
  await startWorker();
  calls.length = 0;
  shown = [];
  windows = [];
  caches.clear();
  getNotifications.mockClear();
  openWindow.mockClear();
});

afterEach(() => {
  now?.mockRestore();
});

test('each push shows its notification, then the badge counts the ones shown', async () => {
  await push('a');
  await push('b');
  await push('c');

  expect(calls).toEqual(['show a', 'set 1', 'show b', 'set 2', 'show c', 'set 3']);
});

test('there is no badge while the forum is on screen', async () => {
  windows = [{ url: 'https://forum.test/community/d/1', visibilityState: 'visible' }];
  await push('a');

  windows[0].visibilityState = 'hidden';
  await push('b');

  // Another site on the same host.
  windows = [{ url: 'https://forum.test/blog', visibilityState: 'visible' }];
  await push('c');

  expect(calls).toEqual(['show a', 'clear', 'show b', 'set 2', 'show c', 'set 3']);
});

test('clicking a notification opens it and takes it off the badge', async () => {
  await push('a', 'https://forum.test/d/1');
  await push('b');
  calls.length = 0;

  const clicked = click(shown[0]);

  // openWindow must run during the click handler to avoid popup blocking.
  expect(openWindow).toHaveBeenCalledWith('https://forum.test/d/1');
  await clicked;
  expect(calls).toEqual(['set 1']);
});

test('clicking a notification without a link still takes it off the badge', async () => {
  await push('a');
  calls.length = 0;

  await click(shown[0]);

  expect(openWindow).not.toHaveBeenCalled();
  expect(calls).toEqual(['clear']);
});

test('dismissing notifications counts the badge down, and clears it at none', async () => {
  await push('a');
  await push('b');
  calls.length = 0;

  await dismiss(shown[0]);
  await dismiss(shown[0]);

  expect(calls).toEqual(['set 1', 'clear']);
});

test('a recount that answers late cannot overwrite a later one', async () => {
  await push('a');
  calls.length = 0;
  const notifications = [...shown];
  let finishRecount!: (notifications: Notification[]) => void;
  getNotifications.mockImplementationOnce(
    () =>
      new Promise((resolve) => {
        finishRecount = resolve;
      })
  );

  const first = tell();
  // Let the first recount reach getNotifications before queuing another push.
  await flush();
  const second = push('b');
  await flush();
  finishRecount(notifications);
  await Promise.all([first, second]);

  expect(calls).toEqual(['show b', 'set 1', 'set 2']);
});

test('a badge the worker may not set does not stop the notification, or the next badge', async () => {
  setAppBadge.mockRejectedValueOnce(new Error('NotAllowedError'));

  await push('a');
  await push('b');

  expect(calls).toEqual(['show a', 'show b', 'set 2']);
});

test('without the Badging API, notifications are shown and nothing else happens', async () => {
  const optionalNavigator: Partial<Navigator> = navigator;
  delete optionalNavigator.setAppBadge;
  delete optionalNavigator.clearAppBadge;

  try {
    await push('a');
    await dismiss(shown[0]);
  } finally {
    Object.assign(navigator, { setAppBadge, clearAppBadge });
  }

  expect(calls).toEqual(['show a']);
});

const FORUM = 'https://forum.test/community/';
const tell = (since?: number) => dispatch('message', { data: { type: 'fof-pwa.syncAppBadge', since } });
const at = (time: number) => void (now = jest.spyOn(Date, 'now').mockReturnValue(time));
const open = (time: number) => {
  at(time);
  windows = [{ url: FORUM, visibilityState: 'visible' }];
  return tell(time);
};
const leave = (since: number) => {
  windows = [{ url: FORUM, visibilityState: 'hidden' }];
  return tell(since);
};

test('once the forum was opened, no recount brings the earlier ones back', async () => {
  at(1000);
  await push('a');
  await push('b');
  await push('c');
  await open(2000);
  await leave(2000);
  expect(calls.at(-1)).toBe('clear');

  at(3000);
  await push('d');
  expect(calls.at(-1)).toBe('set 1');
  await push('e');
  expect(calls.at(-1)).toBe('set 2');

  // An earlier one.
  await dismiss(shown[0]);
  expect(calls.at(-1)).toBe('set 2');
  await click(shown.at(-1)!);
  expect(calls.at(-1)).toBe('set 1');
  expect(shown).toHaveLength(3);
});

test('the time outlives the worker, which the browser stops between events', async () => {
  at(1000);
  await push('a');
  await open(2000);
  await leave(2000);

  await startWorker();
  at(3000);
  await push('b');

  expect(calls.at(-1)).toBe('set 1');
  expect(shown).toHaveLength(2);
});

test('a push still being shown as the forum is left does not count the earlier ones', async () => {
  at(1000);
  await push('a');
  await open(2000);
  at(3000);
  // Its recount runs before the page's message arrives.
  windows = [{ url: FORUM, visibilityState: 'hidden' }];
  await push('b');

  expect(calls.at(-1)).toBe('set 1');
});

test('a window opened earlier but left last does not bring the earlier ones back', async () => {
  await open(1000);
  at(2000);
  windows = [];
  await push('a');
  await open(3000);

  await leave(1000);

  expect(shown).toHaveLength(1);
  expect(calls.at(-1)).toBe('clear');
});

test('a time from before the clock was set back does not apply, not even once the clock gets there', async () => {
  await open(9000);
  await leave(9000);
  at(1000);
  await push('a');
  expect(calls.at(-1)).toBe('set 1');

  await startWorker();
  at(9500);
  await push('b');
  expect(calls.at(-1)).toBe('set 2');
});

test('nor does one from a page that was open as the clock was set back', async () => {
  await open(9000);
  at(1000);
  await push('a');
  await leave(9000);
  expect(calls.at(-1)).toBe('set 1');
});

test('nor does one of a notification shown before that, once the forum was opened again', async () => {
  at(9000);
  await push('a');
  await open(1000);
  await leave(1000);
  expect(calls.at(-1)).toBe('clear');

  at(2000);
  await push('b');
  expect(calls.at(-1)).toBe('set 1');
});

test.each([['a text'], [NaN], [Infinity], [null], [{}]])('%p is not taken for a time', async (since) => {
  at(1000);
  await push('a');
  windows = [];
  await tell(since as number);
  expect(calls.at(-1)).toBe('set 1');

  await startWorker();
  await push('b');
  expect(calls.at(-1)).toBe('set 2');
});

// What Safari reports of a page shown again by going back, until it is left.
const says = (id: string, visible: boolean, reported = 'hidden') => {
  const others = windows.filter((window) => window.id !== id);
  windows = [...others, { id, url: FORUM, visibilityState: reported }];
  return dispatch('message', { data: { type: 'fof-pwa.syncAppBadge', since: 500, visible }, source: { id } });
};

test('a page that says that it is on screen is believed until it is left, though the browser reports it as hidden', async () => {
  at(1000);
  await push('a');
  expect(calls.at(-1)).toBe('set 1');

  await says('one', true);
  expect(calls.at(-1)).toBe('clear');
  await push('b');
  expect(calls.at(-1)).toBe('clear');

  await says('one', false);
  expect(calls.at(-1)).toBe('set 2');
  await push('c');
  expect(calls.at(-1)).toBe('set 3');
});

test('so is each of several, whatever the others do', async () => {
  at(1000);
  await says('one', true);
  await says('two', true, 'visible');
  await says('two', false);
  await push('a');
  expect(calls.at(-1)).toBe('clear');

  await says('one', false);
  expect(calls.at(-1)).toBe('set 1');
});

test('once the browser reports it as on screen, it is not needed to say that it was left', async () => {
  at(1000);
  await says('one', true);
  windows[0].visibilityState = 'visible';
  await push('a');
  windows[0].visibilityState = 'hidden';
  await push('b');
  expect(calls.at(-1)).toBe('set 2');
});

test('nor is it on screen once it is gone', async () => {
  at(1000);
  await says('one', true);
  windows = [{ id: 'two', url: FORUM, visibilityState: 'hidden' }];
  await push('a');
  expect(calls.at(-1)).toBe('set 1');
});

test('a page is also believed if the browser does not list it', async () => {
  at(1000);
  await push('a');
  await dispatch('message', { data: { type: 'fof-pwa.syncAppBadge', since: 500, visible: true }, source: null });
  expect(calls.at(-1)).toBe('clear');
});

test('another forum on the same host keeps its own time', async () => {
  await open(2000);
  const { registration } = self as unknown as { registration: { scope: string } };
  registration.scope = 'https://forum.test/other/';

  try {
    await startWorker();
    at(3000);
    shown.push({ data: { shownAt: 1000 } } as unknown as Notification);
    await tell();
  } finally {
    registration.scope = FORUM;
  }

  expect(calls.at(-1)).toBe('set 1');
});

test('without storage, the time is known for as long as the worker runs', async () => {
  const blocked = [jest.spyOn(caches, 'match'), jest.spyOn(caches, 'open')].map((method) =>
    method.mockRejectedValue(new Error('SecurityError') as never)
  );

  try {
    at(1000);
    await push('a');
    await open(2000);
    at(3000);
    await push('b');
    await leave(2000);
    expect(calls.at(-1)).toBe('set 1');

    await push('c');
    expect(calls.at(-1)).toBe('set 2');
    expect(shown).toHaveLength(3);
  } finally {
    blocked.forEach((method) => method.mockRestore());
  }
});

test('a time that could not be saved is saved later', async () => {
  at(1000);
  await push('a');
  const failed = jest.spyOn(caches, 'open').mockRejectedValueOnce(new Error('QuotaExceededError') as never);
  await open(2000);
  await leave(2000);
  failed.mockRestore();

  await startWorker();
  at(3000);
  await push('b');
  expect(calls.at(-1)).toBe('set 1');
});

test('a page that was left is not taken to be on screen because the recount failed', async () => {
  at(1000);
  await says('one', true);
  getNotifications.mockRejectedValueOnce(new Error('failed'));
  await says('one', false);

  await push('a');
  expect(calls.at(-1)).toBe('set 1');
});
