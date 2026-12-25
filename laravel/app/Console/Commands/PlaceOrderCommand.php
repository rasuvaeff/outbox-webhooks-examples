<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Order\PlaceOrder;
use Illuminate\Console\Command;

/**
 * Stands in for the controller of a real application.
 */
final class PlaceOrderCommand extends Command
{
    protected $signature = 'order:place {id} {total} {--decline : The payment is declined: the transaction rolls back}';

    protected $description = 'Place an order and record its event in the same transaction';

    public function handle(PlaceOrder $placeOrder): int
    {
        $id = (int) $this->argument('id');

        try {
            $placeOrder($id, (int) $this->argument('total'), paymentDeclined: (bool) $this->option('decline'));
        } catch (\RuntimeException $e) {
            $this->line("order {$id} rolled back: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->line("order {$id} placed");

        return self::SUCCESS;
    }
}
