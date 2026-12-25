<?php

declare(strict_types=1);

namespace App\Command;

use PDO;
use Rasuvaeff\OutboxPdo\OutboxSchema;
use Rasuvaeff\WebhooksPdo\WebhookSchema;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Creates the tables. With Doctrine Migrations, put the statements of
 * `OutboxSchema::forConnection($pdo)` and `WebhookSchema::forConnection($pdo)`
 * into a migration instead: the packages give the DDL and run no migrations
 * of their own.
 */
#[AsCommand(name: 'app:setup', description: 'Create the tables of the example')]
final class SetupCommand extends Command
{
    public function __construct(private readonly PDO $pdo)
    {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS orders (id INTEGER PRIMARY KEY, total INTEGER NOT NULL)');
        OutboxSchema::create($this->pdo);
        WebhookSchema::create($this->pdo);

        $output->writeln('tables created');

        return Command::SUCCESS;
    }
}
