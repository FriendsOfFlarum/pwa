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

namespace FoF\PWA\Link;

use Flarum\Http\UrlGenerator;
use Flarum\Messages\Notification\MessageReceivedBlueprint;

class MessageReceivedLink
{
    public function __construct(protected UrlGenerator $url)
    {
    }

    public function __invoke(MessageReceivedBlueprint $blueprint): string
    {
        // The route takes the message's number in the conversation, not its ID.
        return $this->url->to('forum')->route(
            'messages.dialog',
            ['id' => $blueprint->message->dialog_id, 'near' => $blueprint->message->number]
        );
    }
}
