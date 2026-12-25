# AGENTS.md — outbox-webhooks-examples

Guidance for AI agents working on this repository. Read before changing code.

## What this is

Three runnable applications that do the same thing with `rasuvaeff/outbox`,
`rasuvaeff/outbox-pdo`, `rasuvaeff/webhooks`, `rasuvaeff/webhooks-pdo` and
`rasuvaeff/outbox-webhooks-bridge`: plain PHP (`plain/`), Symfony (`symfony/`)
and Laravel (`laravel/`). `receiver/` is the partner's endpoint, `demo.php`
runs one application end to end and checks the outcome.

This is not a Composer package: nothing here is published on Packagist and
there is no `composer build`.

## Golden rules

1. **Verification is `make demo`.** All three applications must end with
   "All checks passed". Never claim "done" without a fresh run.
2. **The three applications stay in step.** Same scenario, same command
   contract (below), same comments where the code is the same. A change to one
   is a change to all three, and to both READMEs.
3. **An example is copied into production code.** Keep `requireTransaction:
   true`, the `types:` scope of the `Processor`, `allow_redirects: false` and
   the comment at `allowPrivateNetwork: true`. Do not simplify them away.
4. **No lock files.** CI installs the newest releases on every run and weekly:
   the examples are also the check that the published packages still fit
   together.

## The command contract `demo.php` relies on

| Step | plain | symfony | laravel |
|---|---|---|---|
| tables | `bin/app.php setup` | `bin/console app:setup` | `artisan migrate --force` |
| order | `bin/app.php order <id> <total> [--decline]` | `bin/console order:place …` | `artisan order:place …` |
| worker | `bin/app.php work` | `bin/console outbox:work` | `artisan outbox:work` |
| status | `bin/app.php status` | `bin/console app:status` | `artisan app:status` |

- A declined order exits non-zero and prints `rolled back: payment declined`.
- The worker prints `published: N, failed: M`.
- Status prints one JSON object: `orders`, `outbox.{pending,published,failed}`,
  `deliveries.{delivered,failed}`.
- Configuration comes from the environment: `WEBHOOK_URL`, `WEBHOOK_SECRET`,
  `OUTBOX_RETRY_DELAY`, and the database as each framework names it
  (`APP_DATABASE`, `DATABASE_URL`, `DB_DATABASE`).

## Commands

```bash
make install        # composer install in receiver/ and the three applications
make demo           # all three, end to end
make demo-symfony   # one of them
make lint
```

## Invariants & gotchas

- The storages must get the PDO object of the framework's connection
  (`Connection::getNativeConnection()` in Doctrine DBAL, `DB::getPdo()` in
  Laravel). A second connection would put the outbox row outside the business
  transaction and the example would still look as if it worked.
- Symfony: `PDO` is a service built by a factory and needs its class named in
  the definition; `Psr18Client` must not be aliased as the PSR-17 factories
  (it takes them in its constructor — a circular reference).
- Laravel: storages are `scoped`, because the PDO object changes on reconnect.
- The receiver answers 503 to its first `RECEIVER_FAIL_FIRST` requests. The
  demo depends on exactly two failures followed by two successes.
- CI workflows are SHA-pinned, `permissions: { contents: read }`,
  `persist-credentials: false`. Verify with `zizmor --persona=auditor .github/`.

## When you finish

- Update `README.md` **and `README.ru.md`** in the same commit.
- Re-run `make demo` and paste the output.
