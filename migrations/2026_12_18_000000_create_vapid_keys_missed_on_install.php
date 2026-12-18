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

// Forums installed with this extension enabled have the earlier migration
// recorded as run without having saved any keys.
return require __DIR__.'/2026_08_13_create_missing_vapid_keys.php';
