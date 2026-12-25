<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\DBAL\Connection;
use Rasuvaeff\Outbox\ManageableStorageInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:status', description: 'What is stored, as JSON')]
final class StatusCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ManageableStorageInterface $outbox,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $stats = $this->outbox->stats();
        $deliveries = $this->connection->fetchAllKeyValue('SELECT status, COUNT(*) FROM webhook_deliveries GROUP BY status');

        $output->writeln(json_encode([
            'orders' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM orders'),
            'outbox' => ['pending' => $stats->pending, 'published' => $stats->published, 'failed' => $stats->failed],
            'deliveries' => ['delivered' => (int) ($deliveries['delivered'] ?? 0), 'failed' => (int) ($deliveries['failed'] ?? 0)],
        ], JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    }
}
