import { jest, beforeAll, beforeEach, afterEach, test, expect } from '@jest/globals';

// Relative specifiers resolve from @flarum/jest-config's setup file here, not from this test.
const src = (path: string) => `${process.cwd()}/src/forum/${path}`;

const beforeMounts: (() => unknown)[] = [];
const showOptInAlert = jest.fn();
const markOpenedNotificationAsRead = jest.fn();
const registration = {} as ServiceWorkerRegistration;
const getServiceWorkerRegistration = jest.fn<() => Promise<ServiceWorkerRegistration | undefined>>(async () => registration);
const syncPushSubscription = jest.fn(async () => {});
const chunkFailure = new TypeError('e[r] is not a function');

jest.unstable_mockModule('flarum/forum/app', () => ({
  default: {
    initializers: { add: (_name: string, init: () => void) => init() },
    beforeMount: (callback: () => unknown) => beforeMounts.push(callback),
    forum: { attribute: (name: string) => name === 'fofPwaShareButtons' },
  },
}));
jest.unstable_mockModule(src('extend'), () => ({ default: [] }));
jest.unstable_mockModule(src('push/addPushNotifications'), () => ({ default: () => {} }));
jest.unstable_mockModule(src('push/clearAppBadge'), () => ({ default: () => {} }));
jest.unstable_mockModule(src('push/markOpenedNotificationAsRead'), () => ({ default: markOpenedNotificationAsRead }));
jest.unstable_mockModule(src('push/removeReadPushNotifications'), () => ({ default: () => {} }));
jest.unstable_mockModule(src('push/showOptInAlert'), () => ({ default: showOptInAlert }));
jest.unstable_mockModule(src('push/subscription'), () => ({ syncPushSubscription }));
jest.unstable_mockModule(src('push/utils'), () => ({
  getServiceWorkerRegistration,
  pushConfigured: () => true,
  supportsWebPush: () => true,
}));
jest.unstable_mockModule(src('native/appleWebView'), () => ({ usingAppleWebview: () => true }));
jest.unstable_mockModule(src('share/addShareControls'), () => {
  throw chunkFailure;
});
jest.unstable_mockModule(src('native/addFirebasePushNotifications'), () => {
  throw chunkFailure;
});

const flush = () => new Promise((resolve) => setTimeout(resolve));

beforeAll(async () => {
  Object.assign(navigator, { share: async () => {} });
  Object.assign(window, { Notification: { permission: 'granted' } });
  await import(src('index'));
});

beforeEach(() => {
  jest.spyOn(console, 'error').mockImplementation(() => {});
});

afterEach(() => {
  jest.restoreAllMocks();
  showOptInAlert.mockReset();
  markOpenedNotificationAsRead.mockReset();
  getServiceWorkerRegistration.mockClear();
  syncPushSubscription.mockClear();
});

test('failed optional chunks are logged and the push setup still runs', async () => {
  beforeMounts.forEach((callback) => callback());
  await flush();

  expect(showOptInAlert).toHaveBeenCalledTimes(1);
  expect(syncPushSubscription).toHaveBeenCalledWith(registration);
  expect(console.error).toHaveBeenCalledTimes(2);
  expect(console.error).toHaveBeenCalledWith(expect.any(String), chunkFailure);
});

test('a failure to mark the opened notification as read does not stop the forum mounting', async () => {
  markOpenedNotificationAsRead.mockImplementation(() => {
    throw new DOMException('The operation is insecure.', 'SecurityError');
  });

  expect(() => beforeMounts.forEach((callback) => callback())).not.toThrow();
  await flush();

  expect(markOpenedNotificationAsRead).toHaveBeenCalledTimes(1);
  expect(showOptInAlert).toHaveBeenCalledTimes(1);
});

test('a failing opt-in alert does not stop the forum mounting', async () => {
  showOptInAlert.mockImplementation(() => {
    throw new DOMException('The operation is insecure.', 'SecurityError');
  });

  expect(() => beforeMounts.forEach((callback) => callback())).not.toThrow();
  await flush();

  expect(showOptInAlert).toHaveBeenCalledTimes(1);
  expect(syncPushSubscription).toHaveBeenCalledWith(registration);
});

test('a service worker lookup that throws does not stop the forum mounting', async () => {
  const failure = new DOMException('Service worker is disabled because the context is sandboxed.', 'SecurityError');
  getServiceWorkerRegistration.mockImplementationOnce(() => {
    throw failure;
  });

  expect(() => beforeMounts.forEach((callback) => callback())).not.toThrow();
  await flush();

  expect(console.error).toHaveBeenCalledWith(expect.any(String), failure);
});
