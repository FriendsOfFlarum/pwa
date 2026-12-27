import app from 'flarum/forum/app';
import type Notification from 'flarum/common/models/Notification';
import { requestRemoval } from './removeReadPushNotifications';

const PARAM = 'pushNotification';

/**
 * The link of a push notification says which forum notification it is about,
 * so opening it marks that one as read, as opening it from the list does.
 *
 * Call this before the forum mounts, to take the parameter out of the URL before the router reads it.
 */
export default function markOpenedNotificationAsRead(): void {
  const url = new URL(window.location.href);
  // The last part is a signature, which the forum checks.
  const [key, type, subjectId] = url.searchParams.get(PARAM)?.match(/^(.+)-(\d+)-[0-9a-f]+$/) ?? [];

  if (!url.searchParams.has(PARAM)) return;

  // Copied links and reloads must not carry it.
  url.searchParams.delete(PARAM);
  window.history.replaceState(window.history.state, '', url);

  if (!key || !app.session.user) return;

  app
    .request<void>({
      method: 'POST',
      url: `${app.forum.attribute<string>('apiUrl')}/pwa/notifications/read`,
      body: { key },
      // Refused if the push was for another account. The post still opened, so there is nothing to tell the user.
      errorHandler: () => {},
    })
    .then(() => {
      // Other pushes can be about the same notification, such as more likes of the post.
      requestRemoval();

      // The list may have loaded in the meantime.
      app.store
        .all<Notification>('notifications')
        .filter((notification) => {
          const subject = notification.data.relationships?.subject?.data;

          return notification.contentType() === type && !!subject && 'id' in subject && subject.id === subjectId;
        })
        .forEach((notification) => notification.pushAttributes({ isRead: true }));

      // Extensions can count notifications their own way, so ask for the user rather than working the counts out.
      return app.store.find('users', app.session.user!.id()!, {}, { errorHandler: () => {} });
    })
    .then(() => m.redraw())
    .catch(() => {});
}
