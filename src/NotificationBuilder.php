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

namespace FoF\PWA;

use Flarum\Discussion\Discussion;
use Flarum\Http\UrlGenerator;
use Flarum\Locale\TranslatorInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\MailableInterface;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use ReflectionClass;

class NotificationBuilder
{
    const array SUPPORTED_NON_EMAIL_BLUEPRINTS = [
        "Flarum\Likes\Notification\PostLikedBlueprint",
        "Flarum\Notification\DiscussionRenamedBlueprint",
    ];

    public function __construct(
        protected TranslatorInterface $translator,
        protected UrlGenerator $url,
        protected SettingsRepositoryInterface $settings,
    ) {
    }

    public function supports(string $blueprintClass): bool
    {
        return (new ReflectionClass($blueprintClass))->implementsInterface(MailableInterface::class)
            || in_array($blueprintClass, self::SUPPORTED_NON_EMAIL_BLUEPRINTS);
    }

    /**
     * Build the message in the recipient's language, with the post as they see it.
     */
    public function build(BlueprintInterface $blueprint, User $recipient): NotificationMessage
    {
        $previousLocale = $this->translator->getLocale();
        $this->translator->setLocale($recipient->getPreference('locale') ?? $this->settings->get('default_locale'));

        try {
            return new NotificationMessage(
                $this->getTitle($blueprint),
                $this->getBody($blueprint, $recipient),
                $this->getUrl($blueprint),
            );
        } finally {
            $this->translator->setLocale($previousLocale);
        }
    }

    protected function getTitle(BlueprintInterface $blueprint): string
    {
        if ($blueprint instanceof MailableInterface) {
            return $blueprint->getEmailSubject($this->translator);
        } elseif (in_array(get_class($blueprint), self::SUPPORTED_NON_EMAIL_BLUEPRINTS)) {
            if ($blueprint->getType() == 'postLiked') {
                return $this->translator->trans(
                    'flarum-likes.forum.notifications.post_liked_text',
                    ['username' => $blueprint->getFromUser()->getDisplayNameAttribute()]
                );
            }
        }

        return '';
    }

    protected function getBody(BlueprintInterface $blueprint, User $recipient): string
    {
        // If the blueprint provides the post that triggered the notification, use its content instead of falling back to the discussion content.
        $triggerPost = $this->getTriggerPost($blueprint);
        if ($triggerPost instanceof CommentPost) {
            return $triggerPost->formatContentFor($recipient);
        }

        $subject = $blueprint->getSubject();

        if ($subject instanceof Discussion) {
            return $this->getRelevantPostContent($subject, $recipient);
        }

        if ($subject instanceof CommentPost) {
            return $subject->formatContentFor($recipient);
        }

        return '';
    }

    /**
     * The post that triggered the notification, if the blueprint provides it.
     */
    protected function getTriggerPost(BlueprintInterface $blueprint): ?Post
    {
        $properties = get_object_vars($blueprint);
        // `reply` is the new reply, while `post` may be the referenced post.
        $post = $properties['reply'] ?? $properties['post'] ?? null;

        return $post instanceof Post ? $post : null;
    }

    protected function getRelevantPostContent(Discussion $discussion, User $recipient): string
    {
        $relevantPost = $discussion->mostRelevantPost
            ?: $discussion->firstPost
            ?: $discussion->comments()->first();

        return $relevantPost instanceof CommentPost
            ? $relevantPost->formatContentFor($recipient)
            : '';
    }

    protected function getUrl(BlueprintInterface $blueprint): string
    {
        $subject = $blueprint->getSubject();

        switch ($blueprint::getSubjectModel()) {
            case User::class:
                /** @var User $subject */
                return $this->url->to('forum')->route('user', ['username' => $subject->display_name]);

            case Discussion::class:
                // A new post in a discussion has the discussion as its subject: open that post, not the first one.
                if ($triggerPost = $this->getTriggerPost($blueprint)) {
                    return $this->getPostUrl($triggerPost);
                }

                /** @var Discussion $subject */
                return $this->url->to('forum')->route('discussion', ['id' => $subject->id]);

            case Post::class:
                /** @var Post $subject */
                // For a reply to a post, the subject is the post replied to.
                return $this->getPostUrl($this->getTriggerPost($blueprint) ?? $subject);

            default:
                return $this->url->to('forum')->base();
        }
    }

    protected function getPostUrl(Post $post): string
    {
        $parameters = ['id' => $post->discussion_id];

        // The column is nullable, so an imported post can lack a number. The router can't build a link from null.
        if ($post->number) {
            $parameters['near'] = $post->number;
        }

        return $this->url->to('forum')->route('discussion', $parameters);
    }
}
