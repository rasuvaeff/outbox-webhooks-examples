<?php

declare(strict_types=1);

namespace App\Command;

use App\Order\PlaceOrder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Stands in for the controller of a real application.
 */
#[AsCommand(name: 'order:place', description: 'Place an order and record its event in the same transaction')]
final class PlaceOrderCommand extends Command
{
    public function __construct(private readonly PlaceOrder $placeOrder)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('id', InputArgument::REQUIRED)
            ->addArgument('total', InputArgument::REQUIRED)
            ->addOption('decline', mode: InputOption::VALUE_NONE, description: 'The payment is declined: the transaction rolls back');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = (int) $input->getArgument('id');

        try {
            ($this->placeOrder)($id, (int) $input->getArgument('total'), paymentDeclined: (bool) $input->getOption('decline'));
        } catch (\RuntimeException $e) {
            $output->writeln("order {$id} rolled back: {$e->getMessage()}");

            return Command::FAILURE;
        }

        $output->writeln("order {$id} placed");

        return Command::SUCCESS;
    }
}
