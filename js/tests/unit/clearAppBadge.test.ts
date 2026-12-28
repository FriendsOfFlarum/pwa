import { jest, beforeAll, beforeEach, afterEach, test, expect } from '@jest/globals';

const postMessage = jest.fn();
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
const since = (time: number) => ({ type: 'fof-pwa.syncAppBadge', since: time });

const removeListeners = () => {
  for (const target of [document, window]) {
    for (const [type, listener] of jest.mocked(target.addEventListener).mock.calls) {
      target.removeEventListener(type, listener as EventListener);
    }
    jest.mocked(target.addEventListener).mockClear();
  }
};

/** Runs the page's code at `time`, `took` milliseconds after the browser started to load it. */
const load = (time: number, took = 0) => {
  now = time;
  sinceLoad = took;
  clearAppBadge();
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
  expect(await told()).toEqual([since(2000)]);
});

test('the worker is told when the forum was last opened, on opening and on leaving it', async () => {
  load(1000);
  now = 2000;
  changeVisibility('hidden');
  now = 3000;
  changeVisibility('visible');
  now = 4000;
  changeVisibility('hidden');

  expect(await told()).toEqual([since(1000), since(1000), since(3000), since(3000)]);
});

test('the time counts from when the page started to load, for a push that arrives meanwhile', async () => {
  load(5000, 1500);

  expect(await told()).toEqual([since(3500)]);
});

test('a page that replaces another one of the forum does not count as opening it', async () => {
  load(1000);
  // The next page starts to load at 5000, while this one is still on screen.
  await replacePage(5200);
  load(6000, 1000);
  expect(await told()).toEqual([since(1000)]);

  // And once more.
  await replacePage(8100);
  load(9000, 1000);
  expect(await told()).toEqual([since(1000)]);
});

test('coming back from another site does', async () => {
  load(1000);
  await replacePage(5200);
  load(60_000, 1000);

  expect(await told()).toEqual([since(59_000)]);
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

  expect(await told()).toEqual([since(1500)]);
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
  expect(await told()).toEqual([since(5000)]);
});
