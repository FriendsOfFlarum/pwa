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

use Illuminate\Database\Schema\Builder;
use Minishlink\WebPush\VAPID;

// Written through the schema's connection: while the installer enables
// extensions, the container's settings repository saves nothing.
return [
    'up'=> function (Builder $schema) {
        $settings = $schema->getConnection()->table('settings');

        $existing = (clone $settings)->whereIn('key', ['fof-pwa.vapid.private', 'fof-pwa.vapid.public'])->pluck('value', 'key');

        if (!empty($existing['fof-pwa.vapid.private']) && !empty($existing['fof-pwa.vapid.public'])) {
            return;
        }

        $set = function (string $key, string $value) use ($settings) {
            (clone $settings)->updateOrInsert(['key' => $key], ['value' => $value]);
        };

        try {
            $keys = VAPID::createVapidKeys();
            $set('fof-pwa.vapid.private', $keys['privateKey']);
            $set('fof-pwa.vapid.public', $keys['publicKey']);
            $set('fof-pwa.vapid.success', '1');
        } catch (\Throwable $e) {
            $set('fof-pwa.vapid.success', '0');
            $set('fof-pwa.vapid.error', $e->getMessage());
        }
    },
    'down'=> function () {
        // nothing here
    },
];
