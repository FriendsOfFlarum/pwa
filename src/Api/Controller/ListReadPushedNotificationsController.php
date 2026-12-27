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
 * Each comes with a time, as only pushes raised before it are done with: the forum may have
 * no notification for a later one about the same subject.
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

        $query = Notification::query()
            ->where('user_id', $actor->id)
            ->whereIn('type', array_unique($types))
            ->whereIn('subject_id', array_unique($subjectIds))
            ->select('type', 'subject_id')
            ->groupBy('type', 'subject_id');

        $readAt = $this->times($query->clone(), 'read_at');
        // When it was withdrawn isn't recorded.
        $withdrawn = $this->times($query->clone()->where('is_deleted', true), 'created_at');
        $unread = $this->times($query->clone()->whereNull('read_at')->where('is_deleted', false), 'created_at');

        $read = array_map(fn (string $name) => max(
            $readAt[$name] ?? 0,
            // That time is a guess, so an unread one may be what the push is about.
            isset($withdrawn[$name]) && !isset($unread[$name]) ? $withdrawn[$name] + self::RAISE_DELAY : 0
        ), $names);

        return new JsonResponse(['read' => (object) array_filter($read)]);
    }

    /**
     * @param \Illuminate\Database\Eloquent\Builder<Notification> $query
     *
     * @return array<string, int> the latest time in the column, by type and subject
     */
    protected function times($query, string $column): array
    {
        return $query->selectRaw('MAX('.$query->getGrammar()->wrap($column).') AS latest')->toBase()->get()
            ->mapWithKeys(fn ($row) => [$row->type.'-'.$row->subject_id => $row->latest ? Carbon::parse($row->latest)->getTimestamp() : 0])
            ->all();
    }
}
