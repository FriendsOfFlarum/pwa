/**
 * Have the service worker remove this device's push notifications that were read on the forum.
 */
export declare function requestRemoval(): void;
/**
 * While the forum is closed, only the next push can remove them, and it only lists the latest:
 * browsers don't allow a push that shows nothing, and asking the forum when one arrives would make the user look online.
 * So also do it when the forum comes to the front, and when notifications are read in it.
 */
export default function removeReadPushNotifications(): void;
