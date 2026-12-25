<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Rasuvaeff\Outbox\Processor;

/**
 * One pass of the worker: claim what is ready, deliver, acknowledge. A message
 * whose delivery failed stays in the outbox and is claimed again after the
 * retry delay. Schedule it every minute (`Schedule::command('outbox:work')`)
 * or run it in a loop under a supervisor, in as many processes as needed — a
 * claim hands each message to one of them.
 */
final class OutboxWorkCommand extends Command
{
    protected $signature = 'outbox:work';

    protected $description = 'Deliver the outbox messages that are ready';

    public function handle(Processor $processor): int
    {
        $result = $processor->process();

        $this->line("published: {$result->published}, failed: {$result->failed}");

        return self::SUCCESS;
    }
}
