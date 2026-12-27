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

namespace FoF\PWA\Job;

use Carbon\Carbon;
use ErrorException;
use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Blueprint\DiscussionRenamedBlueprint;
use Flarum\Queue\AbstractJob;
use Flarum\User\User;
use FoF\PWA\FirebasePushSender;
use FoF\PWA\PushSender;

class SendPushNotificationsJob extends AbstractJob
{
    /**
     * Null in a job queued before this was added.
     */
    private ?int $raisedAt = null;

    public function __construct(private BlueprintInterface $blueprint, private array $recipientIds = [])
    {
        // The notification may be read on the forum while the job waits in the queue.
        $this->raisedAt = Carbon::now()->getTimestamp();
    }

    /**
     * @throws ErrorException
     */
    public function handle(PushSender $native, FirebasePushSender $firebase): void
    {
        $recipientIds = $this->blueprint instanceof DiscussionRenamedBlueprint
            ? $this->whoCanSee($this->blueprint->getSubject())
            : $this->recipientIds;

        if (!$recipientIds) {
            return;
        }

        $native->notify($this->blueprint, $recipientIds, $this->raisedAt);

        $firebase->notify($this->blueprint, $recipientIds);
    }

    /**
     * Core notifies the author of a renamed discussion even when they can't see it any more,
     * and only checks that when they read their notifications.
     *
     * @return int[]
     */
    protected function whoCanSee(?AbstractModel $discussion): array
    {
        return User::query()
            ->findMany($this->recipientIds)
            ->filter(fn (User $user) => Discussion::whereVisibleTo($user)->whereKey($discussion?->getKey())->exists())
            ->modelKeys();
    }
}
