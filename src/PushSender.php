<?php

/*
 * This file is part of fof/pwa
 *
 * Copyright (c) 2021 Alexander Skvortsov.
 * Copyright (c) 2025 FriendsOfFlarum
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace FoF\PWA;

use Base64Url\Base64Url;
use Carbon\Carbon;
use ErrorException;
use Exception;
use Flarum\Forum\Branding\Branding;
use Flarum\Http\UrlGenerator;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Notification;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\PWA\Model\PushSubscription;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Minishlink\WebPush\Encryption;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Log\LoggerInterface;

class PushSender
{
    protected const int MAX_READ_LISTED = 30;

    /**
     * Since they were created rather than read, as there is an index for that.
     */
    protected const int READ_MAX_AGE_DAYS = 7;

    public function __construct(
        protected LoggerInterface $logger,
        protected SettingsRepositoryInterface $settings,
        protected UrlGenerator $url,
        protected NotificationBuilder $notifications,
        protected Branding $branding,
        protected NotificationKey $keys,
    ) {
    }

    /**
     * @param int|null $raisedAt when the notification was raised, if that was earlier
     *
     * @throws ErrorException
     * @throws Exception
     */
    public function notify(BlueprintInterface $blueprint, array $userIds = [], ?int $raisedAt = null): void
    {
        $sentAt = Carbon::now()->getTimestamp();
        $times = ['raisedAt' => $raisedAt ?? $sentAt, 'sentAt' => $sentAt];

        // The groups are needed to check what each user may see in the post.
        $users = User::whereHas('pushSubscriptions')->with(['pushSubscriptions', 'groups'])->whereIn('id', $userIds)->get()->all();

        $this->log('[PWA PUSH] Notification Type: '.$blueprint::getType());
        $this->log('[PWA PUSH] Sending for users with ids: '.json_encode(Arr::pluck($users, 'id')));

        $read = $this->readNotifications($users, $sentAt);
        $notifications = [];

        /** @var Collection<int, PushSubscription> $subscriptions */
        $subscriptions = new Collection();

        foreach ($users as $user) {
            if ($user->pushSubscriptions->isEmpty()) {
                continue;
            }

            $payload = $this->encode($this->getPayload($blueprint, $user) + $times, $read[$user->id] ?? []);

            foreach ($user->pushSubscriptions as $subscription) {
                $subscriptions->push($subscription);
                $notifications[] = [
                    'subscription' => Subscription::create([
                        'endpoint' => $subscription->endpoint,
                        'keys'     => $subscription->keys,
                    ]),
                    'payload' => $payload,
                ];
            }
        }

        $auth = [
            'VAPID' => [
                'subject'    => $this->url->to('forum')->base(),
                'publicKey'  => Util::url_encode($this->settings->get('fof-pwa.vapid.public')),
                'privateKey' => Util::url_encode($this->settings->get('fof-pwa.vapid.private')),
            ],
        ];

        // Safari web push seems to require that topic strings be a multiple of 4.
        // https://stackoverflow.com/questions/75685856/what-is-the-cause-of-badwebpushtopic-from-https-web-push-apple-com
        // As suggested, we Base64Url::encode, pad with 0s up to at least 32, and then trim down to exactly 32.
        $safariTopicLen = 32;
        $typeAndId = $blueprint->getType().strval($blueprint->getSubject()->id ?? -1);
        $topic = substr(str_pad(Base64Url::encode($typeAndId), $safariTopicLen, '0'), 0, $safariTopicLen);

        $this->log("[PWA PUSH] Attempting to send {$subscriptions->count()} notifications.\n\n");

        $webPush = $this->newWebPush($auth, [
            'topic' => $topic,
            'TTL'   => (int) $this->settings->get('fof-pwa.pushNotificationTtl'),
        ]);
        $webPush->setReuseVAPIDHeaders(true);
        $webPush->setAutomaticPadding(false);

        // send multiple notifications with payload
        foreach ($notifications as $notification) {
            $webPush->queueNotification(
                $notification['subscription'],
                $notification['payload']
            );
        }

        $delivered = [];
        $expired = [];

        $webPush->flushPooled(function (MessageSentReport $report) use (&$delivered, &$expired): void {
            if ($report->isSuccess()) {
                $delivered[] = $report->getEndpoint();
            } elseif ($report->isSubscriptionExpired()) {
                $expired[] = $report->getEndpoint();
            } else {
                $this->log("[PWA PUSH] Message failed to send for subscription {$report->getEndpoint()}: {$report->getReason()}");
            }
        });

        $this->recordDeliveries($subscriptions, $delivered, $expired);

        $this->log('[PWA PUSH] Sent '.count($delivered)." notifications successfully.\n\n");
    }

    /**
     * Push services limit the payload's size, so the earliest reads are left out if it gets too long.
     *
     * @param array<string, int> $read
     */
    protected function encode(array $payload, array $read): string
    {
        do {
            $json = json_encode($payload + ($read ? ['read' => $read] : []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } while (strlen($json) > Encryption::MAX_COMPATIBILITY_PAYLOAD_LENGTH && array_pop($read));

        return $json;
    }

    /**
     * The notifications each user read lately, on whichever device. Browsers don't allow a push that shows nothing,
     * so another device only learns of them from the next push, for its badge to leave them out.
     *
     * Only signatures are sent: marking all as read includes those about something the user can't see any more.
     *
     * @param User[] $users
     *
     * @return array<int, array<string, int>> when each was read, by user and NotificationKey::sign(), the last one first
     */
    protected function readNotifications(array $users, int $sentAt): array
    {
        $users = array_column($users, null, 'id');
        $read = [];

        Notification::query()
            ->whereIn('user_id', array_keys($users))
            ->whereNotNull('subject_id')
            ->where('created_at', '>=', Carbon::createFromTimestamp($sentAt)->subDays(self::READ_MAX_AGE_DAYS))
            // One read since may be what this push is about, and the device must not remove that.
            ->where('read_at', '<=', Carbon::createFromTimestamp($sentAt))
            ->select('user_id', 'type', 'subject_id')
            ->selectRaw('MAX(read_at) AS last_read_at')
            ->groupBy('user_id', 'type', 'subject_id')
            ->orderByRaw('MAX(read_at) DESC, MAX(id) DESC')
            ->groupLimit(self::MAX_READ_LISTED, 'user_id')
            ->toBase()
            ->get()
            ->each(function ($row) use ($users, &$read): void {
                $signature = $this->keys->sign($users[$row->user_id], $row->type, (string) $row->subject_id);
                $read[$row->user_id][$signature] = Carbon::parse($row->last_read_at)->getTimestamp();
            });

        return $read;
    }

    /**
     * Marks the subscriptions delivered to as used, and deletes those whose
     * endpoints the push service says have expired, in batches rather than a
     * query or two per subscription.
     *
     * @param Collection<int, PushSubscription> $subscriptions those sent to
     * @param string[]                          $delivered     endpoints delivered to
     * @param string[]                          $expired       endpoints that have expired
     */
    protected function recordDeliveries(Collection $subscriptions, array $delivered, array $expired): void
    {
        $delivered = array_flip($delivered);
        $used = $subscriptions->filter(fn (PushSubscription $subscription) => isset($delivered[$subscription->endpoint]))->modelKeys();
        $now = Carbon::now();

        // Chunked to stay within the database's limit on bound parameters.
        foreach (array_chunk($used, 1000) as $ids) {
            PushSubscription::query()->whereIn('id', $ids)->update(['last_used' => $now]);
        }

        // An expired endpoint is gone for every subscription that has it.
        foreach (array_chunk(array_unique($expired), 1000) as $endpoints) {
            PushSubscription::query()->whereIn('endpoint', $endpoints)->delete();
        }
    }

    /**
     * @throws ErrorException
     */
    protected function newWebPush(array $auth, array $options): WebPush
    {
        return new WebPush($auth, $options);
    }

    protected function getPayload(BlueprintInterface $blueprint, User $recipient): array
    {
        $message = $this->notifications->build($blueprint, $recipient);

        $payload = [
            'title'   => $message->title(),
            'content' => $message->body(),
            'link'    => $message->url(),
        ];

        if ($key = $this->getNotificationKey($blueprint, $recipient)) {
            // For the device to remove the push once the notification was read elsewhere.
            $payload['notification'] = $key;
            $payload['readUrl'] = $this->url->to('api')->route('fof-pwa.notifications.read.index');

            // For the forum to mark the notification as read when the push is opened.
            if ($this->isForumUrl($payload['link'])) {
                $parts = explode('#', $payload['link'], 2);
                $parts[0] .= (str_contains($parts[0], '?') ? '&' : '?').http_build_query(['pushNotification' => $key]);
                $payload['link'] = implode('#', $parts);
            }
        }

        // Without an uploaded favicon, core's comes from the app icon.
        $favicon = $this->branding->faviconUrl();

        if ($favicon) {
            $payload['badge'] = $favicon;
        }

        if ($icon = $this->branding->appIconUrls()['icon-192.png'] ?? $favicon) {
            $payload['icon'] = $icon;
        }

        return $payload;
    }

    /**
     * Extensions can link a push to another site, which must not get the key.
     */
    protected function isForumUrl(?string $url): bool
    {
        $base = $this->url->to('forum')->base();

        return $url !== null && str_starts_with($url, $base) && in_array($url[strlen($base)] ?? '', ['', '/', '?', '#'], true);
    }

    /**
     * Names the notification in the recipient's list that a push is about.
     */
    protected function getNotificationKey(BlueprintInterface $blueprint, User $recipient): ?string
    {
        $subjectId = $blueprint->getSubject()?->getAttribute('id');

        // Only alerts are in the notification list.
        if ($subjectId === null || !$blueprint instanceof AlertableInterface) {
            return null;
        }

        return $this->keys->make($recipient, $blueprint::getType(), $subjectId);
    }

    protected function log(string $message): void
    {
        if ($this->settings->get('fof-pwa.debug', false)) {
            $this->logger->info($message);
        }
    }
}
