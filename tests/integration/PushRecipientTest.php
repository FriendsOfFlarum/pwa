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

use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Flarum\Extend\Formatter;
use Flarum\Http\UrlGenerator;
use Flarum\Locale\TranslatorInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\MailableInterface;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\PWA\FirebasePushSender;
use FoF\PWA\PushSender;
use FoF\PWA\Tests\fixtures\FakeWebPush;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\CloudMessage;
use Minishlink\WebPush\WebPush;
use PHPUnit\Framework\Attributes\Test;

class PushRecipientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-pwa');
        $this->setting('fof-pwa.vapid.public', 'test-public-key');
        $this->setting('fof-pwa.vapid.private', 'test-private-key');
        $this->setting('fof-pwa.firebaseConfig', '{}');

        // User 3 started a hidden discussion, so only they can see its title.
        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'author', 'email' => 'author@machine.local', 'is_email_confirmed' => 1, 'preferences' => json_encode(['locale' => 'de'])],
                ['id' => 4, 'username' => 'other', 'email' => 'other@machine.local', 'is_email_confirmed' => 1],
            ],
            'discussions' => [
                ['id' => 1, 'title' => 'Public discussion', 'slug' => 'public', 'user_id' => 1, 'comment_count' => 1, 'created_at' => '2026-01-01 00:00:00'],
                ['id' => 123, 'title' => 'Hidden discussion', 'slug' => 'hidden', 'user_id' => 3, 'comment_count' => 1, 'created_at' => '2026-01-01 00:00:00', 'hidden_at' => '2026-01-02 00:00:00'],
            ],
            'push_subscriptions' => [
                ['id' => 1, 'user_id' => 3, 'endpoint' => 'https://push.example/3', 'vapid_public_key' => 'test-public-key', 'keys' => '{}'],
                ['id' => 2, 'user_id' => 4, 'endpoint' => 'https://push.example/4', 'vapid_public_key' => 'test-public-key', 'keys' => '{}'],
            ],
            'firebase_push_subscriptions' => [
                ['id' => 1, 'user_id' => 3, 'token' => 'token-3'],
                ['id' => 2, 'user_id' => 4, 'token' => 'token-4'],
            ],
        ]);
    }

    #[Test]
    public function web_push_follows_each_recipient(): void
    {
        $webPush = new FakeWebPush();
        $sender = $this->app()->getContainer()->make(RecordingPushSender::class);
        $sender->webPush = $webPush;

        $this->withActorLocale(fn () => $sender->notify($this->blueprint(), [3, 4]));

        $author = json_decode($webPush->payloads['https://push.example/3'], true);
        $other = json_decode($webPush->payloads['https://push.example/4'], true);

        $this->assertSame('Subject in de', $author['title']);
        $this->assertSame('Subject in en', $other['title']);
        $this->assertStringContainsString('Hidden discussion', $author['content']);
        $this->assertStringNotContainsString('Hidden discussion', $other['content']);
    }

    #[Test]
    public function firebase_follows_each_recipient(): void
    {
        $sent = [];
        $messaging = $this->createStub(Messaging::class);
        $messaging->method('send')->willReturnCallback(function (CloudMessage $message) use (&$sent) {
            $data = $message->jsonSerialize();
            $sent[$data['token']] = $data['notification'];

            return [];
        });

        $container = $this->app()->getContainer();
        $container->instance(Messaging::class, $messaging);

        $this->withActorLocale(fn () => $container->make(FirebasePushSender::class)->notify($this->blueprint(), [3, 4]));

        $this->assertSame('Subject in de', $sent['token-3']['title']);
        $this->assertSame('Subject in en', $sent['token-4']['title']);
        $this->assertStringContainsString('Hidden discussion', $sent['token-3']['body']);
        $this->assertStringNotContainsString('Hidden discussion', $sent['token-4']['body']);
    }

    #[Test]
    public function relations_loaded_for_someone_else_are_not_used(): void
    {
        $this->extend((new Formatter())->render(function ($renderer, $context, string $xml) {
            return $context instanceof CommentPost && $context->relationLoaded('discussion')
                ? str_replace('See ', 'Loaded discussion ', $xml)
                : $xml;
        }));

        $blueprint = $this->blueprint();
        $blueprint->post->setRelation('discussion', new Discussion());

        $webPush = new FakeWebPush();
        $sender = $this->app()->getContainer()->make(RecordingPushSender::class);
        $sender->webPush = $webPush;
        $sender->notify($blueprint, [4]);

        $this->assertStringNotContainsString('Loaded discussion', json_decode($webPush->payloads['https://push.example/4'], true)['content']);
    }

    // A synchronous queue runs the job in the locale of whoever caused the notification.
    private function withActorLocale(callable $callback): void
    {
        $translator = $this->app()->getContainer()->make(TranslatorInterface::class);
        $translator->setLocale('fr');

        $callback();

        $this->assertSame('fr', $translator->getLocale());
    }

    private function blueprint(): RecipientBlueprint
    {
        $container = $this->app()->getContainer();
        $link = $container->make(UrlGenerator::class)->to('forum')->route('discussion', ['id' => 123]);

        $post = new CommentPost();
        $post->discussion_id = 1;
        $post->number = 2;
        $post->parsed_content = CommentPost::getFormatter()->parse("See $link");

        return new RecipientBlueprint($post);
    }
}

class RecordingPushSender extends PushSender
{
    public WebPush $webPush;

    protected function newWebPush(array $auth, array $options): WebPush
    {
        return $this->webPush;
    }
}

class RecipientBlueprint implements BlueprintInterface, MailableInterface
{
    public function __construct(public CommentPost $post)
    {
    }

    public function getFromUser(): ?User
    {
        return null;
    }

    public function getSubject(): ?AbstractModel
    {
        return $this->post;
    }

    public function getData(): mixed
    {
        return null;
    }

    public static function getType(): string
    {
        return 'pwaRecipientTest';
    }

    public static function getSubjectModel(): string
    {
        return Post::class;
    }

    public function getEmailViews(): array
    {
        return [];
    }

    public function getEmailSubject(TranslatorInterface $translator): string
    {
        return 'Subject in '.$translator->getLocale();
    }
}
