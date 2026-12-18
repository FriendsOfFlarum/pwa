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
use Flarum\Http\RequestUtil;
use Flarum\Http\UrlGenerator;
use Flarum\Locale\TranslatorInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\MailableInterface;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Laminas\Diactoros\ServerRequest;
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
        $properties = get_object_vars($blueprint);
        // `reply` is the new reply, while `post` may be the referenced post.
        $triggerPost = $properties['reply'] ?? $properties['post'] ?? null;
        if ($triggerPost instanceof CommentPost) {
            return $this->formatFor($triggerPost, $recipient);
        }

        $subject = $blueprint->getSubject();

        if ($subject instanceof Discussion) {
            return $this->getRelevantPostContent($subject, $recipient);
        }

        if ($subject instanceof CommentPost) {
            return $this->formatFor($subject, $recipient);
        }

        return '';
    }

    protected function getRelevantPostContent(Discussion $discussion, User $recipient): string
    {
        $relevantPost = $discussion->mostRelevantPost
            ?: $discussion->firstPost
            ?: $discussion->comments()->first();

        return $relevantPost instanceof CommentPost
            ? $this->formatFor($relevantPost, $recipient)
            : '';
    }

    /**
     * @todo Use CommentPost::formatContentFor() once flarum/core ^2.1.0 is required.
     */
    protected function formatFor(CommentPost $post, User $recipient): string
    {
        // Loaded relations may be scoped to what someone else can see.
        return $post->withoutRelations()->formatContent(RequestUtil::withActor(new ServerRequest(), $recipient));
    }

    protected function getUrl(BlueprintInterface $blueprint): string
    {
        $link = $this->url->to('forum')->base();

        $subject = $blueprint->getSubject();

        switch ($blueprint::getSubjectModel()) {
            case User::class:
                /** @var User $subject */
                return $this->url->to('forum')->route('user', ['username' => $subject->display_name]);

            case Discussion::class:
                /** @var Discussion $subject */
                return $this->url->to('forum')->route('discussion', ['id' => $subject->id]);

            case Post::class:
                /** @var Post $subject */
                return $this->url->to('forum')->route(
                    'discussion',
                    ['id' => $subject->discussion_id, 'near' => $subject->number]
                );

            default:
                return $this->url->to('forum')->base();
        }
    }
}
