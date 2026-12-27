import { jest, beforeAll, beforeEach, test, expect } from '@jest/globals';

const postMessage = jest.fn();
const session: { user: object | null } = { user: {} };
const beforeMounts: (() => void)[] = [];
let supported = true;
let visibility: DocumentVisibilityState = 'visible';
Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility });
let saved: Promise<unknown> = Promise.resolve();

class NotificationModel {
  save() {
    return saved;
  }
}
class NotificationListState {
  markAllAsRead(): Promise<unknown> | undefined {
    return undefined;
  }
}

jest.unstable_mockModule('flarum/forum/app', () => ({ default: { session, beforeMount: (callback: () => void) => beforeMounts.push(callback) } }));
jest.unstable_mockModule('flarum/common/extend', () => ({
  extend: (object: any, method: string, callback: (value: unknown) => void) => {
    const original = object[method];
    object[method] = function (...args: unknown[]) {
      const value = original.apply(this, args);
      callback(value);
      return value;
    };
  },
}));
jest.unstable_mockModule('flarum/common/models/Notification', () => ({ default: NotificationModel }));
jest.unstable_mockModule('flarum/forum/states/NotificationListState', () => ({ default: NotificationListState }));
jest.unstable_mockModule(`${process.cwd()}/src/forum/push/utils`, () => ({
  supportsWebPush: () => supported,
  getServiceWorkerRegistration: async () => ({ active: { postMessage } }),
}));

const flush = () => new Promise((resolve) => setTimeout(resolve));
const permission = { permission: 'granted' };

beforeAll(async () => {
  Object.assign(window, { Notification: permission });
  (await import(`${process.cwd()}/src/forum/push/removeReadPushNotifications`)).default();
});

let now = Date.now();
const wait = (ms: number) => void (now += ms);

beforeEach(() => {
  jest.spyOn(Date, 'now').mockImplementation(() => now);
  wait(60_000);
  postMessage.mockClear();
  session.user = {};
  supported = true;
  visibility = 'visible';
  permission.permission = 'granted';
  saved = Promise.resolve();
});

test('the worker is asked on opening the forum, on coming back to it, and after reading a notification', async () => {
  beforeMounts.forEach((callback) => callback());
  await flush();
  expect(postMessage).toHaveBeenCalledTimes(1);
  expect(postMessage).toHaveBeenCalledWith({ type: 'fof-pwa.removeReadNotifications' });

  wait(60_000);
  document.dispatchEvent(new Event('visibilitychange'));
  await flush();
  expect(postMessage).toHaveBeenCalledTimes(2);

  new NotificationModel().save();
  await flush();
  expect(postMessage).toHaveBeenCalledTimes(3);
});

test('switching back and forth does not ask every time, but reading a notification does', async () => {
  const comeBack = () => document.dispatchEvent(new Event('visibilitychange'));

  comeBack();
  wait(5_000);
  comeBack();
  await flush();
  expect(postMessage).toHaveBeenCalledTimes(1);

  new NotificationModel().save();
  await flush();
  expect(postMessage).toHaveBeenCalledTimes(2);

  wait(30_000);
  comeBack();
  await flush();
  expect(postMessage).toHaveBeenCalledTimes(3);
});

test('it is not asked when saving failed, or when there was nothing to mark', async () => {
  saved = Promise.reject(new Error('offline'));
  await expect(new NotificationModel().save()).rejects.toThrow('offline');
  new NotificationListState().markAllAsRead();
  await flush();

  expect(postMessage).not.toHaveBeenCalled();
});

test('a forum in the background waits until it is shown', async () => {
  visibility = 'hidden';
  beforeMounts.forEach((callback) => callback());
  document.dispatchEvent(new Event('visibilitychange'));
  await flush();
  expect(postMessage).not.toHaveBeenCalled();

  visibility = 'visible';
  document.dispatchEvent(new Event('visibilitychange'));
  await flush();
  expect(postMessage).toHaveBeenCalledTimes(1);
});

test('one read just before leaving is asked about on coming back, however soon', async () => {
  const comeBack = () => document.dispatchEvent(new Event('visibilitychange'));
  comeBack();
  let finish!: () => void;
  saved = new Promise<void>((resolve) => (finish = resolve));
  new NotificationModel().save();

  wait(1_000);
  visibility = 'hidden';
  document.dispatchEvent(new Event('visibilitychange'));
  finish();
  await flush();
  expect(postMessage).toHaveBeenCalledTimes(1);

  wait(1_000);
  visibility = 'visible';
  comeBack();
  await flush();
  expect(postMessage).toHaveBeenCalledTimes(2);
});

test('it is not asked for guests, or where pushes are not shown', async () => {
  const comeBack = async () => {
    document.dispatchEvent(new Event('visibilitychange'));
    await flush();
  };

  session.user = null;
  await comeBack();
  session.user = {};
  supported = false;
  await comeBack();
  supported = true;
  permission.permission = 'denied';
  await comeBack();

  expect(postMessage).not.toHaveBeenCalled();
});
