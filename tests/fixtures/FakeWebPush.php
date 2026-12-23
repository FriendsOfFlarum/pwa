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

namespace FoF\PWA\Tests\fixtures;

use Laminas\Diactoros\Request;
use Laminas\Diactoros\Response;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\SubscriptionInterface;
use Minishlink\WebPush\WebPush;

/**
 * Stands in for the push services: records what was queued and reports the
 * given status for each endpoint (201 when not given), without sending anything.
 */
class FakeWebPush extends WebPush
{
    /** @var string[] */
    public array $queued = [];

    /** @var array<string, string|null> payloads by endpoint */
    public array $payloads = [];

    /**
     * @param array<string, int|null> $statuses null for an endpoint that couldn't be reached
     */
    public function __construct(private readonly array $statuses = [], private readonly ?\Closure $beforeReports = null)
    {
        // The parent validates the VAPID keys and finds an HTTP client, neither of which is needed.
    }

    public function queueNotification(SubscriptionInterface $subscription, ?string $payload = null, array $options = [], array $auth = []): void
    {
        $this->queued[] = $subscription->getEndpoint();
        $this->payloads[$subscription->getEndpoint()] = $payload;
    }

    public function flushPooled(callable $callback, ?int $batchSize = null, ?int $requestConcurrency = null): void
    {
        if ($this->beforeReports) {
            ($this->beforeReports)();
        }

        foreach ($this->queued as $endpoint) {
            $status = array_key_exists($endpoint, $this->statuses) ? $this->statuses[$endpoint] : 201;
            $success = $status !== null && $status < 300;

            $callback(new MessageSentReport(
                new Request($endpoint, 'POST'),
                $status === null ? null : new Response(status: $status),
                $success,
                $success ? 'OK' : 'Delivery failed',
            ));
        }
    }
}
