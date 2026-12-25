<?php

declare(strict_types=1);

namespace App\Webhook;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Outbox\Processor;
use Rasuvaeff\Outbox\PublisherInterface;
use Rasuvaeff\Outbox\RetryPolicy;
use Rasuvaeff\Outbox\StorageInterface;
use Rasuvaeff\OutboxWebhooksBridge\ConfigWebhookEndpointProvider;

final readonly class ProcessorFactory
{
    public static function create(
        StorageInterface $storage,
        PublisherInterface $publisher,
        ClockInterface $clock,
        ConfigWebhookEndpointProvider $endpoints,
        int $retryDelaySeconds,
    ): Processor {
        return new Processor(
            storage: $storage,
            publisher: $publisher,
            retryPolicy: new RetryPolicy(maxAttempts: 5, delaySeconds: $retryDelaySeconds),
            clock: $clock,
            // only the types that have an endpoint: an unscoped processor
            // would acknowledge every other message in a shared outbox
            types: $endpoints->configuredTypes(),
        );
    }
}
