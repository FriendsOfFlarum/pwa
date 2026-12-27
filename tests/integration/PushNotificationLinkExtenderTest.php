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
use Flarum\Http\UrlGenerator;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\PWA\Extend\PushNotification;
use FoF\PWA\NotificationBuilder;
use FoF\PWA\Tests\fixtures\TestBlueprint;
use PHPUnit\Framework\Attributes\Test;

class PushNotificationLinkExtenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-pwa');
    }

    #[Test]
    public function an_unknown_subject_links_to_the_home_page(): void
    {
        $this->assertSame($this->home(), $this->link(new TestBlueprint()));
    }

    #[Test]
    public function a_callback_gets_the_blueprint_and_recipient(): void
    {
        $this->extend((new PushNotification())->link(
            TestBlueprint::class,
            fn (TestBlueprint $blueprint, User $recipient) => 'https://example.com/'.$blueprint::getType()."/$recipient->id"
        ));

        $this->assertSame('https://example.com/pwaTest/1', $this->link(new TestBlueprint()));
    }

    #[Test]
    public function an_invokable_class_is_resolved_through_the_container(): void
    {
        $this->extend((new PushNotification())->link(TestBlueprint::class, InvokableLink::class));

        $this->assertSame($this->home().'/custom', $this->link(new TestBlueprint()));
    }

    #[Test]
    public function null_falls_back_to_the_default(): void
    {
        $this->extend((new PushNotification())->link(DiscussionBlueprint::class, fn () => null));

        $this->assertSame($this->home().'/d/5', $this->link(new DiscussionBlueprint()));
    }

    #[Test]
    public function the_default_can_be_replaced(): void
    {
        $this->extend((new PushNotification())->link(DiscussionBlueprint::class, fn () => 'https://example.com'));

        $this->assertSame('https://example.com', $this->link(new DiscussionBlueprint()));
    }

    #[Test]
    public function the_last_callback_to_return_a_url_wins(): void
    {
        $this->extend(
            (new PushNotification())->link(TestBlueprint::class, fn () => 'https://example.com/first'),
            (new PushNotification())
                ->link(TestBlueprint::class, fn () => 'https://example.com/second')
                ->link(TestBlueprint::class, fn () => null)
        );

        $this->assertSame('https://example.com/second', $this->link(new TestBlueprint()));
    }

    #[Test]
    public function other_types_keep_their_link(): void
    {
        $this->extend((new PushNotification())->link(TestBlueprint::class, fn () => 'https://example.com'));

        $this->assertSame($this->home(), $this->link(new OtherBlueprint()));
    }

    private function link(TestBlueprint $blueprint): ?string
    {
        $container = $this->app()->getContainer();

        return $container->make(NotificationBuilder::class)->build($blueprint, User::query()->findOrFail(1))->url();
    }

    private function home(): string
    {
        return $this->app()->getContainer()->make(UrlGenerator::class)->to('forum')->base();
    }
}

class OtherBlueprint extends TestBlueprint
{
}

class DiscussionBlueprint extends TestBlueprint
{
    public function getSubject(): Discussion
    {
        $discussion = new Discussion();
        $discussion->id = 5;

        return $discussion;
    }

    public static function getSubjectModel(): string
    {
        return Discussion::class;
    }
}

class InvokableLink
{
    public function __construct(private UrlGenerator $url)
    {
    }

    public function __invoke(): string
    {
        return $this->url->to('forum')->base().'/custom';
    }
}
