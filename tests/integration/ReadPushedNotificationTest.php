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
use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Flarum\Http\UrlGenerator;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Blueprint\DiscussionRenamedBlueprint;
use Flarum\Notification\Notification;
use Flarum\Post\DiscussionRenamedPost;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\PWA\FirebasePushSender;
use FoF\PWA\Job\SendPushNotificationsJob;
use FoF\PWA\NotificationBuilder;
use FoF\PWA\NotificationKey;
use FoF\PWA\NotificationMessage;
use FoF\PWA\PushSender;
use FoF\PWA\Tests\fixtures\FakeWebPush;
use FoF\PWA\Tests\fixtures\TestBlueprint;
use Minishlink\WebPush\WebPush;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class ReadPushedNotificationTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-pwa');
        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'other', 'email' => 'other@machine.local', 'is_email_confirmed' => 1],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'One', 'created_at' => Carbon::now(), 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 1],
                ['id' => 2, 'title' => 'Two', 'created_at' => Carbon::now(), 'user_id' => 2, 'first_post_id' => 2, 'comment_count' => 1],
                ['id' => 7, 'title' => 'Seven', 'created_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 7, 'comment_count' => 1],
            ],
            Post::class => [
                ['id' => 1, 'number' => 1, 'discussion_id' => 1, 'created_at' => Carbon::now(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t>One</t>'],
                ['id' => 2, 'number' => 1, 'discussion_id' => 2, 'created_at' => Carbon::now(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t>Two</t>'],
                ['id' => 7, 'number' => 1, 'discussion_id' => 7, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t>Seven</t>'],
            ],
            Notification::class => [
                $this->notification(1, 2, 1, 1),
                $this->notification(2, 2, 1, 3),
                $this->notification(3, 2, 2, 1),
                $this->notification(4, 3, 1, 1),
            ],
        ]);
    }

    #[Test]
    public function marks_the_notifications_about_the_subject_as_read(): void
    {
        $response = $this->read($this->key(1), 2);

        $this->assertSame(204, $response->getStatusCode());
        // The other subject and the other user's notification are left alone.
        $this->assertSame([3, 4], $this->unread());
    }

    #[Test]
    public function an_already_read_notification_keeps_its_read_time(): void
    {
        $this->app();
        $readAt = '2026-01-01 00:00:00';
        Notification::query()->whereIn('id', [1, 2])->update(['read_at' => $readAt]);

        $this->assertSame(204, $this->read($this->key(1), 2)->getStatusCode());
        $this->assertSame($readAt, Notification::query()->find(1)->read_at->toDateTimeString());
    }

    #[Test]
    public function marks_nothing_without_a_match(): void
    {
        $this->assertSame(204, $this->read($this->key(1, type: 'postLiked'), 2)->getStatusCode());
        $this->assertSame(204, $this->read($this->key(99), 2)->getStatusCode());
        $this->assertSame([1, 2, 3, 4], $this->unread());
    }

    #[Test]
    public function a_key_for_another_user_is_refused(): void
    {
        $this->assertSame(403, $this->read($this->key(1, 3), 2)->getStatusCode());
        $this->assertSame([1, 2, 3, 4], $this->unread());
    }

    #[Test]
    #[DataProvider('forged')]
    public function a_key_the_forum_did_not_make_is_refused(mixed $key): void
    {
        $this->assertSame(403, $this->read($key, 2)->getStatusCode());
        $this->assertSame([], $this->listRead([$key]));
        $this->assertSame([1, 2, 3, 4], $this->unread());
    }

    public static function forged(): array
    {
        $signature = str_repeat('0', 32);

        return [
            'nothing given'   => [null],
            'unsigned'        => ['discussionRenamed-1'],
            'wrong signature' => ["discussionRenamed-1-$signature"],
            'out of range'    => ["discussionRenamed-2147483648-$signature"],
            'array'           => [['discussionRenamed-1']],
        ];
    }

    #[Test]
    public function a_signature_only_fits_its_own_notification(): void
    {
        $signature = substr($this->key(1), -32);

        $this->assertSame(403, $this->read("discussionRenamed-2-$signature", 2)->getStatusCode());
        $this->assertSame([1, 2, 3, 4], $this->unread());
    }

    #[Test]
    public function no_key_is_valid_without_a_secret(): void
    {
        $this->setting('fof-pwa.vapid.private', '');

        $this->assertSame(403, $this->read($this->key(1), 2)->getStatusCode());
    }

    #[Test]
    public function an_id_beyond_the_column_matches_nothing(): void
    {
        foreach (['2147483648', '99999999999999999999'] as $id) {
            $this->assertContains($this->read($this->key($id), 2)->getStatusCode(), [204, 403]);
            $this->assertSame([], $this->listRead([$this->key($id)]));
        }
    }

    #[Test]
    public function guests_are_refused(): void
    {
        $key = $this->key(1);
        // Without a token, core refuses the request before it gets to the controller.
        $request = $this->requestWithCsrfToken($this->request('POST', '/api/pwa/notifications/read', ['json' => ['key' => $key]]));

        $this->assertSame(401, $this->send($request)->getStatusCode());
        $this->assertSame([1, 2, 3, 4], $this->unread());
    }

    #[Test]
    public function lists_when_the_shown_pushes_were_read(): void
    {
        [$one, $two] = [$this->key(1), $this->key(2)];
        $readAt = Carbon::parse('2026-01-02 03:04:05');
        Notification::query()->where('id', 3)->update(['read_at' => $readAt]);

        // Another user's notification doesn't matter, nor does one without a record count as read.
        $this->assertSame(
            [$two => ['readAt' => $readAt->getTimestamp(), 'unread' => false]],
            $this->listRead([$one, $two, $two, $this->key(99), $this->key(2, type: 'postLiked'), $this->key(2, 3)])
        );
    }

    #[Test]
    public function a_newer_unread_notification_does_not_keep_the_read_ones(): void
    {
        $key = $this->key(1);
        $readAt = Carbon::parse('2026-01-02 03:04:05');
        Notification::query()->where('id', 1)->update(['read_at' => $readAt]);

        // The one with id 2 is unread. The device tells their pushes apart by when they were sent.
        $this->assertSame([$key => ['readAt' => $readAt->getTimestamp(), 'unread' => true]], $this->listRead([$key]));
    }

    #[Test]
    public function a_push_that_was_queued_during_a_read_can_be_told_from_a_read_one(): void
    {
        $this->setting('fof-pwa.vapid.public', 'test-public-key');
        $this->setting('fof-pwa.vapid.private', 'test-private-key');
        $this->prepareDatabase(['push_subscriptions' => [
            ['id' => 1, 'user_id' => 2, 'endpoint' => 'https://fcm.googleapis.com/fcm/send/2', 'vapid_public_key' => 'test-public-key', 'keys' => '{}'],
        ]]);
        $container = $this->app()->getContainer();
        $sender = $container->make(PublicPayloadPushSender::class);
        $sender->webPush = new FakeWebPush();
        $raisedAt = Carbon::now()->startOfSecond();

        try {
            Carbon::setTestNow($raisedAt);
            $job = new SendPushNotificationsJob($this->renamed(), [2]);

            // This reads the earlier ones, as the new one has no record yet.
            Carbon::setTestNow($raisedAt->clone()->addMinute());
            $this->read($this->key(1), 2);

            Carbon::setTestNow($raisedAt->clone()->addMinutes(2));
            Notification::query()->insert($this->notification(5, 2, 1, 1));
            $job->handle($sender, $container->make(FirebasePushSender::class));

            $push = json_decode(current($sender->webPush->payloads), true);
            $read = $this->listRead([$push['notification']])[$push['notification']];
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame($raisedAt->getTimestamp(), $push['raisedAt']);
        $this->assertSame($raisedAt->getTimestamp() + 60, $read['readAt']);
        $this->assertSame($raisedAt->getTimestamp() + 120, $push['sentAt']);
        $this->assertTrue($read['unread']);
    }

    #[Test]
    public function a_withdrawn_notification_covers_the_push_sent_for_it(): void
    {
        $key = $this->key(7);
        $createdAt = Carbon::parse('2026-01-02 03:04:05');
        Notification::query()->insert(['is_deleted' => true, 'created_at' => $createdAt] + $this->notification(5, 2, 7, 1));

        $read = $this->listRead([$key])[$key];

        $this->assertFalse($read['unread']);
        $this->assertGreaterThan($createdAt->getTimestamp(), $read['readAt']);
        $this->assertLessThanOrEqual($createdAt->getTimestamp() + 60, $read['readAt']);

        // Which of the two the push was about isn't known.
        Notification::query()->insert(['created_at' => $createdAt->clone()->addMinute()] + $this->notification(6, 2, 7, 3));

        $this->assertSame([], $this->listRead([$key]));
    }

    #[Test]
    public function nothing_is_said_about_a_subject_the_user_lost_access_to(): void
    {
        $key = $this->key(7);
        Notification::query()->insert(['is_deleted' => true] + $this->notification(5, 2, 7, 1));
        Notification::query()->insert(['read_at' => Carbon::now()] + $this->notification(6, 2, 7, 3));
        $this->assertArrayHasKey($key, $this->listRead([$key]));

        Discussion::query()->where('id', 7)->update(['is_private' => true]);

        $this->assertSame([], $this->listRead([$key]));
    }

    #[Test]
    public function lists_nothing_for_odd_keys(): void
    {
        $this->assertSame([], $this->listRead([]));
        $this->assertSame([], $this->listRead(['nonsense', '-1', 'discussionRenamed-', [$this->key(1)]]));
        $this->assertSame([], $this->listRead($this->key(1)));
    }

    #[Test]
    public function guests_cannot_list(): void
    {
        $response = $this->send($this->request('GET', '/api/pwa/notifications/read')->withQueryParams(['keys' => [$this->key(1)]]));

        $this->assertSame(401, $response->getStatusCode());
    }

    #[Test]
    public function the_push_link_names_its_notification(): void
    {
        $this->app();
        $payload = $this->payload($this->renamed());
        $link = $payload['link'];

        $this->assertStringStartsWith('/d/1', parse_url($link, PHP_URL_PATH));
        $this->assertSame('pushNotification='.$this->key(1), parse_url($link, PHP_URL_QUERY));
        $this->assertSame($this->key(1), $payload['notification']);
        $this->assertStringEndsWith('/api/pwa/notifications/read', $payload['readUrl']);
    }

    #[Test]
    public function the_push_link_keeps_its_query_and_fragment(): void
    {
        $payload = $this->payloadLinkingTo($this->base().'/d/1?a=b#end');

        $this->assertSame($this->base()."/d/1?a=b&pushNotification={$payload['notification']}#end", $payload['link']);
    }

    #[Test]
    public function the_forum_home_page_gets_the_key(): void
    {
        $payload = $this->payloadLinkingTo($this->base());

        $this->assertSame($this->base()."?pushNotification={$payload['notification']}", $payload['link']);
    }

    #[Test]
    public function a_link_to_another_site_does_not_get_the_key(): void
    {
        foreach (['https://example.com/a?b=c', $this->base().'.example.com/', $this->base().'@example.com/'] as $link) {
            $payload = $this->payloadLinkingTo($link);

            $this->assertSame($link, $payload['link']);
            // The device can still remove the push.
            $this->assertSame($this->key(1, type: 'pwaTest'), $payload['notification']);
        }
    }

    #[Test]
    public function a_push_without_a_listed_notification_keeps_a_plain_link(): void
    {
        $this->app();

        $withoutSubject = new class() extends TestBlueprint implements AlertableInterface {
        };
        $notAlertable = new class() extends TestBlueprint {
            public function getSubject(): ?AbstractModel
            {
                return Discussion::query()->find(1);
            }
        };

        foreach ([$withoutSubject, $notAlertable] as $blueprint) {
            $payload = $this->payload($blueprint);

            $this->assertNull(parse_url($payload['link'], PHP_URL_QUERY));
            $this->assertArrayNotHasKey('notification', $payload);
        }
    }

    private function renamed(): DiscussionRenamedBlueprint
    {
        $post = new DiscussionRenamedPost();
        $post->user_id = 1;
        $post->content = ['Old', 'New'];
        $post->number = 2;
        $post->setRelation('user', User::query()->find(1));
        $post->setRelation('discussion', Discussion::query()->find(1));

        return new DiscussionRenamedBlueprint($post);
    }

    private function base(): string
    {
        return $this->app()->getContainer()->make(UrlGenerator::class)->to('forum')->base();
    }

    private function payloadLinkingTo(string $link): array
    {
        $builder = $this->createStub(NotificationBuilder::class);
        $builder->method('build')->willReturn(new NotificationMessage('Title', 'Body', $link));
        $this->app()->getContainer()->instance(NotificationBuilder::class, $builder);

        return $this->payload(new class() extends TestBlueprint implements AlertableInterface {
            public function getSubject(): ?AbstractModel
            {
                return Discussion::query()->find(1);
            }
        });
    }

    private function payload(BlueprintInterface $blueprint): array
    {
        return $this->app()->getContainer()->make(PublicPayloadPushSender::class)->payload($blueprint);
    }

    private function listRead(array|string $keys): array
    {
        $response = $this->send(
            $this->request('GET', '/api/pwa/notifications/read', ['authenticatedAs' => 2])->withQueryParams(['keys' => $keys])
        );

        $this->assertSame(200, $response->getStatusCode());

        return json_decode($response->getBody()->getContents(), true)['read'];
    }

    private function key(int|string $subjectId, int $userId = 2, string $type = 'discussionRenamed'): string
    {
        $keys = $this->app()->getContainer()->make(NotificationKey::class);

        return $keys->make(User::query()->find($userId), $type, $subjectId);
    }

    private function read(mixed $key, int $userId): ResponseInterface
    {
        return $this->send($this->request('POST', '/api/pwa/notifications/read', [
            'authenticatedAs' => $userId,
            'json'            => ['key' => $key],
        ]));
    }

    /**
     * @return int[]
     */
    private function unread(): array
    {
        return Notification::query()->whereNull('read_at')->orderBy('id')->pluck('id')->all();
    }

    private function notification(int $id, int $userId, int $subjectId, int $fromUserId): array
    {
        return [
            'id'           => $id,
            'user_id'      => $userId,
            'from_user_id' => $fromUserId,
            'type'         => 'discussionRenamed',
            'subject_id'   => $subjectId,
            'created_at'   => Carbon::now(),
        ];
    }
}

class PublicPayloadPushSender extends PushSender
{
    public WebPush $webPush;

    protected function newWebPush(array $auth, array $options): WebPush
    {
        return $this->webPush;
    }

    public function payload(BlueprintInterface $blueprint): array
    {
        return $this->getPayload($blueprint, User::query()->find(2));
    }
}
