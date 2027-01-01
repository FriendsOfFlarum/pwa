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

use Flarum\Database\IntegerKey;
use Flarum\Notification\Notification;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;

/**
 * Names the forum notification a push is about, by type and subject, as its record
 * may not exist yet when the push is sent.
 *
 * It is signed for the recipient. A link made by someone else must not mark anything
 * as read, nor must a push left on the device by another account.
 */
class NotificationKey
{
    public function __construct(protected SettingsRepositoryInterface $settings)
    {
    }

    public function make(User $recipient, string $type, int|string $subjectId): string
    {
        return "$type-$subjectId-".$this->sign($recipient, $type, (string) $subjectId);
    }

    /**
     * @return array{string, int}|null the type and subject id, if the key was made for this user
     */
    public function read(User $user, mixed $key): ?array
    {
        if (!is_string($key) || !$this->secret() || !preg_match('/^(.+)-(\d+)-([0-9a-f]{32})$/D', $key, $matches)) {
            return null;
        }

        [, $type, $subjectId, $signature] = $matches;

        if (!hash_equals($this->sign($user, $type, $subjectId), $signature)) {
            return null;
        }

        return IntegerKey::fits(new Notification(), $subjectId, 'subject_id') ? [$type, (int) $subjectId] : null;
    }

    /**
     * The key without what it is about, which only a device that was sent the key recognises.
     */
    public function sign(User $user, string $type, string $subjectId): string
    {
        return substr(hash_hmac('sha256', "fof-pwa.notification|$user->id|$type|$subjectId", $this->secret()), 0, 32);
    }

    /**
     * Resetting the VAPID keys ends every subscription, so the keys of earlier pushes can end with them.
     */
    protected function secret(): string
    {
        return (string) $this->settings->get('fof-pwa.vapid.private');
    }
}
