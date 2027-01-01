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

namespace FoF\PWA\Tests\integration;

use Carbon\Carbon;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\PWA\FirebasePushSender;
use FoF\PWA\Job\SendPushNotificationsJob;
use FoF\PWA\NotificationKey;
use FoF\PWA\PushSender;
use FoF\PWA\Tests\fixtures\FakeWebPush;
use FoF\PWA\Tests\fixtures\TestBlueprint;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Arr;
use Minishlink\WebPush\WebPush;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;

class PushSenderTest extends TestCase
{
    private const string ENDPOINT = 'https://fcm.googleapis.com/fcm/send/test-token';

    protected function setUp(): void
    {
        parent::setUp();
        $this->extension('fof-pwa');
        $this->setting('fof-pwa.vapid.public', 'test-public-key');
        $this->setting('fof-pwa.vapid.private', 'test-private-key');
    }

    #[Test]
    #[DataProvider('notificationIcons')]
    public function uses_the_app_icon_and_favicon(array $settings, ?string $expectedIcon, ?string $expectedBadge): void
    {
        foreach ($settings as $key => $value) {
            $this->setting($key, $value);
        }

        $container = $this->app()->getContainer();
        $payload = $container->make(PayloadPushSender::class)->payload();
        $assets = $container->make(Factory::class)->disk('flarum-assets');

        $this->assertSame($expectedIcon === null ? null : $assets->url($expectedIcon), $payload['icon'] ?? null);
        $this->assertSame($expectedBadge === null ? null : $assets->url($expectedBadge), $payload['badge'] ?? null);
    }

    public static function notificationIcons(): array
    {
        $appIcon = json_encode(['icon-192.png' => 'icon-192.png', 'icon-512.png' => 'icon-512.png', 'favicon.png' => 'app-favicon.png']);

        // A logo is rarely square, so it is never the icon.
        return [
            'app icon and favicon' => [['app_icon_paths' => $appIcon, 'favicon_path' => 'favicon.png'], 'icon-192.png', 'favicon.png'],
            'app icon only'        => [['app_icon_paths' => $appIcon], 'icon-192.png', 'app-favicon.png'],
            'favicon only'         => [['favicon_path' => 'favicon.png'], 'favicon.png', 'favicon.png'],
            'logo only'            => [['logo_path' => 'logo.png'], null, null],
            'nothing'              => [[], null, null],
        ];
    }

    #[Test]
    #[DataProvider('failures')]
    public function only_expired_subscriptions_are_deleted(?int $status, bool $deleted): void
    {
        $this->prepareDatabase(['push_subscriptions' => [$this->subscription(1, 1, self::ENDPOINT)]]);

        $this->notifyRecipients([1], new FakeWebPush([self::ENDPOINT => $status]));

        $this->assertSame($deleted ? 0 : 1, $this->database()->table('push_subscriptions')->count());
        if (!$deleted) {
            $this->assertNull($this->database()->table('push_subscriptions')->value('last_used'));
        }
    }

    public static function failures(): array
    {
        return [
            'connection failure' => [null, false],
            'unauthorized'       => [401, false],
            'forbidden'          => [403, false],
            'not found'          => [404, true],
            'gone'               => [410, true],
            'rate limited'       => [429, false],
            'service failure'    => [503, false],
        ];
    }

    #[Test]
    public function successful_delivery_updates_last_used(): void
    {
        $this->prepareDatabase(['push_subscriptions' => [$this->subscription(1, 1, self::ENDPOINT)]]);

        $this->notifyRecipients([1], new FakeWebPush());

        $this->assertNotNull($this->database()->table('push_subscriptions')->value('last_used'));
    }

    #[Test]
    public function successful_delivery_tolerates_a_subscription_deleted_in_the_meantime(): void
    {
        $this->prepareDatabase(['push_subscriptions' => [$this->subscription(1, 1, self::ENDPOINT)]]);

        $this->notifyRecipients([1], new FakeWebPush(beforeReports: fn () => $this->database()->table('push_subscriptions')->delete()));

        $this->assertSame(0, $this->database()->table('push_subscriptions')->count());
    }

    #[Test]
    public function sends_to_every_subscription_of_every_recipient(): void
    {
        $this->prepareRecipients();
        $webPush = new FakeWebPush();

        $this->notifyRecipients([2, 3, 4], $webPush);

        $this->assertEqualsCanonicalizing($this->endpoints([2, 3, 4]), $webPush->queued);
    }

    // Escaped, an emoji takes 12 bytes instead of 4, and push services limit the payload's size.
    #[Test]
    public function text_is_sent_unescaped(): void
    {
        $this->prepareRecipients();
        $webPush = new FakeWebPush();

        $this->notifyRecipients([2], $webPush, '漢字 😀');

        $this->assertStringContainsString('漢字 😀', $webPush->payloads[$this->endpoint(2, 1)]);
    }

