<?php

declare(strict_types=1);

namespace App\Command;

use Rasuvaeff\Outbox\Processor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * One pass of the worker: claim what is ready, deliver, acknowledge. A message
 * whose delivery failed stays in the outbox and is claimed again after the
 * retry delay. Run it from cron or under a supervisor in a loop, in as many
 * processes as needed — a claim hands each message to one of them.
 */
#[AsCommand(name: 'outbox:work', description: 'Deliver the outbox messages that are ready')]
final class OutboxWorkCommand extends Command
{
    public function __construct(private readonly Processor $processor)
    {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->processor->process();

        $output->writeln("published: {$result->published}, failed: {$result->failed}");

        return Command::SUCCESS;
    }
}
