import { jest, beforeAll, beforeEach, test, expect } from '@jest/globals';

const request = jest.fn<(options: Record<string, unknown>) => Promise<unknown>>();
const user = { id: () => '2' };
const find = jest.fn(async (..._args: unknown[]) => user);
const session: { user: typeof user | null } = { user };
const redraw = jest.fn();

const notification = (type: string, subjectId: string | null) => ({
  contentType: () => type,
  data: { relationships: subjectId ? { subject: { data: { type: 'posts', id: subjectId } } } : {} },
  pushAttributes: jest.fn(),
});
let listed: ReturnType<typeof notification>[] = [];

jest.unstable_mockModule('flarum/forum/app', () => ({
  default: { request, session, forum: { attribute: () => 'https://forum.test/api' }, store: { all: () => listed, find } },
}));

const requestRemoval = jest.fn();
jest.unstable_mockModule(`${process.cwd()}/src/forum/push/removeReadPushNotifications`, () => ({ requestRemoval }));

const SIGNATURE = '0123456789abcdef0123456789abcdef';
const flush = () => new Promise((resolve) => setTimeout(resolve));
const currentUrl = () => window.location.pathname + window.location.search + window.location.hash;
let markOpenedNotificationAsRead: () => void;

beforeAll(async () => {
  Object.assign(window, { m: { redraw } });
  markOpenedNotificationAsRead = (await import(`${process.cwd()}/src/forum/push/markOpenedNotificationAsRead`)).default;
});

beforeEach(() => {
  jest.clearAllMocks();
  request.mockResolvedValue(null);
  session.user = user;
  listed = [];
});

test('opening a push notification marks its forum notification as read and updates the bell', async () => {
  const [match, otherSubject, otherType, noSubject] = (listed = [
    notification('postLiked', '12'),
    notification('postLiked', '13'),
    notification('postMentioned', '12'),
    notification('postLiked', null),
  ]);
  window.history.replaceState({ kept: true }, '', `/d/1/5?pushNotification=postLiked-12-${SIGNATURE}`);

  markOpenedNotificationAsRead();

  // Before the router reads it.
  expect(currentUrl()).toBe('/d/1/5');
  expect(window.history.state).toEqual({ kept: true });
  expect(request).toHaveBeenCalledWith(
    expect.objectContaining({
      method: 'POST',
      url: 'https://forum.test/api/pwa/notifications/read',
      body: { key: `postLiked-12-${SIGNATURE}` },
    })
  );

  await flush();
  expect(requestRemoval).toHaveBeenCalledTimes(1);
  expect(find).toHaveBeenCalledWith('users', '2', {}, expect.anything());
  expect(match.pushAttributes).toHaveBeenCalledWith({ isRead: true });
  for (const other of [otherSubject, otherType, noSubject]) expect(other.pushAttributes).not.toHaveBeenCalled();
  expect(redraw).toHaveBeenCalled();
});

test('a type with a hyphen is read whole, and the rest of the URL stays', async () => {
  const [match] = (listed = [notification('acme-thing', '7')]);
  window.history.replaceState(null, '', `/d/1?sort=new&pushNotification=acme-thing-7-${SIGNATURE}#end`);
  markOpenedNotificationAsRead();

  expect(currentUrl()).toBe('/d/1?sort=new#end');
  expect(request).toHaveBeenCalledWith(expect.objectContaining({ body: { key: `acme-thing-7-${SIGNATURE}` } }));

  await flush();
  expect(match.pushAttributes).toHaveBeenCalledWith({ isRead: true });
});

test('an ordinary page is left alone', () => {
  window.history.replaceState(null, '', '/d/1?a=b%20c');
  markOpenedNotificationAsRead();

  expect(currentUrl()).toBe('/d/1?a=b%20c');
  expect(request).not.toHaveBeenCalled();
});

test('a guest and a malformed link only get the URL cleaned', () => {
  session.user = null;
  window.history.replaceState(null, '', `/d/1?pushNotification=postLiked-12-${SIGNATURE}`);
  markOpenedNotificationAsRead();
  expect(currentUrl()).toBe('/d/1');

  session.user = user;
  window.history.replaceState(null, '', '/d/1?pushNotification=nonsense');
  markOpenedNotificationAsRead();
  expect(currentUrl()).toBe('/d/1');

  expect(request).not.toHaveBeenCalled();
});

test('a refused or failed request changes nothing', async () => {
  const [match] = (listed = [notification('postLiked', '12')]);
  request.mockRejectedValue(new Error('offline'));
  window.history.replaceState(null, '', `/d/1?pushNotification=postLiked-12-${SIGNATURE}`);
  markOpenedNotificationAsRead();
  await flush();

  expect(find).not.toHaveBeenCalled();
  expect(match.pushAttributes).not.toHaveBeenCalled();
});
