import { jest, beforeAll, beforeEach, afterEach, test, expect } from '@jest/globals';

const postMessage = jest.fn();
const beforeMounts: (() => void)[] = [];
const app: { forum?: object; beforeMount: (callback: () => void) => void } = { beforeMount: (callback) => void beforeMounts.push(callback) };
jest.unstable_mockModule('flarum/forum/app', () => ({ default: app }));
// Not messageServiceWorker itself, so that the tests see what the worker receives.
jest.unstable_mockModule(`${process.cwd()}/src/forum/push/utils`, () => ({
  supportsWebPush: () => true,
  getServiceWorkerRegistration: async () => ({ active: { postMessage } }),
}));

let clearAppBadge: () => void;

const clear = jest.fn(async () => {});
let visibility: DocumentVisibilityState = 'visible';
let now = 0;
let sinceLoad = 0;

Object.assign(navigator, { clearAppBadge: clear });
Object.assign(window, { Notification: { permission: 'granted' } });
Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility });

const changeVisibility = (state: DocumentVisibilityState) => {
  visibility = state;
  document.dispatchEvent(new Event('visibilitychange'));
};
const flush = () => new Promise((resolve) => setTimeout(resolve));
const told = async () => {
  await flush();
  return postMessage.mock.calls.map(([message]) => message);
};
const opened = (time: number) => ({ type: 'fof-pwa.syncAppBadge', since: time, visible: true });
const left = (time: number) => ({ ...opened(time), visible: false });

const removeListeners = () => {
  for (const target of [document, window]) {
    for (const [type, listener] of jest.mocked(target.addEventListener).mock.calls) {
      target.removeEventListener(type, listener as EventListener);
    }
    jest.mocked(target.addEventListener).mockClear();
  }
};

/** Runs the page's code at `time`, `took` milliseconds after the browser started to load it. */
const load = (time: number, took = 0, baseUrl = 'https://forum.test') => {
  now = time;
  sinceLoad = took;
  // Core only sets it after the initializers.
  app.forum = undefined;
  clearAppBadge();
  app.forum = { attribute: (name: string) => (name === 'baseUrl' ? baseUrl : undefined) };
  beforeMounts.splice(0).forEach((callback) => callback());
};
/** In the order that browsers use. */
const replacePage = async (time: number) => {
  now = time;
  window.dispatchEvent(new Event('pagehide'));
  changeVisibility('hidden');
  removeListeners();
  visibility = 'visible';
  await flush();
  postMessage.mockClear();
};

beforeAll(async () => {
  clearAppBadge = (await import(`${process.cwd()}/src/forum/push/clearAppBadge`)).default;
});

beforeEach(() => {
  clear.mockClear();
  postMessage.mockClear();
  sessionStorage.clear();
  visibility = 'visible';
  jest.spyOn(document, 'addEventListener');
  jest.spyOn(window, 'addEventListener');
  jest.spyOn(Date, 'now').mockImplementation(() => now);
  jest.spyOn(performance, 'now').mockImplementation(() => sinceLoad);
});

afterEach(() => {
  removeListeners();
  jest.restoreAllMocks();
});

test('opening the forum clears the badge, and so does bringing it back to the front', () => {
  load(1000);
  expect(clear).toHaveBeenCalledTimes(1);

  changeVisibility('hidden');
  expect(clear).toHaveBeenCalledTimes(1);

  changeVisibility('visible');
  expect(clear).toHaveBeenCalledTimes(2);
});

test('a forum opened in the background leaves the badge until it is shown', async () => {
  visibility = 'hidden';
  load(1000);
  expect(clear).not.toHaveBeenCalled();
  expect(await told()).toEqual([]);

  now = 2000;
  changeVisibility('visible');
  expect(clear).toHaveBeenCalledTimes(1);
  expect(await told()).toEqual([opened(2000)]);
});

test('the worker is told when the forum was last opened, on opening and on leaving it', async () => {
  load(1000);
  now = 2000;
  changeVisibility('hidden');
  now = 3000;
  changeVisibility('visible');
  now = 4000;
  changeVisibility('hidden');

  expect(await told()).toEqual([opened(1000), left(1000), opened(3000), left(3000)]);
});

test('the time counts from when the page started to load, for a push that arrives meanwhile', async () => {
  load(5000, 1500);

  expect(await told()).toEqual([opened(3500)]);
});

