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

use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Http\UrlGenerator;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\PWA\PushSender;
use FoF\PWA\Tests\fixtures\FakeWebPush;
use Illuminate\Database\Eloquent\Builder;
use Minishlink\WebPush\WebPush;
use PHPUnit\Framework\Attributes\Test;

class DiscussionRenamedPushTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const string ENDPOINT = 'https://fcm.googleapis.com/fcm/send/author';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-pwa');
        $this->setting('fof-pwa.vapid.public', 'test-public-key');
        $this->setting('fof-pwa.vapid.private', 'test-private-key');
    }

    #[Test]
    public function the_author_is_told_the_new_title(): void
    {
        $payload = $this->renameWith(['notify_discussionRenamed_push' => true]);

        $this->assertNotNull($payload, 'No push was sent.');
        $this->assertSame('admin changed the title', $payload['title']);
        $this->assertSame('How to center a <div> & more', $payload['content']);

        // The post that says the discussion was renamed, as in the forum's own notification.
        $url = $this->app()->getContainer()->make(UrlGenerator::class)->to('forum')->route('discussion', ['id' => 1, 'near' => 2]);
        $this->assertSame("$url?pushNotification={$payload['notification']}", $payload['link']);
    }

    #[Test]
    public function it_is_off_by_default(): void
    {
        $this->assertNull($this->renameWith([]));
    }

    #[Test]
    public function an_author_who_can_no_longer_see_the_discussion_is_not_told(): void
    {
        // As when it was moved to a tag they have no access to.
        $this->extend((new Extend\ModelVisibility(Discussion::class))->scope(function (User $actor, Builder $query) {
            if ($actor->id === 2) {
                $query->whereRaw('1 = 0');
            }
        }));

        $this->assertNull($this->renameWith(['notify_discussionRenamed_push' => true]));
    }

    private function renameWith(array $preferences): ?array
    {
        $this->prepareDatabase([
            User::class => [
                $this->normalUser() + ['preferences' => json_encode($preferences)],
            ],
            'discussions' => [
                ['id' => 1, 'title' => 'Old title', 'slug' => 'old-title', 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 1, 'last_post_number' => 1, 'created_at' => '2026-01-01 00:00:00'],
            ],
            'posts' => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t>Hello</t>', 'created_at' => '2026-01-01 00:00:00'],
            ],
            'push_subscriptions' => [
                ['id' => 1, 'user_id' => 2, 'endpoint' => self::ENDPOINT, 'vapid_public_key' => 'test-public-key', 'keys' => '{}'],
            ],
        ]);

        $webPush = new FakeWebPush();
        $container = $this->app()->getContainer();
        $sender = $container->make(RenamePushSender::class);
        $sender->webPush = $webPush;
        $container->instance(PushSender::class, $sender);

        $response = $this->send($this->request('PATCH', '/api/discussions/1', [
            'authenticatedAs' => 1,
            'json'            => ['data' => ['type' => 'discussions', 'id' => '1', 'attributes' => ['title' => 'How to center a <div> & more']]],
        ]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $payload = $webPush->payloads[self::ENDPOINT] ?? null;

        return $payload === null ? null : json_decode($payload, true);
    }
}

class RenamePushSender extends PushSender
{
    public WebPush $webPush;

    protected function newWebPush(array $auth, array $options): WebPush
    {
        return $this->webPush;
    }
}
