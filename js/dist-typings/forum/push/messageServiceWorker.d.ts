/**
 * Ask fof/pwa's part of the service worker for something, where it can have shown push notifications.
 */
export default function messageServiceWorker(type: 'fof-pwa.removeReadNotifications' | 'fof-pwa.syncAppBadge', data?: {
    since?: number;
    visible?: boolean;
}): void;
