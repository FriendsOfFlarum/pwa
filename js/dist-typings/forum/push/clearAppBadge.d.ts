/**
 * iOS does not fire `notificationclose` on dismissal, leaving the badge stale.
 * Clear it when the forum becomes visible, since the worker cannot detect dismissal.
 * When it is left, the worker counts those that arrived meanwhile. Earlier ones must not bring the badge back:
 * some can't be removed once read, such as those for private messages.
 * See https://github.com/FriendsOfFlarum/pwa/pull/34#issuecomment-6481424552.
 */
export default function clearAppBadge(): void;
