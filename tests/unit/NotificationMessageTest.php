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

namespace FoF\PWA\Tests\unit;

use Flarum\Testing\unit\TestCase;
use FoF\PWA\NotificationMessage;
use PHPUnit\Framework\Attributes\Test;

class NotificationMessageTest extends TestCase
{
    #[Test]
    public function a_title_keeps_what_happened_after_a_long_name(): void
    {
        $title = 'AlexanderTheGreatOfMacedonia replied to your post in Weekly off-topic thread';

        $this->assertSame($title, (new NotificationMessage($title, ''))->title());
    }

    #[Test]
    public function a_title_is_plain_text_and_a_body_is_html(): void
    {
        $message = new NotificationMessage('Bob mentioned you in Why is x<y & <div> &amp; slow', '<p>Because x &lt; y</p>');

        $this->assertSame('Bob mentioned you in Why is x<y & <div> &amp; slow', $message->title());
        $this->assertSame('Because x < y', $message->body());
    }

    #[Test]
    public function a_very_long_title_is_cut(): void
    {
        $this->assertSame(str_repeat('漢', 100).'...', (new NotificationMessage(str_repeat('漢', 150), ''))->title());
    }
}
