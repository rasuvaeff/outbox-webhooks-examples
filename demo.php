<?php

declare(strict_types=1);

/**
 * Runs one example end to end and checks what it did:
 *
 *   php demo.php plain|symfony|laravel
 *
 *  1. starts the partner's endpoint, which answers 503 to its first two requests;
 *  2. places three orders — the payment of the second is declined;
 *  3. runs the worker: both deliveries fail, both messages stay in the outbox;
 *  4. runs it again at once: nothing is retried before the delay has passed;
 *  5. waits, runs it again: both are delivered, each exactly once.
 *
 * Every application is driven through its own command line, so what is
 * checked here is what a deployment would run. Exits non-zero when a step
 * does not end the way it should.
 */

use Rasuvaeff\Webhooks\StandardWebhooksSigner;

require __DIR__ . '/receiver/vendor/autoload.php';

const RETRY_DELAY = 2;

$commands = [
    'plain' => [
        'dir' => __DIR__ . '/plain',
        'setup' => ['bin/app.php', 'setup'],
        'order' => ['bin/app.php', 'order'],
        'decline' => '--decline',
        'work' => ['bin/app.php', 'work'],
        'status' => ['bin/app.php', 'status'],
    ],
    'symfony' => [
        'dir' => __DIR__ . '/symfony',
        'setup' => ['bin/console', 'app:setup'],
        'order' => ['bin/console', 'order:place'],
        'decline' => '--decline',
        'work' => ['bin/console', 'outbox:work'],
        'status' => ['bin/console', 'app:status'],
    ],
    'laravel' => [
        'dir' => __DIR__ . '/laravel',
        'setup' => ['artisan', 'migrate', '--force'],
        'order' => ['artisan', 'order:place'],
        'decline' => '--decline',
        'work' => ['artisan', 'outbox:work'],
        'status' => ['artisan', 'app:status'],
    ],
];

$app = $commands[$argv[1] ?? ''] ?? null;

if ($app === null) {
    fwrite(STDERR, "usage: php demo.php plain|symfony|laravel\n");

    exit(2);
}

$work = sys_get_temp_dir() . '/outbox-demo-' . bin2hex(random_bytes(4));
mkdir($work);

$port = (static function (): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($socket, false), strlen('127.0.0.1:'));
    fclose($socket);

    return $port;
})();

$secret = StandardWebhooksSigner::generateSecret();
$environment = [
    'APP_DATABASE' => 'sqlite:' . $work . '/app.sqlite',
    'DB_DATABASE' => $work . '/app.sqlite',
    'DATABASE_URL' => 'sqlite:///' . $work . '/app.sqlite',
    'WEBHOOK_URL' => "http://127.0.0.1:{$port}/",
    'WEBHOOK_SECRET' => $secret,
    'OUTBOX_RETRY_DELAY' => (string) RETRY_DELAY,
] + getenv();

$receiver = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', __DIR__ . '/receiver/public'],
    [1 => ['file', $work . '/receiver.log', 'a'], 2 => ['file', $work . '/receiver.log', 'a']],
    $pipes,
    null,
    ['RECEIVER_SECRET' => $secret, 'RECEIVER_STATE' => $work . '/receiver.sqlite', 'RECEIVER_FAIL_FIRST' => '2'] + getenv(),
);

for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; ++$i) {
    usleep(100_000);
}

/**
 * @param list<string> $command
 *
 * @return array{int, string} exit code and output
 */
$run = static function (array $command, string ...$arguments) use ($app, $environment): array {
    $process = proc_open(
        [PHP_BINARY, ...$command, ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $app['dir'],
        $environment,
    );
    $output = trim(stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
    $code = proc_close($process);
    echo '  $ ', implode(' ', [...$command, ...$arguments]), "\n", preg_replace('/^/m', '    ', $output), "\n";

    return [$code, $output];
};

$failures = 0;
$check = static function (string $what, mixed $actual, mixed $expected) use (&$failures): void {
    $ok = $actual === $expected;
    $failures += $ok ? 0 : 1;
    echo $ok ? '  ok   ' : '  FAIL ', $what, $ok ? '' : ': expected ' . json_encode($expected) . ', got ' . json_encode($actual), "\n";
};
$status = static function () use ($run, $app): array {
    [, $output] = $run($app['status']);
    preg_match('/\{.*\}/s', $output, $json);

    return json_decode($json[0] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
};
$worked = static function (string $output): array {
    preg_match('/published: (\d+), failed: (\d+)/', $output, $m);

    return [(int) ($m[1] ?? -1), (int) ($m[2] ?? -1)];
};

try {
    echo "1. Tables\n";
    $check('setup succeeds', $run($app['setup'])[0], 0);

    echo "\n2. Three orders, the second one declined\n";
    $check('order 1 is placed', $run($app['order'], '1', '500')[0], 0);
    [$code, $output] = $run($app['order'], '2', '900', $app['decline']);
    $check('order 2 is refused', [$code !== 0, str_contains($output, 'rolled back: payment declined')], [true, true]);
    $check('order 3 is placed', $run($app['order'], '3', '120')[0], 0);
    $check(
        'two orders and two messages: the declined order left neither',
        $status(),
        ['orders' => 2, 'outbox' => ['pending' => 2, 'published' => 0, 'failed' => 0], 'deliveries' => ['delivered' => 0, 'failed' => 0]],
    );

    echo "\n3. The worker while the partner is down\n";
    $check('nothing is published', $worked($run($app['work'])[1])[0], 0);
    $check(
        'both messages are still pending, both attempts are on record',
        $status(),
        ['orders' => 2, 'outbox' => ['pending' => 2, 'published' => 0, 'failed' => 0], 'deliveries' => ['delivered' => 0, 'failed' => 2]],
    );

    echo "\n4. The worker again, before the retry delay has passed\n";
    $check('nothing is claimed', $worked($run($app['work'])[1]), [0, 0]);

    echo "\n5. The worker after the delay, the partner is back\n";
    sleep(RETRY_DELAY + 1);
    $check('both are published', $worked($run($app['work'])[1]), [2, 0]);
    $check(
        'the outbox is drained',
        $status(),
        ['orders' => 2, 'outbox' => ['pending' => 0, 'published' => 2, 'failed' => 0], 'deliveries' => ['delivered' => 2, 'failed' => 2]],
    );

    echo "\n6. What the partner saw\n";
    $partner = new PDO('sqlite:' . $work . '/receiver.sqlite');
    $check('requests answered', $partner->query('SELECT answer FROM requests ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), [503, 503, 200, 200]);
    $received = $partner->query('SELECT payload FROM received ORDER BY payload')->fetchAll(PDO::FETCH_COLUMN);
    $check('events handled, each once', array_map(static fn(string $p): int => json_decode($p, true)['orderId'], $received), [1, 3]);
} finally {
    proc_terminate($receiver);
    proc_close($receiver);
    array_map(unlink(...), glob($work . '/*') ?: []);
    rmdir($work);
}

echo "\n", $failures === 0 ? "All checks passed.\n" : "{$failures} check(s) failed.\n";

exit($failures === 0 ? 0 : 1);
