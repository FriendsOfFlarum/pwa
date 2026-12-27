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

use Flarum\Http\UrlGenerator;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\Notification\MessageReceivedBlueprint;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\PWA\NotificationBuilder;
use PHPUnit\Framework\Attributes\Test;

class MessageNotificationLinkTest extends TestCase
{
    #[Test]
    public function private_message_links_to_the_message_in_its_conversation(): void
    {
        $this->extension('flarum-messages', 'fof-pwa');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'sender', 'email' => 'sender@machine.local', 'is_email_confirmed' => 1],
            ],
            'dialogs' => [
                ['id' => 12, 'type' => 'direct', 'first_message_id' => 345, 'last_message_id' => 345],
            ],
            'dialog_messages' => [
                ['id' => 345, 'dialog_id' => 12, 'user_id' => 3, 'number' => 7, 'content' => '<t>Hello</t>', 'created_at' => '2026-01-01 00:00:00'],
            ],
            'dialog_user' => [
                ['dialog_id' => 12, 'user_id' => 1, 'joined_at' => '2026-01-01 00:00:00'],
                ['dialog_id' => 12, 'user_id' => 3, 'joined_at' => '2026-01-01 00:00:00'],
            ],
        ]);

        $container = $this->app()->getContainer();
        $blueprint = new MessageReceivedBlueprint(DialogMessage::query()->findOrFail(345));

        $message = $container->make(NotificationBuilder::class)->build($blueprint, User::query()->findOrFail(1));

        $this->assertSame($container->make(UrlGenerator::class)->to('forum')->base().'/messages/dialog/12/7', $message->url());
    }
}
