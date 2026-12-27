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

class NotificationMessage
{
    /**
     * @param string $title plain text
     * @param string $body  HTML
     */
    public function __construct(
        protected string $title,
        protected string $body,
        protected ?string $url = null,
    ) {
    }

    public function title(): string
    {
        return $this->excerpt($this->title, 100);
    }

    public function body(): string
    {
        return $this->excerpt(html_entity_decode(strip_tags($this->body), ENT_QUOTES, 'UTF-8'), 200);
    }

    private function excerpt(string $text, int $max): string
    {
        if (mb_strlen($text) > $max) {
            $text = mb_substr($text, 0, $max);

            $text .= '...';
        }

        return $text;
    }

    public function url(): ?string
    {
        return $this->url;
    }
}
