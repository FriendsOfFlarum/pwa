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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The later migration runs the same code again, for forums installed before
 * the earlier one could save the keys.
 */
class CreateMissingVapidKeysTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-pwa');
    }

    #[Test]
    #[DataProvider('migrations')]
    public function creates_the_keys_when_there_are_none(string $migration): void
    {
        $this->database()->table('settings')->where('key', 'like', 'fof-pwa.vapid.%')->delete();

        $this->migrate($migration);

        $this->assertNotEmpty($this->value('fof-pwa.vapid.public'));
        $this->assertNotEmpty($this->value('fof-pwa.vapid.private'));
        $this->assertSame('1', $this->value('fof-pwa.vapid.success'));
    }

    #[Test]
    #[DataProvider('migrations')]
    public function creates_the_keys_while_the_forum_is_being_installed(string $migration): void
    {
        $this->database()->table('settings')->where('key', 'like', 'fof-pwa.vapid.%')->delete();

        // During install, resolve() reaches UninstalledSite's container, whose settings repository saves nothing.
        $this->app()->getContainer()->instance(SettingsRepositoryInterface::class, new UninstalledSettingsRepository());

        $this->migrate($migration);

        $this->assertNotEmpty($this->value('fof-pwa.vapid.public'));
        $this->assertNotEmpty($this->value('fof-pwa.vapid.private'));
    }

    #[Test]
    #[DataProvider('migrations')]
    public function keeps_existing_keys(string $migration): void
    {
        $this->database()->table('settings')->updateOrInsert(['key' => 'fof-pwa.vapid.public'], ['value' => 'public']);
        $this->database()->table('settings')->updateOrInsert(['key' => 'fof-pwa.vapid.private'], ['value' => 'private']);

        $this->migrate($migration);

        $this->assertSame('public', $this->value('fof-pwa.vapid.public'));
        $this->assertSame('private', $this->value('fof-pwa.vapid.private'));
    }

    public static function migrations(): array
    {
        return [
            'earlier' => ['2026_08_13_create_missing_vapid_keys'],
            'later'   => ['2026_12_18_000000_create_vapid_keys_missed_on_install'],
        ];
    }

    private function migrate(string $name): void
    {
        $migration = require __DIR__."/../../migrations/$name.php";
        $migration['up']($this->database()->getSchemaBuilder());
    }

    private function value(string $key): ?string
    {
        return $this->database()->table('settings')->where('key', $key)->value('value');
    }
}
