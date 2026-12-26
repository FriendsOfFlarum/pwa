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
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Blueprint\DiscussionRenamedBlueprint;
use Flarum\Notification\Notification;
use Flarum\Post\DiscussionRenamedPost;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\PWA\PushSender;
use FoF\PWA\Tests\fixtures\TestBlueprint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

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
            ],
            Post::class => [
                ['id' => 1, 'number' => 1, 'discussion_id' => 1, 'created_at' => Carbon::now(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t>One</t>'],
                ['id' => 2, 'number' => 1, 'discussion_id' => 2, 'created_at' => Carbon::now(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t>Two</t>'],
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
        $response = $this->read(['type' => 'discussionRenamed', 'subjectId' => '1'], 2);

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

        $this->assertSame(204, $this->read(['type' => 'discussionRenamed', 'subjectId' => '1'], 2)->getStatusCode());
        $this->assertSame($readAt, Notification::query()->find(1)->read_at->toDateTimeString());
    }

    #[Test]
    #[DataProvider('unmatched')]
    public function marks_nothing_without_a_match(array $body): void
    {
        $this->assertSame(204, $this->read($body, 2)->getStatusCode());
        $this->assertSame([1, 2, 3, 4], $this->unread());
    }

    public static function unmatched(): array
    {
        return [
            'nothing given'   => [[]],
            'another type'    => [['type' => 'postLiked', 'subjectId' => '1']],
            'another subject' => [['type' => 'discussionRenamed', 'subjectId' => '99']],
            'arrays'          => [['type' => ['discussionRenamed'], 'subjectId' => ['1']]],
            'not an id'       => [['type' => 'discussionRenamed', 'subjectId' => '1 or 1=1']],
        ];
    }

    #[Test]
    public function guests_are_refused(): void
    {
        $this->assertContains($this->read(['type' => 'discussionRenamed', 'subjectId' => '1'])->getStatusCode(), [400, 401, 403]);
        $this->assertSame([1, 2, 3, 4], $this->unread());
    }

    #[Test]
    public function the_push_link_names_its_notification(): void
    {
        $this->app();
        $post = new DiscussionRenamedPost();
        $post->user_id = 1;
        $post->content = ['Old', 'New'];
        $post->number = 2;
        $post->setRelation('user', User::query()->find(1));
        $post->setRelation('discussion', Discussion::query()->find(1));

        $link = $this->link(new DiscussionRenamedBlueprint($post));

        $this->assertStringStartsWith('/d/1', parse_url($link, PHP_URL_PATH));
        $this->assertSame('pushNotification=discussionRenamed-1', parse_url($link, PHP_URL_QUERY));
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

        $this->assertNull(parse_url($this->link($withoutSubject), PHP_URL_QUERY));
        $this->assertNull(parse_url($this->link($notAlertable), PHP_URL_QUERY));
    }

    private function link(BlueprintInterface $blueprint): string
    {
        return $this->app()->getContainer()->make(LinkPushSender::class)->link($blueprint);
    }

    private function read(array $body, ?int $userId = null)
    {
        return $this->send($this->request('POST', '/api/pwa/notifications/read', array_filter([
            'authenticatedAs' => $userId,
            'json'            => $body,
        ], fn ($value) => $value !== null)));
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

class LinkPushSender extends PushSender
{
    public function link(BlueprintInterface $blueprint): string
    {
        return $this->getPayload($blueprint, User::query()->find(2))['link'];
    }
}
