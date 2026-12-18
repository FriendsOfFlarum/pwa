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

namespace FoF\PWA\Tests\integration;

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Settings\UninstalledSettingsRepository;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

class CreateMissingVapidKeysTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-pwa');
    }

    #[Test]
    public function creates_the_keys_when_there_are_none(): void
    {
        $this->database()->table('settings')->where('key', 'like', 'fof-pwa.vapid.%')->delete();

        $this->migrate();

        $this->assertNotEmpty($this->value('fof-pwa.vapid.public'));
        $this->assertNotEmpty($this->value('fof-pwa.vapid.private'));
        $this->assertSame('1', $this->value('fof-pwa.vapid.success'));
    }

    #[Test]
    public function creates_the_keys_while_the_forum_is_being_installed(): void
    {
        $this->database()->table('settings')->where('key', 'like', 'fof-pwa.vapid.%')->delete();

        // During install, resolve() reaches UninstalledSite's container, whose settings repository saves nothing.
        $this->app()->getContainer()->instance(SettingsRepositoryInterface::class, new UninstalledSettingsRepository());

        $this->migrate();

        $this->assertNotEmpty($this->value('fof-pwa.vapid.public'));
        $this->assertNotEmpty($this->value('fof-pwa.vapid.private'));
    }

    #[Test]
    public function keeps_existing_keys(): void
    {
        $this->database()->table('settings')->updateOrInsert(['key' => 'fof-pwa.vapid.public'], ['value' => 'public']);
        $this->database()->table('settings')->updateOrInsert(['key' => 'fof-pwa.vapid.private'], ['value' => 'private']);

        $this->migrate();

        $this->assertSame('public', $this->value('fof-pwa.vapid.public'));
        $this->assertSame('private', $this->value('fof-pwa.vapid.private'));
    }

    private function migrate(): void
    {
        $migration = require __DIR__.'/../../migrations/2026_08_13_create_missing_vapid_keys.php';
        $migration['up']($this->database()->getSchemaBuilder());
    }

    private function value(string $key): ?string
    {
        return $this->database()->table('settings')->where('key', $key)->value('value');
    }
}
