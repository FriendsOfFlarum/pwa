import { afterEach, test, expect } from '@jest/globals';
import { usingAppleWebview } from '../../src/forum/native/appleWebView';

const handler = { postMessage() {} };

afterEach(() => {
  delete window.webkit;
});

test('an ordinary browser is not the native app', () => {
  expect(usingAppleWebview()).toBe(false);
});

test("another iOS browser's own message handlers are not the native app", () => {
  window.webkit = { messageHandlers: { someBrowserHandler: handler } as any };

  expect(usingAppleWebview()).toBe(false);
});

test("the native app's push handlers are detected", () => {
  window.webkit = { messageHandlers: { 'push-permission-request': handler, 'push-token': handler } };

  expect(usingAppleWebview()).toBe(true);
});
