<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Rasuvaeff\Outbox\ManageableStorageInterface;

final class StatusCommand extends Command
{
    protected $signature = 'app:status';

    protected $description = 'What is stored, as JSON';

    public function handle(ManageableStorageInterface $outbox): int
    {
        $stats = $outbox->stats();
        $deliveries = DB::table('webhook_deliveries')->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');

        $this->line(json_encode([
            'orders' => DB::table('orders')->count(),
            'outbox' => ['pending' => $stats->pending, 'published' => $stats->published, 'failed' => $stats->failed],
            'deliveries' => ['delivered' => (int) ($deliveries['delivered'] ?? 0), 'failed' => (int) ($deliveries['failed'] ?? 0)],
        ], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