    // Recording the outcome of a send used to cost a lookup and a write for
    // each subscription, and loading them a query for each recipient.
    #[Test]
    public function recording_deliveries_does_not_query_once_per_subscription(): void
    {
        $this->prepareRecipients();
        $this->prepareDatabase(['notifications' => array_map(
            fn (int $userId) => $this->notification($userId, 'postLiked', $userId, readAt: Carbon::now()->toDateTimeString(), createdAt: Carbon::now()->toDateTimeString()),
            [2, 3, 4]
        )]);
        [$expired, $failed] = [$this->endpoint(2, 1), $this->endpoint(3, 1)];

        $queries = $this->queriesDuring(fn () => $this->notifyRecipients([2, 3, 4], new FakeWebPush([$expired => 410, $failed => 503])));

        $this->assertSame([], $this->repeatedQueries($queries, 3), 'Queries were run once per recipient or subscription.');

        $rows = $this->database()->table('push_subscriptions')->get()->keyBy('endpoint');
        $this->assertArrayNotHasKey($expired, $rows->all(), 'The expired subscription should be deleted.');
        $this->assertNull($rows[$failed]->last_used, 'A failed delivery should not count as a use.');
        $this->assertCount(4, $rows->filter(fn ($row) => $row->last_used !== null), 'Every delivered subscription should be marked as used.');
    }

    /**
     * Three users with two subscriptions each.
     */
    private function prepareRecipients(): void
    {
        $users = [];
        $subscriptions = [];

        foreach ([2, 3, 4] as $userId) {
            $users[] = ['id' => $userId, 'username' => "user$userId", 'email' => "user$userId@machine.local", 'is_email_confirmed' => 1];

            foreach ([1, 2] as $device) {
                $subscriptions[] = $this->subscription($userId * 10 + $device, $userId, $this->endpoint($userId, $device));
            }
        }

        $this->prepareDatabase([User::class => $users, 'push_subscriptions' => $subscriptions]);
    }

    #[Test]
    public function a_queued_push_says_when_its_notification_was_raised_and_sent(): void
    {
        $raisedAt = Carbon::parse('2026-01-01 00:00:00');

        $this->assertSame(
            ['raisedAt' => $raisedAt->getTimestamp(), 'sentAt' => $raisedAt->getTimestamp() + 600],
            $this->timesOfPushQueued($raisedAt, fn (SendPushNotificationsJob $job) => unserialize(serialize($job)))
        );
    }

    #[Test]
    public function a_push_queued_before_the_update_is_still_sent(): void
    {
        $queuedAt = Carbon::parse('2026-01-01 00:00:00');

        $times = $this->timesOfPushQueued($queuedAt, function (SendPushNotificationsJob $job) {
            $values = $job->__serialize();
            $raisedAt = "\0".SendPushNotificationsJob::class."\0raisedAt";
            $this->assertArrayHasKey($raisedAt, $values);
            unset($values[$raisedAt]);

            $job = (new ReflectionClass(SendPushNotificationsJob::class))->newInstanceWithoutConstructor();
            $job->__unserialize($values);

            return $job;
        });

        // When it was raised isn't known.
        $this->assertSame(['raisedAt' => $queuedAt->getTimestamp() + 600, 'sentAt' => $queuedAt->getTimestamp() + 600], $times);
    }

    /**
     * @param callable(SendPushNotificationsJob): SendPushNotificationsJob $throughQueue
     */
    private function timesOfPushQueued(Carbon $queuedAt, callable $throughQueue): array
    {
        $this->prepareDatabase(['push_subscriptions' => [$this->subscription(1, 1, self::ENDPOINT)]]);
        $container = $this->app()->getContainer();
        $sender = $container->make(TestablePushSender::class);
        $sender->webPush = new FakeWebPush();
        $sender->content = 'Content';

        try {
            Carbon::setTestNow($queuedAt);
            $job = $throughQueue(new SendPushNotificationsJob(new TestBlueprint(), [1]));

            Carbon::setTestNow($queuedAt->clone()->addMinutes(10));
            $job->handle($sender, $container->make(FirebasePushSender::class));
        } finally {
            Carbon::setTestNow();
        }

        return Arr::only(json_decode($sender->webPush->payloads[self::ENDPOINT], true), ['raisedAt', 'sentAt']);
    }

    #[Test]
    public function a_push_says_which_notifications_its_recipient_read(): void
    {
        $this->prepareRecipients();
        $this->prepareDatabase(['notifications' => [
            $this->notification(2, 'postLiked', 5, readAt: '2026-01-10 09:00:00'),
            $this->notification(2, 'postLiked', 5, readAt: '2026-01-10 10:00:00'),
            $this->notification(2, 'postLiked', 6),
            $this->notification(2, 'postLiked', 7, readAt: '2025-12-20 10:00:00', createdAt: '2025-12-20 09:00:00'),
            // Read once the push was being sent, so it may be the one that the push is about.
            $this->notification(2, 'postLiked', 8, readAt: '2026-01-10 12:00:01'),
            $this->notification(3, 'postLiked', 9, readAt: '2026-01-10 11:00:00'),
        ]]);

        $payloads = $this->payloadsSentAt('2026-01-10 12:00:00', [2, 3, 4]);

        $this->assertSame([$this->signature(2, 'postLiked', 5) => 1768039200], $payloads[2]['read']);
        $this->assertSame([$this->signature(3, 'postLiked', 9) => 1768042800], $payloads[3]['read']);
        $this->assertArrayNotHasKey('read', $payloads[4]);
        // Marking all as read includes those about something the user can't see any more.
        $this->assertStringNotContainsString('postLiked', json_encode($payloads));
    }

