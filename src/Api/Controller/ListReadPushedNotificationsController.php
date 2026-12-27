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

namespace FoF\PWA\Api\Controller;

use Carbon\Carbon;
use Flarum\Http\RequestUtil;
use Flarum\Notification\Notification;
use FoF\PWA\NotificationKey;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Says which of the push notifications a device still shows need no attention any more,
 * as their forum notifications were read, or withdrawn (an unliked post, say).
 *
 * Each comes with a time, as only earlier pushes are done with, and with whether there is an
 * unread one about the same subject: the device has a push for that one too.
 *
 * One without a forum notification is not listed: the user may have turned those off for its type.
 */
class ListReadPushedNotificationsController implements RequestHandlerInterface
{
    protected const int LIMIT = 100;

    /**
     * How long after its record was created a notification's push may say it was raised, in seconds.
     * Without a queue, the push is only prepared once the other channels, such as email, are done.
     *
     * Kept short, as a later push about the same subject may have no notification to tell them apart.
     */
    protected const int RAISE_DELAY = 60;

    public function __construct(protected NotificationKey $keys)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();

        $types = [];
        $subjectIds = [];
        $names = [];

        foreach (array_slice((array) Arr::get($request->getQueryParams(), 'keys', []), 0, self::LIMIT) as $key) {
            if ($notification = $this->keys->read($actor, $key)) {
                [$types[], $subjectIds[]] = $notification;
                $names[$key] = implode('-', $notification);
            }
        }

        $rows = Notification::query()
            ->where('user_id', $actor->id)
            ->whereIn('type', array_unique($types))
            ->whereIn('subject_id', array_unique($subjectIds))
            // As in the notification list. Someone who lost access must not learn what happened to the subject.
            ->whereSubjectVisibleTo($actor)
            ->select('type', 'subject_id')
            ->selectRaw('MAX(read_at) AS last_read_at')
            ->selectRaw('MAX(CASE WHEN is_deleted THEN created_at END) AS last_withdrawn_at')
            ->selectRaw('MAX(CASE WHEN read_at IS NULL AND NOT is_deleted THEN 1 ELSE 0 END) AS has_unread')
            ->groupBy('type', 'subject_id')
            ->toBase()
            ->get()
            ->keyBy(fn ($row) => $row->type.'-'.$row->subject_id);

        $read = [];

        foreach ($names as $key => $name) {
            if (!$row = $rows->get($name)) {
                continue;
            }

            $unread = (bool) $row->has_unread;
            $readAt = $this->timestamp($row->last_read_at);

            // When it was withdrawn isn't recorded, and an unread one may be what the push is about.
            if ($row->last_withdrawn_at && !$unread) {
                $readAt = max($readAt, $this->timestamp($row->last_withdrawn_at) + self::RAISE_DELAY);
            }

            if ($readAt) {
                $read[$key] = ['readAt' => $readAt, 'unread' => $unread];
            }
        }

        return new JsonResponse(['read' => (object) $read]);
    }

    protected function timestamp(?string $time): int
    {
        return $time ? Carbon::parse($time)->getTimestamp() : 0;
    }
}
