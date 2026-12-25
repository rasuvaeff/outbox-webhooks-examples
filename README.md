# Transactional outbox and webhooks: three runnable examples

[![examples](https://github.com/rasuvaeff/outbox-webhooks-examples/actions/workflows/examples.yml/badge.svg)](https://github.com/rasuvaeff/outbox-webhooks-examples/actions)

[Русская версия](README.ru.md)

The same small application three times — in plain PHP, in Symfony and in
Laravel. It places an order, records an event about it in the same database
transaction, and a worker delivers that event to a partner as a signed
webhook, surviving the partner's outage.

| Directory | Stack | Transaction | HTTP client |
|---|---|---|---|
| [`plain/`](plain) | PHP and PDO, no framework | `PDO::beginTransaction()` | Guzzle |
| [`symfony/`](symfony) | Symfony 7, Doctrine DBAL | `Connection::transactional()` | Symfony HttpClient |
| [`laravel/`](laravel) | Laravel 12 | `DB::transaction()` | Guzzle |
| [`receiver/`](receiver) | the partner's endpoint | — | — |

The packages behind it:
[rasuvaeff/outbox](https://github.com/rasuvaeff/outbox),
[rasuvaeff/outbox-pdo](https://github.com/rasuvaeff/outbox-pdo),
[rasuvaeff/webhooks](https://github.com/rasuvaeff/webhooks),
[rasuvaeff/webhooks-pdo](https://github.com/rasuvaeff/webhooks-pdo),
[rasuvaeff/outbox-webhooks-bridge](https://github.com/rasuvaeff/outbox-webhooks-bridge).

## What the examples show

1. **The write is transactional.** The order row and the outbox message are
   written through one connection inside one transaction. When the payment is
   declined the transaction rolls back and neither exists: the partner never
   hears about an order that did not happen.
2. **Nothing is sent in the request.** Placing an order does not call the
   partner. A worker claims the messages that are ready and delivers them.
3. **A failed delivery is retried.** While the partner answers 503 the message
   stays in the outbox with the attempt on record, is left alone until the
   retry delay has passed, and is delivered on a later pass.
4. **The partner verifies and deduplicates.** The receiver checks the
   [Standard Webhooks](https://www.standardwebhooks.com) signature over the raw
   body and refuses to handle one event id twice.

## Run it

Docker is enough; PHP on the host is not needed.

```bash
make install   # composer install in receiver/ and the three applications
make demo      # run all three end to end
```

Or one of them, with PHP 8.3+ and `pdo_sqlite` on the host:

```bash
(cd receiver && composer install) && (cd plain && composer install)
php demo.php plain      # or: symfony, laravel
```

`demo.php` starts the receiver, which answers 503 to its first two requests,
then drives the application through its own command line and checks what was
stored after every step:

```text
2. Three orders, the second one declined
    order 1 placed
    order 2 rolled back: payment declined
    order 3 placed
  ok   two orders and two messages: the declined order left neither

3. The worker while the partner is down
    published: 0, failed: 2
  ok   both messages are still pending, both attempts are on record

4. The worker again, before the retry delay has passed
    published: 0, failed: 0

5. The worker after the delay, the partner is back
    published: 2, failed: 0
  ok   the outbox is drained

6. What the partner saw
  ok   requests answered
  ok   events handled, each once
```

It exits non-zero when a step does not end the way it should; CI runs it for
every example on PHP 8.3 and 8.5.

## Where to look

| What | plain | symfony | laravel |
|---|---|---|---|
| The transactional write | `src/App.php`, `placeOrder()` | `src/Order/PlaceOrder.php` | `app/Order/PlaceOrder.php` |
| Wiring of the storages and the worker | `src/App.php`, constructor | `config/services.php` | `app/Providers/AppServiceProvider.php` |
| The tables | `src/App.php`, `createSchema()` | `src/Command/SetupCommand.php` | `database/migrations/` |
| One delivery attempt over HTTP | `src/HttpWebhookDispatcher.php` | `src/Webhook/HttpWebhookDispatcher.php` | `app/Webhook/HttpWebhookDispatcher.php` |
| The worker | `bin/app.php work` | `src/Command/OutboxWorkCommand.php` | `app/Console/Commands/OutboxWorkCommand.php` |

The receiving side is one file, [`receiver/public/index.php`](receiver/public/index.php).

## The one rule of the integration

The storages take a `\PDO` object. Give them **the PDO object of the
connection your business code writes through** — then a message recorded
inside your transaction is part of it:

| Stack | Where the PDO object comes from |
|---|---|
| plain PHP | the `PDO` you created |
| Doctrine DBAL | `$connection->getNativeConnection()` |
| Laravel | `DB::connection()->getPdo()` |

A second connection to the same database would work in every test and lose the
guarantee: the message would commit on its own. `requireTransaction: true` on
`PdoOutboxStorage` turns the other common mistake — recording outside any
transaction — into an exception.

## Running the commands by hand

Start the receiver in one terminal:

```bash
RECEIVER_SECRET=whsec_ZGVtby1zZWNyZXQtZGVtby1zZWNyZXQ= RECEIVER_STATE=/tmp/receiver.sqlite \
  php -S 127.0.0.1:8099 -t receiver/public
```

And the application in another — the defaults point at that address and secret:

| Step | plain | symfony | laravel |
|---|---|---|---|
| Create the tables | `php bin/app.php setup` | `php bin/console app:setup` | `php artisan migrate` |
| Place an order | `php bin/app.php order 1 500` | `php bin/console order:place 1 500` | `php artisan order:place 1 500` |
| …with a declined payment | add `--decline` | add `--decline` | add `--decline` |
| One pass of the worker | `php bin/app.php work` | `php bin/console outbox:work` | `php artisan outbox:work` |
| What is stored | `php bin/app.php status` | `php bin/console app:status` | `php artisan app:status` |

Configuration comes from the environment: `WEBHOOK_URL`, `WEBHOOK_SECRET`,
`OUTBOX_RETRY_DELAY` (seconds, 60 by default), and the database —
`APP_DATABASE` (a PDO DSN) in `plain/`, `DATABASE_URL` in `symfony/`,
`DB_CONNECTION` and `DB_DATABASE` in `laravel/`. The examples run on SQLite;
the packages support MySQL, MariaDB and PostgreSQL through the same code, and
the schema classes give the DDL for whichever the connection is.

## What a real application adds

- **An HTTP client that refuses private addresses.** An endpoint URL is input
  from whoever registered it. The examples allow `127.0.0.1` for the demo
  receiver (`allowPrivateNetwork: true`) and disable redirects; in production
  leave the flag off and use a client that pins the resolved address, such as
  [rasuvaeff/pinned-http-client](https://github.com/rasuvaeff/pinned-http-client).
- **Endpoints from a table.** The examples configure one endpoint in code;
  implement `WebhookEndpointProvider` over wherever partners register.
- **A schedule for the worker** — cron or a supervised loop — and for pruning:
  `deleteByStatus()` of the outbox storage and `deleteOlderThan()` of the
  delivery storage. Nothing prunes these tables by itself.
- **Several endpoints per event** retry together: see "Retry is
  all-or-nothing" in the bridge's README before relying on it.

## Dependencies are not locked

There are no `composer.lock` files. CI installs the newest releases on every
run and once a week, so a release of any of the packages that breaks an example
shows up here.

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
