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
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Blueprint\DiscussionRenamedBlueprint;
use Flarum\Post\DiscussionRenamedPost;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\PWA\FirebasePushSender;
use FoF\PWA\Tests\fixtures\TestBlueprint;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\AuthenticationError;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\SenderIdMismatch;
use Kreait\Firebase\Messaging\CloudMessage;
use PHPUnit\Framework\Attributes\Test;
use Throwable;

class FirebasePushSenderTest extends TestCase
{
    private ?array $lastNotification = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-pwa');
        $this->setting('fof-pwa.firebaseConfig', '{}');

        $users = [];
        $subscriptions = [];

        foreach ([2, 3, 4] as $userId) {
            $users[] = ['id' => $userId, 'username' => "user$userId", 'email' => "user$userId@machine.local", 'is_email_confirmed' => 1];
            $subscriptions[] = ['id' => $userId, 'user_id' => $userId, 'token' => "token-$userId"];
        }

        $this->prepareDatabase([User::class => $users, 'firebase_push_subscriptions' => $subscriptions]);
    }

    #[Test]
    public function a_failed_send_does_not_stop_the_others(): void
    {
        $sent = $this->notify(['token-2' => new InvalidMessage('Message is missing a required field')]);

        $this->assertSame(['token-3', 'token-4'], $sent);
        $this->assertSame(3, $this->database()->table('firebase_push_subscriptions')->count());
    }

    #[Test]
    public function tokens_firebase_cannot_deliver_to_are_deleted(): void
    {
        $sent = $this->notify([
            'token-2' => new NotFound('Requested entity was not found.'),
            'token-3' => new InvalidMessage('The registration token is not a valid FCM registration token'),
        ]);

        $this->assertSame(['token-4'], $sent);
        $this->assertSame(['token-4'], $this->database()->table('firebase_push_subscriptions')->pluck('token')->all());
    }

    #[Test]
    public function tokens_of_another_firebase_project_are_kept(): void
    {
        $sent = $this->notify(['token-2' => new SenderIdMismatch('SenderId mismatch')]);

        $this->assertSame(['token-3', 'token-4'], $sent);
        $this->assertSame(3, $this->database()->table('firebase_push_subscriptions')->count());
    }

    #[Test]
    public function tokens_are_kept_when_firebase_refuses_the_credentials(): void
    {
        $sent = $this->notify(['token-2' => new AuthenticationError('Request had invalid authentication credentials. Expected OAuth 2 access token, login cookie or other valid authentication credential.')]);

        $this->assertSame(['token-3', 'token-4'], $sent);
        $this->assertSame(3, $this->database()->table('firebase_push_subscriptions')->count());
    }

    #[Test]
    public function a_renamed_discussion_is_described_as_written(): void
    {
        $this->app();

        $post = new DiscussionRenamedPost();
        $post->number = 2;
        $post->setRelation('user', (new User())->forceFill(['username' => 'A <b> & C']));
        $post->setRelation('discussion', (new Discussion())->forceFill(['id' => 1, 'title' => 'How to center a <div> & more']));

        $this->notify([], new DiscussionRenamedBlueprint($post));

        $this->assertSame(['title' => 'A <b> & C changed the title', 'body' => 'How to center a <div> & more'], $this->lastNotification);
    }

    /**
     * @param array<string, Throwable> $failures what sending to each token throws
     *
     * @return string[] the tokens sent to
     */
    private function notify(array $failures, BlueprintInterface $blueprint = new TestBlueprint()): array
    {
        $sent = [];
        $messaging = $this->createStub(Messaging::class);
        $messaging->method('send')->willReturnCallback(function (CloudMessage $message) use (&$sent, $failures) {
            $token = $message->jsonSerialize()['token'];

            if (isset($failures[$token])) {
                throw $failures[$token];
            }

            $sent[] = $token;
            $this->lastNotification = json_decode(json_encode($message), true)['notification'];

            return [];
        });

        $container = $this->app()->getContainer();
        $container->instance(Messaging::class, $messaging);
        $container->make(FirebasePushSender::class)->notify($blueprint, [2, 3, 4]);

        return $sent;
    }
}
