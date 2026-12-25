<?php

declare(strict_types=1);

/**
 * The application's command line:
 *
 *   php bin/app.php setup                      create the tables
 *   php bin/app.php order <id> <total>         place an order
 *   php bin/app.php order <id> <total> --decline   …whose payment is declined
 *   php bin/app.php work                       one pass of the outbox worker
 *   php bin/app.php status                     what is stored, as JSON
 *
 * Configuration comes from the environment: APP_DATABASE (a PDO DSN),
 * WEBHOOK_URL, WEBHOOK_SECRET, OUTBOX_RETRY_DELAY (seconds).
 */

use App\App;

require dirname(__DIR__) . '/vendor/autoload.php';

$pdo = new PDO(getenv('APP_DATABASE') ?: 'sqlite:' . dirname(__DIR__) . '/var/app.sqlite');
// the storages rely on exceptions: a failed statement must not pass silently
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$app = new App(
    pdo: $pdo,
    endpointUrl: getenv('WEBHOOK_URL') ?: 'http://127.0.0.1:8099/',
    secret: getenv('WEBHOOK_SECRET') ?: 'whsec_ZGVtby1zZWNyZXQtZGVtby1zZWNyZXQ=',
    retryDelaySeconds: (int) (getenv('OUTBOX_RETRY_DELAY') ?: 60),
);

switch ($argv[1] ?? '') {
    case 'setup':
        $app->createSchema();
        echo "tables created\n";

        break;

    case 'order':
        [$id, $total] = [(int) ($argv[2] ?? 0), (int) ($argv[3] ?? 0)];

        try {
            $app->placeOrder($id, $total, paymentDeclined: in_array('--decline', $argv, true));
        } catch (RuntimeException $e) {
            echo "order {$id} rolled back: {$e->getMessage()}\n";

            exit(1);
        }

        echo "order {$id} placed\n";

        break;

    case 'work':
        $result = $app->work();
        echo "published: {$result->published}, failed: {$result->failed}\n";

        break;

    case 'status':
        $stats = $app->outboxStorage->stats();
        $deliveries = $pdo->query('SELECT status, COUNT(*) FROM webhook_deliveries GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);

        echo json_encode([
            'orders' => (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn(),
            'outbox' => ['pending' => $stats->pending, 'published' => $stats->published, 'failed' => $stats->failed],
            'deliveries' => ['delivered' => (int) ($deliveries['delivered'] ?? 0), 'failed' => (int) ($deliveries['failed'] ?? 0)],
        ], JSON_THROW_ON_ERROR), "\n";

        break;

    default:
        fwrite(STDERR, "usage: php bin/app.php setup|order <id> <total> [--decline]|work|status\n");

        exit(2);
}
