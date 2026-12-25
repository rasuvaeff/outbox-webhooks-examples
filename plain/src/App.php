<?php

declare(strict_types=1);

namespace App;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use PDO;
use Rasuvaeff\Outbox\Outbox;
use Rasuvaeff\Outbox\Processor;
use Rasuvaeff\Outbox\ProcessingResult;
use Rasuvaeff\Outbox\RetryPolicy;
use Rasuvaeff\OutboxPdo\OutboxSchema;
use Rasuvaeff\OutboxPdo\PdoOutboxStorage;
use Rasuvaeff\OutboxWebhooksBridge\ConfigWebhookEndpointProvider;
use Rasuvaeff\OutboxWebhooksBridge\OutboxWebhookPublisher;
use Rasuvaeff\Webhooks\StandardWebhooksSigner;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\WebhooksPdo\PdoWebhookDeliveryStorage;
use Rasuvaeff\WebhooksPdo\WebhookSchema;

/**
 * The whole application: one PDO connection, the order use case and the
 * worker. A framework would spread these over a container, a controller and a
 * console command; the objects and their wiring stay the same.
 */
final readonly class App
{
    public const string EVENT = 'order.placed';

    public PdoOutboxStorage $outboxStorage;

    public PdoWebhookDeliveryStorage $deliveries;

    private Outbox $outbox;

    private Processor $processor;

    /**
     * @param string $endpointUrl where the partner receives webhooks
     * @param string $secret the partner's `whsec_…` secret
     * @param int $retryDelaySeconds how long a failed message waits before the next attempt
     */
    public function __construct(
        public PDO $pdo,
        string $endpointUrl,
        #[\SensitiveParameter]
        string $secret,
        int $retryDelaySeconds = 60,
    ) {
        $clock = new SystemClock();

        // requireTransaction: a record() outside a transaction throws instead
        // of silently losing the guarantee this pattern exists for
        $this->outboxStorage = new PdoOutboxStorage(pdo: $pdo, clock: $clock, requireTransaction: true);
        $this->outbox = new Outbox($this->outboxStorage, $clock);
        $this->deliveries = new PdoWebhookDeliveryStorage($pdo);

        $endpoints = new ConfigWebhookEndpointProvider(map: [
            self::EVENT => [
                // allowPrivateNetwork: the demo receiver listens on 127.0.0.1;
                // leave it off for endpoints registered by other people
                new WebhookEndpoint(url: $endpointUrl, secret: $secret, allowPrivateNetwork: true),
            ],
        ]);
        $http = new HttpFactory();

        $this->processor = new Processor(
            storage: $this->outboxStorage,
            publisher: new OutboxWebhookPublisher(
                dispatcher: new HttpWebhookDispatcher(
                    httpClient: new Client(['timeout' => 5, 'http_errors' => false, 'allow_redirects' => false]),
                    requestFactory: $http,
                    streamFactory: $http,
                    signer: new StandardWebhooksSigner(),
                    clock: $clock,
                ),
                endpointProvider: $endpoints,
                deliveryStorage: $this->deliveries,
            ),
            retryPolicy: new RetryPolicy(maxAttempts: 5, delaySeconds: $retryDelaySeconds),
            clock: $clock,
            // only the types that have an endpoint: an unscoped processor
            // would acknowledge every other message in a shared outbox
            types: $endpoints->configuredTypes(),
        );
    }

    /**
     * The tables: run once, or copy the statements into your migrations.
     */
    public function createSchema(): void
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS orders (id INTEGER PRIMARY KEY, total INTEGER NOT NULL)');
        OutboxSchema::create($this->pdo);
        WebhookSchema::create($this->pdo);
    }

    /**
     * The order and its event are written in one transaction: both commit, or
     * neither does. Nothing is sent here — a request never waits for a
     * partner, and a partner never hears about an order that was rolled back.
     *
     * @throws \RuntimeException when the payment is declined; nothing is stored then
     */
    public function placeOrder(int $id, int $total, bool $paymentDeclined = false): void
    {
        $this->pdo->beginTransaction();

        try {
            $this->pdo->prepare('INSERT INTO orders (id, total) VALUES (?, ?)')->execute([$id, $total]);
            $this->outbox->record(
                type: self::EVENT,
                payload: json_encode(['orderId' => $id, 'total' => $total], JSON_THROW_ON_ERROR),
                aggregateId: 'order:' . $id,
            );

            if ($paymentDeclined) {
                throw new \RuntimeException('payment declined');
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }
    }

    /**
     * One pass of the worker: claim what is ready, deliver, acknowledge. A
     * message whose delivery failed stays in the outbox and is claimed again
     * after the retry delay. Run it from cron or in a loop, in as many
     * processes as needed — a claim hands each message to one of them.
     */
    public function work(): ProcessingResult
    {
        return $this->processor->process();
    }
}
