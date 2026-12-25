<?php

declare(strict_types=1);

namespace App\Order;

use Doctrine\DBAL\Connection;
use Rasuvaeff\Outbox\Outbox;

/**
 * The order and its event are written in one transaction: both commit, or
 * neither does. Nothing is sent here — a request never waits for a partner,
 * and a partner never hears about an order that was rolled back.
 */
final readonly class PlaceOrder
{
    public const string EVENT = 'order.placed';

    public function __construct(
        private Connection $connection,
        private Outbox $outbox,
    ) {}

    /**
     * @throws \RuntimeException when the payment is declined; nothing is stored then
     */
    public function __invoke(int $id, int $total, bool $paymentDeclined = false): void
    {
        $this->connection->transactional(function () use ($id, $total, $paymentDeclined): void {
            $this->connection->insert('orders', ['id' => $id, 'total' => $total]);

            // goes through the PDO object of this very connection, so it is
            // part of the transaction around this callback
            $this->outbox->record(
                type: self::EVENT,
                payload: json_encode(['orderId' => $id, 'total' => $total], JSON_THROW_ON_ERROR),
                aggregateId: 'order:' . $id,
            );

            if ($paymentDeclined) {
                throw new \RuntimeException('payment declined');
            }
        });
    }
}
