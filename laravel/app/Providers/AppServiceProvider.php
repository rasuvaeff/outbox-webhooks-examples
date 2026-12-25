<?php

declare(strict_types=1);

namespace App\Providers;

use App\Order\PlaceOrder;
use App\Webhook\HttpWebhookDispatcher;
use Carbon\FactoryImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;
use Rasuvaeff\Outbox\ManageableStorageInterface;
use Rasuvaeff\Outbox\Outbox;
use Rasuvaeff\Outbox\Processor;
use Rasuvaeff\Outbox\RetryPolicy;
use Rasuvaeff\Outbox\StorageInterface;
use Rasuvaeff\OutboxPdo\PdoOutboxStorage;
use Rasuvaeff\OutboxWebhooksBridge\ConfigWebhookEndpointProvider;
use Rasuvaeff\OutboxWebhooksBridge\OutboxWebhookPublisher;
use Rasuvaeff\OutboxWebhooksBridge\WebhookEndpointProvider;
use Rasuvaeff\Webhooks\StandardWebhooksSigner;
use Rasuvaeff\Webhooks\WebhookDeliveryStorage;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\WebhooksPdo\PdoWebhookDeliveryStorage;

final class AppServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        // Carbon's factory is a PSR-20 clock
        $this->app->singleton(ClockInterface::class, static fn(): ClockInterface => new FactoryImmutable());

        // The storages take the PDO object of the Laravel connection — the
        // same one `DB::transaction()` opens its transaction on. That is the
        // whole integration: a message recorded inside the closure commits or
        // rolls back with everything else the closure wrote.
        //
        // `scoped`, not `singleton`: Laravel replaces the PDO object when it
        // reconnects, and a long-lived worker (Octane, a queue worker) must
        // not keep a storage built on the old one.
        $this->app->scoped(StorageInterface::class, static fn(Application $app): PdoOutboxStorage => new PdoOutboxStorage(
            pdo: $app->make(ConnectionInterface::class)->getPdo(),
            clock: $app->make(ClockInterface::class),
            // a record() outside a transaction throws instead of silently losing the guarantee
            requireTransaction: true,
        ));
        $this->app->alias(StorageInterface::class, ManageableStorageInterface::class);
        $this->app->scoped(Outbox::class, static fn(Application $app): Outbox => new Outbox(
            $app->make(StorageInterface::class),
            $app->make(ClockInterface::class),
        ));

        $this->app->scoped(WebhookDeliveryStorage::class, static fn(Application $app): PdoWebhookDeliveryStorage => new PdoWebhookDeliveryStorage(
            $app->make(ConnectionInterface::class)->getPdo(),
        ));

        // Who receives which event. A real application implements
        // `WebhookEndpointProvider` over the table where partners register.
        $this->app->singleton(WebhookEndpointProvider::class, static fn(Application $app): ConfigWebhookEndpointProvider => new ConfigWebhookEndpointProvider(map: [
            PlaceOrder::EVENT => [
                // allowPrivateNetwork: the demo receiver listens on 127.0.0.1;
                // leave it off for endpoints registered by other people
                new WebhookEndpoint(
                    url: (string) $app['config']['webhooks.url'],
                    secret: (string) $app['config']['webhooks.secret'],
                    allowPrivateNetwork: true,
                ),
            ],
        ]));

        // The bridge: the outbox worker delivers webhooks.
        $this->app->scoped(Processor::class, static function (Application $app): Processor {
            $endpoints = $app->make(WebhookEndpointProvider::class);
            $clock = $app->make(ClockInterface::class);
            $http = new HttpFactory();

            return new Processor(
                storage: $app->make(StorageInterface::class),
                publisher: new OutboxWebhookPublisher(
                    dispatcher: new HttpWebhookDispatcher(
                        // Guzzle is a PSR-18 client; a webhook request never follows a redirect
                        httpClient: new Client(['timeout' => 5, 'http_errors' => false, 'allow_redirects' => false]),
                        requestFactory: $http,
                        streamFactory: $http,
                        signer: new StandardWebhooksSigner(),
                        clock: $clock,
                    ),
                    endpointProvider: $endpoints,
                    deliveryStorage: $app->make(WebhookDeliveryStorage::class),
                ),
                retryPolicy: new RetryPolicy(
                    maxAttempts: (int) $app['config']['webhooks.max_attempts'],
                    delaySeconds: (int) $app['config']['webhooks.retry_delay'],
                ),
                clock: $clock,
                // only the types that have an endpoint: an unscoped processor
                // would acknowledge every other message in a shared outbox
                types: $endpoints->configuredTypes(),
            );
        });
    }
}
