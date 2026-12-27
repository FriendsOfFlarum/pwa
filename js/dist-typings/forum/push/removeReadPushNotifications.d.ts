/**
 * Have the service worker remove this device's push notifications that were read on the forum.
 */
export declare function requestRemoval(): void;
/**
 * Nothing can remove them while the forum is closed: browsers don't allow a push that shows nothing,
 * and asking the forum when another one arrives would make the user look online.
 * So do it when the forum comes to the front, and when notifications are read in it.
 */
export default function removeReadPushNotifications(): void;
