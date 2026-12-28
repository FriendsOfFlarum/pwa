import { jest, beforeAll, beforeEach, afterEach, test, expect } from '@jest/globals';

const messageServiceWorker = jest.fn();
jest.unstable_mockModule(`${process.cwd()}/src/forum/push/messageServiceWorker`, () => ({ default: messageServiceWorker }));

let clearAppBadge: () => void;

const clear = jest.fn(async () => {});
let visibility: DocumentVisibilityState = 'visible';

Object.assign(navigator, { clearAppBadge: clear });
Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility });

const changeVisibility = (state: DocumentVisibilityState) => {
  visibility = state;
  document.dispatchEvent(new Event('visibilitychange'));
};

beforeAll(async () => {
  clearAppBadge = (await import(`${process.cwd()}/src/forum/push/clearAppBadge`)).default;
});

beforeEach(() => {
  clear.mockClear();
  messageServiceWorker.mockClear();
  visibility = 'visible';
  jest.spyOn(document, 'addEventListener');
});

afterEach(() => {
  for (const [type, listener] of jest.mocked(document.addEventListener).mock.calls) {
    document.removeEventListener(type, listener);
  }
  jest.restoreAllMocks();
});

test('opening the forum clears the badge, and so does bringing it back to the front', () => {
  clearAppBadge();
  expect(clear).toHaveBeenCalledTimes(1);

  changeVisibility('hidden');
  expect(clear).toHaveBeenCalledTimes(1);

  changeVisibility('visible');
  expect(clear).toHaveBeenCalledTimes(2);
});

test('a forum opened in the background leaves the badge until it is shown', () => {
  visibility = 'hidden';
  clearAppBadge();
  expect(clear).not.toHaveBeenCalled();

  changeVisibility('visible');
  expect(clear).toHaveBeenCalledTimes(1);
});

test('leaving the forum has the worker count the notifications since it was last opened', () => {
  const now = jest.spyOn(Date, 'now').mockReturnValue(1000);
  clearAppBadge();
  expect(messageServiceWorker).not.toHaveBeenCalled();

  now.mockReturnValue(2000);
  changeVisibility('hidden');
  expect(messageServiceWorker).toHaveBeenCalledTimes(1);
  expect(messageServiceWorker).toHaveBeenCalledWith('fof-pwa.syncAppBadge', { since: 1000 });

  now.mockReturnValue(3000);
  changeVisibility('visible');
  expect(messageServiceWorker).toHaveBeenCalledTimes(1);

  now.mockReturnValue(4000);
  changeVisibility('hidden');
  expect(messageServiceWorker).toHaveBeenLastCalledWith('fof-pwa.syncAppBadge', { since: 3000 });
});
