<?php

declare(strict_types=1);

/**
 * The partner's webhook endpoint, as small as a correct one gets:
 *
 *  1. verify the signature over the raw body (Standard Webhooks);
 *  2. deduplicate on the event id — a sender that retries delivers twice;
 *  3. only then act on the event, and answer 2xx.
 *
 * Run it with PHP's built-in server:
 *
 *   RECEIVER_SECRET=whsec_... RECEIVER_STATE=/tmp/receiver.sqlite \
 *     php -S 127.0.0.1:8099 -t receiver/public
 *
 * RECEIVER_FAIL_FIRST=N makes it answer 503 to its first N requests — the
 * outage the examples recover from.
 */

use Psr\Clock\ClockInterface;
use Rasuvaeff\Webhooks\ReplayGuard;
use Rasuvaeff\Webhooks\StandardWebhooksVerifier;
use Rasuvaeff\Webhooks\WebhookSecrets;
use Rasuvaeff\WebhooksPdo\PdoNonceStorage;
use Rasuvaeff\WebhooksPdo\WebhookSchema;

require dirname(__DIR__) . '/vendor/autoload.php';

$respond = static function (int $status, string $text): never {
    http_response_code($status);
    header('Content-Type: text/plain');
    echo $text, "\n";

    exit;
};

$clock = new class implements ClockInterface {
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
};

$state = new PDO('sqlite:' . (getenv('RECEIVER_STATE') ?: sys_get_temp_dir() . '/receiver.sqlite'));
$state->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$state->exec('PRAGMA busy_timeout = 5000');
$state->exec('CREATE TABLE IF NOT EXISTS requests (id INTEGER PRIMARY KEY AUTOINCREMENT, answer INTEGER NOT NULL)');
$state->exec('CREATE TABLE IF NOT EXISTS received (event_id TEXT PRIMARY KEY, event_type TEXT NOT NULL, payload TEXT NOT NULL)');

if ($state->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'webhook_nonces'")->fetchColumn() === 0) {
    WebhookSchema::create($state);
}

$answer = static function (int $status, string $text) use ($state, $respond): never {
    $state->prepare('INSERT INTO requests (answer) VALUES (?)')->execute([$status]);
    $respond($status, $text);
};

// the scripted outage
$seen = (int) $state->query('SELECT COUNT(*) FROM requests')->fetchColumn();

if ($seen < (int) getenv('RECEIVER_FAIL_FIRST')) {
    $answer(503, 'down for maintenance');
}

// 1. the signature covers the raw body: read it as it came, never re-encode
$payload = (string) file_get_contents('php://input');
$headers = [];

foreach ($_SERVER as $name => $value) {
    if (str_starts_with($name, 'HTTP_')) {
        $headers[str_replace('_', '-', substr($name, 5))] = (string) $value;
    }
}

$verified = (new StandardWebhooksVerifier(clock: $clock))->verify(
    payload: $payload,
    headers: $headers,
    secrets: new WebhookSecrets((string) getenv('RECEIVER_SECRET')),
);

if ($verified === null) {
    $answer(401, 'signature rejected');
}

// 2. a retry of something already handled is answered 2xx and not handled again
$guard = new ReplayGuard(new PdoNonceStorage($state, $clock));

try {
    $guard->accept($verified->eventId);
} catch (RuntimeException) {
    $answer(200, 'duplicate, already handled');
}

// 3. the event itself
$state->prepare('INSERT INTO received (event_id, event_type, payload) VALUES (?, ?, ?)')
    ->execute([$verified->eventId, $headers['X-WEBHOOK-EVENT'] ?? '', $payload]);

$answer(200, 'accepted');
