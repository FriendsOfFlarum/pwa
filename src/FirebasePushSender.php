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

use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\PWA\Model\FirebasePushSubscription;
use Illuminate\Container\Container;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\MessagingException;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\Notification;
use Kreait\Firebase\Messaging\SendReport;
use Psr\Log\LoggerInterface;

class FirebasePushSender
{
    public function __construct(protected Container $container, protected NotificationBuilder $notifications, protected LoggerInterface $logger, protected SettingsRepositoryInterface $settings)
    {
    }

    public function notify(BlueprintInterface $blueprint, array $userIds = []): void
    {
        if (!$this->hasValidFirebaseSettings()) {
            return;
        }

        try {
            // We're using the container to resolve the FirebaseMessagingContract here so we have more
            // control on when and where to log the error. Having it passed on the constructor will mean
            // we'll have to throw an exception and log the error for the user in the exception handler
            // rather than directly in the class that consumes the contract.

            /** @throws FirebaseConfigInvalid */
            $messaging = $this->container->make(Messaging::class);
        } catch (FirebaseConfigInvalid) {
            $this->logger->error('Firebase config invalid');

            return;
        }

        $notifications = [];
        $undeliverable = [];

        // The user's groups are needed to check what they may see in the post.
        FirebasePushSubscription::with('user.groups')->whereIn('user_id', $userIds)->each(function (FirebasePushSubscription $subscription) use ($messaging, $blueprint, &$notifications, &$undeliverable) {
            // Deleted since the subscriptions were loaded.
            if (!$subscription->user) {
                return;
            }

            $notification = $notifications[$subscription->user_id] ??= $this->newNotification($this->notifications->build($blueprint, $subscription->user));

            try {
                $messaging->send(CloudMessage::new()->withToken($subscription->token)->withNotification($notification));
            } catch (MessagingException $e) {
                // messageTargetWasInvalid() only matches the text, which a 401's "invalid ... access token" also does.
                // Credential and sender ID errors keep the tokens: a broken config would otherwise lose them all.
                if ($e instanceof NotFound || ($e instanceof InvalidMessage && SendReport::failure(MessageTarget::with(MessageTarget::TOKEN, $subscription->token), $e)->messageTargetWasInvalid())) {
                    $undeliverable[] = $subscription->id;
                } else {
                    $this->logger->error("[PWA FIREBASE] Message failed to send for subscription {$subscription->id}: {$e->getMessage()}");
                }
            }
        });

        // Deleted afterwards, as deleting while paging through them would skip some,
        // and in chunks to stay within the database's limit on bound parameters.
        foreach (array_chunk($undeliverable, 1000) as $ids) {
            FirebasePushSubscription::query()->whereIn('id', $ids)->delete();
        }
    }

    private function newNotification(NotificationMessage $message): Notification
    {
        return Notification::fromArray([
            'title' => $message->title(),
            'body'  => strip_tags($message->body()),
        ]);
    }

    private function hasValidFirebaseSettings(): bool
    {
        $config = $this->settings->get('fof-pwa.firebaseConfig');

        if (!$config) {
            return false;
        }

        json_decode($config);

        return json_last_error() === JSON_ERROR_NONE;
    }
}
