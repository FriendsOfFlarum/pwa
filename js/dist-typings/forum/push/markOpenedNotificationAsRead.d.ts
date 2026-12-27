/**
 * The link of a push notification says which forum notification it is about,
 * so opening it marks that one as read, as opening it from the list does.
 *
 * Call this before the forum mounts, to take the parameter out of the URL before the router reads it.
 */
export default function markOpenedNotificationAsRead(): void;
