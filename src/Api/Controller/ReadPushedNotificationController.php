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
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Marks the forum notification behind an opened push notification as read.
 *
 * It is found by type and subject, as its record may not exist yet when the push is sent.
 */
class ReadPushedNotificationController implements RequestHandlerInterface
{
    public function __construct(protected Dispatcher $bus)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();

        $body = (array) $request->getParsedBody();
        $type = Arr::get($body, 'type');
        $subjectId = filter_var(Arr::get($body, 'subjectId'), FILTER_VALIDATE_INT);

        if (is_string($type) && $subjectId !== false) {
            $id = Notification::query()
                ->where(['user_id' => $actor->id, 'type' => $type, 'subject_id' => $subjectId])
                ->whereNull('read_at')
                ->max('id');

            // Core marks every notification of the type about the subject, as it does from the notification list.
            if ($id) {
                $this->bus->dispatch(new ReadNotification((int) $id, $actor));
            }
        }

        return new EmptyResponse();
    }
}
