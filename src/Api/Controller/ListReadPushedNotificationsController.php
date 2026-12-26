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
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Says which of the push notifications a device still shows need no attention any more,
 * as their forum notifications were read, or withdrawn (an unliked post, say).
 *
 * Each comes with a time, as only pushes sent before it are done with: the forum may have
 * no notification for a later one about the same subject.
 *
 * One without a forum notification is not listed: the user may have turned those off for its type.
 */
class ListReadPushedNotificationsController implements RequestHandlerInterface
{
    protected const int LIMIT = 100;

    /**
     * How long after its notification was created a push may have been sent, in seconds.
     */
    protected const int SEND_DELAY = 3600;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();

        $types = [];
        $subjectIds = [];
        $read = [];

        foreach (array_slice((array) Arr::get($request->getQueryParams(), 'keys', []), 0, self::LIMIT) as $key) {
            if (is_string($key) && preg_match('/^(.+)-(\d{1,10})$/', $key, $matches)) {
                $read[$key] = 0;
                $types[] = $matches[1];
                $subjectIds[] = (int) $matches[2];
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

        foreach ($read as $key => $_) {
            $read[$key] = max($readAt[$key] ?? 0, isset($withdrawn[$key]) ? $withdrawn[$key] + self::SEND_DELAY : 0);
        }

        return new JsonResponse(['read' => (object) array_diff_key(array_filter($read), $unread)]);
    }

    /**
     * @param \Illuminate\Database\Eloquent\Builder<Notification> $query
     *
     * @return array<string, int> the latest time in the column, by notification key
     */
    protected function times($query, string $column): array
    {
        return $query->selectRaw('MAX('.$query->getGrammar()->wrap($column).') AS latest')->toBase()->get()
            ->mapWithKeys(fn ($row) => [$row->type.'-'.$row->subject_id => $row->latest ? Carbon::parse($row->latest)->getTimestamp() : 0])
            ->all();
    }
}
