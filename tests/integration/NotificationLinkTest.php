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
use Flarum\Locale\TranslatorInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\MailableInterface;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\PWA\NotificationBuilder;
use PHPUnit\Framework\Attributes\Test;

class NotificationLinkTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-pwa');
    }

    #[Test]
    public function new_post_in_a_discussion_links_to_the_post(): void
    {
        $this->assertLink('/d/1/739', new class($this->discussion(1), $this->post(1, 739)) extends LinkedDiscussionBlueprint {
            public function __construct(Discussion $discussion, public Post $post)
            {
                parent::__construct($discussion);
            }
        });
    }

    #[Test]
    public function discussion_without_a_post_links_to_the_discussion(): void
    {
        $this->assertLink('/d/1', new LinkedDiscussionBlueprint($this->discussion(1)));
    }

    #[Test]
    public function post_links_to_itself(): void
    {
        $this->assertLink('/d/1/5', new PostBlueprint($this->post(1, 5)));
    }

    #[Test]
    public function reply_to_a_post_links_to_the_reply_even_in_another_discussion(): void
    {
        $this->assertLink('/d/2/8', new class($this->post(1, 5), $this->post(2, 8)) extends PostBlueprint {
            public function __construct(Post $post, public Post $reply)
            {
                parent::__construct($post);
            }
        });
    }

    #[Test]
    public function post_only_available_as_the_subject_links_to_itself(): void
    {
        $this->assertLink('/d/1/5', new SubjectPostBlueprint($this->post(1, 5)));
    }

    #[Test]
    public function new_post_without_a_number_links_to_the_discussion(): void
    {
        $this->assertLink('/d/1', new class($this->discussion(1), $this->post(1, null)) extends LinkedDiscussionBlueprint {
            public function __construct(Discussion $discussion, public Post $post)
            {
                parent::__construct($discussion);
            }
        });
    }

    #[Test]
    public function subject_post_without_a_number_links_to_the_discussion(): void
    {
        $this->assertLink('/d/1', new SubjectPostBlueprint($this->post(1, null)));
    }

    private function assertLink(string $path, BlueprintInterface $blueprint): void
    {
        $recipient = new User();
        $recipient->preferences = [];

        $url = $this->app()->getContainer()->make(NotificationBuilder::class)->build($blueprint, $recipient)->url();

        $this->assertSame($path, parse_url($url, PHP_URL_PATH));
    }

    private function discussion(int $id): Discussion
    {
        $discussion = new Discussion();
        $discussion->id = $id;

        return $discussion;
    }

    private function post(int $discussionId, ?int $number): CommentPost
    {
        $post = new CommentPost();
        $post->discussion_id = $discussionId;
        $post->number = $number;
        $post->parsed_content = '<t>Hello</t>';

        return $post;
    }
}

abstract class LinkBlueprint implements BlueprintInterface, MailableInterface
{
    public function getFromUser(): ?User
    {
        return null;
    }

    public function getData(): mixed
    {
        return null;
    }

    public static function getType(): string
    {
        return 'pwaLinkTest';
    }

    public function getEmailViews(): array
    {
        return [];
    }

    public function getEmailSubject(TranslatorInterface $translator): string
    {
        return 'Subject';
    }
}

class LinkedDiscussionBlueprint extends LinkBlueprint
{
    public function __construct(private Discussion $discussion)
    {
    }

    public function getSubject(): ?AbstractModel
    {
        return $this->discussion;
    }

    public static function getSubjectModel(): string
    {
        return Discussion::class;
    }
}

class PostBlueprint extends LinkBlueprint
{
    public function __construct(public Post $post)
    {
    }

    public function getSubject(): ?AbstractModel
    {
        return $this->post;
    }

    public static function getSubjectModel(): string
    {
        return Post::class;
    }
}

class SubjectPostBlueprint extends LinkBlueprint
{
    public function __construct(private Post $subject)
    {
    }

    public function getSubject(): ?AbstractModel
    {
        return $this->subject;
    }

    public static function getSubjectModel(): string
    {
        return Post::class;
    }
}
