# Транзакционный outbox и вебхуки: три исполняемых примера

[![examples](https://github.com/rasuvaeff/outbox-webhooks-examples/actions/workflows/examples.yml/badge.svg)](https://github.com/rasuvaeff/outbox-webhooks-examples/actions)

[English version](README.md)

Одно и то же небольшое приложение трижды: на чистом PHP, на Symfony и на
Laravel. Оно оформляет заказ, записывает событие о нём в той же транзакции
базы, а воркер доставляет это событие партнёру подписанным вебхуком и
переживает сбой на стороне партнёра.

| Каталог | Стек | Транзакция | HTTP-клиент |
|---|---|---|---|
| [`plain/`](plain) | PHP и PDO, без фреймворка | `PDO::beginTransaction()` | Guzzle |
| [`symfony/`](symfony) | Symfony 7, Doctrine DBAL | `Connection::transactional()` | Symfony HttpClient |
| [`laravel/`](laravel) | Laravel 12 | `DB::transaction()` | Guzzle |
| [`receiver/`](receiver) | эндпоинт партнёра | — | — |

Пакеты, на которых это построено:
[rasuvaeff/outbox](https://github.com/rasuvaeff/outbox),
[rasuvaeff/outbox-pdo](https://github.com/rasuvaeff/outbox-pdo),
[rasuvaeff/webhooks](https://github.com/rasuvaeff/webhooks),
[rasuvaeff/webhooks-pdo](https://github.com/rasuvaeff/webhooks-pdo),
[rasuvaeff/outbox-webhooks-bridge](https://github.com/rasuvaeff/outbox-webhooks-bridge).

## Что показывают примеры

1. **Запись транзакционна.** Строка заказа и сообщение outbox пишутся через
   одно соединение в одной транзакции. Если оплата отклонена, транзакция
   откатывается и нет ни того, ни другого: партнёр не узнает о заказе, которого
   не было.
2. **В запросе ничего не отправляется.** Оформление заказа не обращается к
   партнёру. Готовые сообщения захватывает и доставляет воркер.
3. **Неудачная доставка повторяется.** Пока партнёр отвечает 503, сообщение
   остаётся в outbox с записью о попытке, не трогается до истечения задержки и
   доставляется на одном из следующих проходов.
4. **Партнёр проверяет подпись и отсекает повторы.** Получатель проверяет
   подпись [Standard Webhooks](https://www.standardwebhooks.com) по сырому телу
   запроса и не обрабатывает один id события дважды.

## Запуск

Достаточно Docker, PHP на хосте не нужен.

```bash
make install   # composer install in receiver/ and the three applications
make demo      # run all three end to end
```

Или один пример, если на хосте есть PHP 8.3+ и `pdo_sqlite`:

```bash
(cd receiver && composer install) && (cd plain && composer install)
php demo.php plain      # or: symfony, laravel
```

`demo.php` запускает получателя, который на первые два запроса отвечает 503,
затем управляет приложением через его собственную командную строку и после
каждого шага проверяет, что сохранено:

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

Скрипт завершается с ненулевым кодом, если шаг закончился не так, как должен;
CI запускает его для каждого примера на PHP 8.3 и 8.5.

## Куда смотреть

| Что | plain | symfony | laravel |
|---|---|---|---|
| Транзакционная запись | `src/App.php`, `placeOrder()` | `src/Order/PlaceOrder.php` | `app/Order/PlaceOrder.php` |
| Сборка хранилищ и воркера | `src/App.php`, конструктор | `config/services.php` | `app/Providers/AppServiceProvider.php` |
| Таблицы | `src/App.php`, `createSchema()` | `src/Command/SetupCommand.php` | `database/migrations/` |
| Одна попытка доставки по HTTP | `src/HttpWebhookDispatcher.php` | `src/Webhook/HttpWebhookDispatcher.php` | `app/Webhook/HttpWebhookDispatcher.php` |
| Воркер | `bin/app.php work` | `src/Command/OutboxWorkCommand.php` | `app/Console/Commands/OutboxWorkCommand.php` |

Принимающая сторона — один файл, [`receiver/public/index.php`](receiver/public/index.php).

## Единственное правило интеграции

Хранилища принимают объект `\PDO`. Дайте им **объект PDO того соединения,
через которое пишет ваш бизнес-код** — тогда сообщение, записанное внутри
вашей транзакции, становится её частью:

| Стек | Откуда берётся объект PDO |
|---|---|
| чистый PHP | `PDO`, который вы создали |
| Doctrine DBAL | `$connection->getNativeConnection()` |
| Laravel | `DB::connection()->getPdo()` |

Второе соединение с той же базой пройдёт любые тесты и потеряет гарантию:
сообщение закоммитится само по себе. `requireTransaction: true` у
`PdoOutboxStorage` превращает другую частую ошибку — запись вне транзакции — в
исключение.

## Запуск команд вручную

В одном терминале запустите получателя:

```bash
RECEIVER_SECRET=whsec_ZGVtby1zZWNyZXQtZGVtby1zZWNyZXQ= RECEIVER_STATE=/tmp/receiver.sqlite \
  php -S 127.0.0.1:8099 -t receiver/public
```

В другом — приложение; значения по умолчанию указывают на этот адрес и секрет:

| Шаг | plain | symfony | laravel |
|---|---|---|---|
| Создать таблицы | `php bin/app.php setup` | `php bin/console app:setup` | `php artisan migrate` |
| Оформить заказ | `php bin/app.php order 1 500` | `php bin/console order:place 1 500` | `php artisan order:place 1 500` |
| …с отклонённой оплатой | добавить `--decline` | добавить `--decline` | добавить `--decline` |
| Один проход воркера | `php bin/app.php work` | `php bin/console outbox:work` | `php artisan outbox:work` |
| Что сохранено | `php bin/app.php status` | `php bin/console app:status` | `php artisan app:status` |

Настройки берутся из окружения: `WEBHOOK_URL`, `WEBHOOK_SECRET`,
`OUTBOX_RETRY_DELAY` (секунды, по умолчанию 60) и база — `APP_DATABASE` (DSN
для PDO) в `plain/`, `DATABASE_URL` в `symfony/`, `DB_CONNECTION` и
`DB_DATABASE` в `laravel/`. Примеры работают на SQLite; пакеты тем же кодом
поддерживают MySQL, MariaDB и PostgreSQL, а классы схемы отдают DDL для той
базы, к которой подключено соединение.

## Что добавит настоящее приложение

- **HTTP-клиент, который отказывает частным адресам.** URL эндпоинта — это
  ввод того, кто его зарегистрировал. Примеры разрешают `127.0.0.1` ради
  демонстрационного получателя (`allowPrivateNetwork: true`) и отключают
  редиректы; в продакшене флаг не включайте и берите клиент, закрепляющий
  разрешённый адрес, например
  [rasuvaeff/pinned-http-client](https://github.com/rasuvaeff/pinned-http-client).
- **Эндпоинты из таблицы.** В примерах один эндпоинт задан в коде; реализуйте
  `WebhookEndpointProvider` поверх того места, где партнёры их регистрируют.
- **Расписание для воркера** — cron или цикл под супервизором — и для очистки:
  `deleteByStatus()` у хранилища outbox и `deleteOlderThan()` у хранилища
  доставок. Сами эти таблицы никто не чистит.
- **Несколько эндпоинтов на одно событие** повторяются вместе: прежде чем на
  это полагаться, прочитайте раздел «Retry is all-or-nothing» в README моста.

## Зависимости не зафиксированы

Файлов `composer.lock` нет. CI ставит свежие версии при каждом запуске и раз в
неделю, поэтому выпуск любого из пакетов, ломающий пример, будет виден здесь.

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
