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

use Flarum\Bus\Dispatcher;
use Flarum\Http\RequestUtil;
use Flarum\Notification\Command\ReadNotification;
use Flarum\Notification\Notification;
use Flarum\User\Exception\PermissionDeniedException;
use FoF\PWA\NotificationKey;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Marks the forum notification behind an opened push notification as read.
 *
 * Only the key from a push sent to the user is accepted, see NotificationKey.
 */
class ReadPushedNotificationController implements RequestHandlerInterface
{
    public function __construct(protected Dispatcher $bus, protected NotificationKey $keys)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();

        [$type, $subjectId] = $this->keys->read($actor, Arr::get((array) $request->getParsedBody(), 'key'))
            ?? throw new PermissionDeniedException();

        $id = Notification::query()
            ->where(['user_id' => $actor->id, 'type' => $type, 'subject_id' => $subjectId])
            ->whereNull('read_at')
            ->max('id');

        // Core marks every notification of the type about the subject, as it does from the notification list.
        if ($id) {
            $this->bus->dispatch(new ReadNotification((int) $id, $actor));
        }

        return new EmptyResponse();
    }
}
