<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Rasuvaeff\OutboxPdo\OutboxSchema;
use Rasuvaeff\WebhooksPdo\WebhookSchema;

/**
 * The packages give the DDL for the connection's database and run no
 * migrations of their own: the statements go into yours.
 */
return new class extends Migration {
    public function up(): void
    {
        $pdo = DB::connection()->getPdo();

        foreach ([...OutboxSchema::forConnection($pdo), ...WebhookSchema::forConnection($pdo)] as $statement) {
            DB::unprepared($statement);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_nonces');
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('outbox');
    }
};