test('a page that replaces another one of the forum does not count as opening it', async () => {
  load(1000);
  // The next page starts to load at 5000, while this one is still on screen.
  await replacePage(5200);
  load(6000, 1000);
  expect(await told()).toEqual([opened(1000)]);

  // And once more.
  await replacePage(8100);
  load(9000, 1000);
  expect(await told()).toEqual([opened(1000)]);
});

test('coming back from another site does', async () => {
  load(1000);
  await replacePage(5200);
  load(60_000, 1000);

  expect(await told()).toEqual([opened(59_000)]);
});

test('nor is opening another forum on the same host a reload', async () => {
  load(1000);
  await replacePage(5200);
  load(6000, 1000, 'https://forum.test/other');

  expect(await told()).toEqual([opened(5000)]);
});

/** Leaves the page for another one, which the browser keeps it for. */
const leaveFor = (time: number) => {
  now = time;
  window.dispatchEvent(new Event('pagehide'));
  changeVisibility('hidden');
};
const goBack = async (time: number) => {
  await flush();
  postMessage.mockClear();
  now = time;
  changeVisibility('visible');
};
// The other page's own code runs in another document, so only what it leaves behind is here.
const otherPage = (openedAt: number, leftAt?: number) =>
  sessionStorage.setItem('fof-pwa.badge:https://forum.test', JSON.stringify({ page: 2, openedAt, leftAt }));

test.each([
  ['Safari, which tells the other page first that it is left', 9000],
  ['Chrome, which tells it later', undefined],
])('going back to a page that the browser kept does not count as opening the forum in %s', async (_browser, leftAt) => {
  load(1000);
  leaveFor(5000);
  otherPage(1000, leftAt);
  await goBack(9100);

  expect(clear).toHaveBeenCalledTimes(2);
  expect(await told()).toEqual([opened(1000)]);
});

test('it takes the time from the other page, which can have been opened again since', async () => {
  load(1000);
  leaveFor(5000);
  otherPage(7000);
  await goBack(9100);

  expect(await told()).toEqual([opened(7000)]);
});

test('a page that is told late that it was left does not speak for the one on screen', async () => {
  load(1000);
  otherPage(1000);
  leaveFor(5000);
  await goBack(9000);

  expect(await told()).toEqual([opened(1000)]);
});

test.each([300, 4000])('it does from another site, after %i milliseconds there', async (away) => {
  load(1000);
  leaveFor(5000);
  await goBack(5000 + away);

  expect(await told()).toEqual([opened(5000 + away)]);
});

test('and so does coming back to the front after that', async () => {
  load(1000);
  leaveFor(5000);
  otherPage(1000);
  await goBack(9100);
  changeVisibility('hidden');
  await goBack(9200);

  expect(await told()).toEqual([opened(9200)]);
});

test('so does a tab that the browser restores after it was quit with the forum on screen', async () => {
  otherPage(1000);
  load(60_000, 1000);

  expect(await told()).toEqual([opened(59_000)]);
});

test('a time from before the clock was set back is not kept', async () => {
  load(9000);
  await replacePage(9500);
  load(2000, 1000);

  expect(await told()).toEqual([opened(1000)]);
});

test('so does a page loaded after the forum was left in the background', async () => {
  load(1000);
  now = 2000;
  changeVisibility('hidden');
  // Discarded by the browser, or replaced by the page that a push opens.
  window.dispatchEvent(new Event('pagehide'));
  removeListeners();
  visibility = 'visible';
  await flush();
  postMessage.mockClear();
  load(3000, 1500);

  expect(await told()).toEqual([opened(1500)]);
});

test('blocked storage does not stop the badge from being cleared', async () => {
  jest.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
    throw new Error('SecurityError');
  });
  jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
    throw new Error('SecurityError');
  });

  load(1000);
  await replacePage(5200);
  load(6000, 1000);

  expect(clear).toHaveBeenCalledTimes(2);
  expect(await told()).toEqual([opened(5000)]);

  changeVisibility('hidden');
  expect(await told()).toEqual([opened(5000), left(5000)]);
});

test('an error does not stop the forum from mounting', () => {
  const error = jest.spyOn(console, 'error').mockImplementation(() => {});
  clear.mockImplementationOnce(() => {
    throw new Error('Not supported');
  });

  expect(() => load(1000)).not.toThrow();
  expect(error).toHaveBeenCalledTimes(1);
});
