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

namespace FoF\PWA\Extend;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Flarum\Foundation\ContainerUtil;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\User\User;
use FoF\PWA\NotificationBuilder;
use Illuminate\Contracts\Container\Container;

class PushNotification implements ExtenderInterface
{
    /** @var array<class-string<BlueprintInterface>, list<callable|class-string>> */
    protected array $links = [];

    /**
     * Set the page that a web push notification of this type opens. Firebase ones carry no link.
     *
     * The callback receives the blueprint and the recipient, and returns an absolute URL,
     * or null to leave it to the callback registered before it, and finally to the default:
     * the notification's user, discussion or post, or else the forum's home page. For a
     * notification about a discussion or post, a post in the blueprint's public `$reply`
     * or `$post` property comes first.
     * It can be an invokable class, resolved through the container when called.
     *
     * @template T of BlueprintInterface
     *
     * @param class-string<T>                           $blueprintClass
     * @param (callable(T, User): ?string)|class-string $callback
     */
    public function link(string $blueprintClass, callable|string $callback): self
    {
        $this->links[$blueprintClass][] = $callback;

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->resolving(NotificationBuilder::class, function (NotificationBuilder $builder, Container $container) {
            foreach ($this->links as $blueprintClass => $callbacks) {
                foreach ($callbacks as $callback) {
                    $builder->addLink($blueprintClass, ContainerUtil::wrapCallback($callback, $container));
                }
            }
        });
    }
}