    #[Test]
    public function a_push_only_lists_the_latest_reads_that_fit(): void
    {
        $this->prepareRecipients();
        $this->prepareDatabase(['notifications' => array_map(
            fn (int $i) => $this->notification(2, 'postLiked', $i, readAt: sprintf('2026-01-10 10:%02d:00', $i)),
            range(1, 40)
        )]);

        $short = $this->payloadsSentAt('2026-01-10 12:00:00', [2])[2]['read'];
        $long = $this->payloadsSentAt('2026-01-10 12:00:00', [2], str_repeat('a', 2500))[2]['read'];
        $full = $this->payloadsSentAt('2026-01-10 12:00:00', [2], str_repeat('a', 3500))[2];

        $this->assertSame(array_map(fn (int $i) => $this->signature(2, 'postLiked', $i), range(40, 11)), array_keys($short));
        $this->assertSame([$this->signature(2, 'postLiked', 40), $this->signature(2, 'postLiked', 39)], array_slice(array_keys($long), 0, 2));
        $this->assertLessThan(5, count($long));
        $this->assertArrayNotHasKey('read', $full);
    }

    /**
     * @return array<int, array<string, mixed>> by recipient
     */
    private function payloadsSentAt(string $time, array $userIds, string $content = 'Content'): array
    {
        $webPush = new FakeWebPush();
        Carbon::setTestNow($time);

        try {
            $this->notifyRecipients($userIds, $webPush, $content);
        } finally {
            Carbon::setTestNow();
        }

        return array_combine($userIds, array_map(fn (int $id) => json_decode($webPush->payloads[$this->endpoint($id, 1)], true), $userIds));
    }

    private function signature(int $userId, string $type, int $subjectId): string
    {
        $key = $this->app()->getContainer()->make(NotificationKey::class)->make(User::findOrFail($userId), $type, $subjectId);

        return substr($key, -32);
    }

    private function notification(int $userId, string $type, int $subjectId, ?string $readAt = null, string $createdAt = '2026-01-10 08:00:00'): array
    {
        return ['user_id' => $userId, 'type' => $type, 'subject_id' => $subjectId, 'read_at' => $readAt, 'created_at' => $createdAt];
    }

    private function subscription(int $id, int $userId, string $endpoint): array
    {
        return [
            'id'               => $id,
            'user_id'          => $userId,
            'endpoint'         => $endpoint,
            'vapid_public_key' => 'test-public-key',
            'keys'             => '{}',
            'last_used'        => null,
        ];
    }

    private function endpoint(int $userId, int $device): string
    {
        return self::ENDPOINT."-$userId-$device";
    }

    /**
     * @return string[]
     */
    private function endpoints(array $userIds): array
    {
        return array_merge(...array_map(fn (int $userId) => [$this->endpoint($userId, 1), $this->endpoint($userId, 2)], $userIds));
    }

    private function notifyRecipients(array $userIds, FakeWebPush $webPush, string $content = 'Content'): void
    {
        $sender = $this->app()->getContainer()->make(TestablePushSender::class);
        $sender->webPush = $webPush;
        $sender->content = $content;

        $sender->notify(new TestBlueprint(), $userIds);
    }

    /**
     * @return string[] the SQL run while the callback executed
     */
    private function queriesDuring(callable $callback): array
    {
        $queries = [];
        $listening = true;

        $this->app()->getContainer()->make(ConnectionInterface::class)
            ->listen(function ($query) use (&$queries, &$listening) {
                if ($listening) {
                    $queries[] = $query->sql;
                }
            });

        $callback();
        $listening = false;

        return $queries;
    }

    /**
     * @param string[] $queries
     *
     * @return array<string, int> the queries run at least $times times, with their counts
     */
    private function repeatedQueries(array $queries, int $times): array
    {
        // Lists of bound values vary in length between otherwise identical queries.
        $shapes = array_map(fn (string $sql) => preg_replace('/\bin \([?, ]+\)/i', 'in (?)', $sql), $queries);

        return array_filter(array_count_values($shapes), fn (int $count) => $count >= $times);
    }
}

class PayloadPushSender extends PushSender
{
    public function payload(): array
    {
        return $this->getPayload(new TestBlueprint(), new User());
    }
}

class TestablePushSender extends PushSender
{
    public FakeWebPush $webPush;
    public string $content;

    protected function newWebPush(array $auth, array $options): WebPush
    {
        return $this->webPush;
    }

    // What a notification says isn't under test here.
    protected function getPayload(BlueprintInterface $blueprint, User $recipient): array
    {
        return ['title' => 'Title', 'content' => $this->content, 'link' => 'https://example.com'];
    }
}
