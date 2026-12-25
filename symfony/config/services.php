<?php

declare(strict_types=1);

use App\Webhook\Endpoints;
use App\Webhook\HttpWebhookDispatcher;
use App\Webhook\ProcessorFactory;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Rasuvaeff\Outbox\ManageableStorageInterface;
use Rasuvaeff\Outbox\Outbox;
use Rasuvaeff\Outbox\Processor;
use Rasuvaeff\Outbox\PublisherInterface;
use Rasuvaeff\Outbox\StorageInterface;
use Rasuvaeff\OutboxPdo\PdoOutboxStorage;
use Rasuvaeff\OutboxWebhooksBridge\ConfigWebhookEndpointProvider;
use Rasuvaeff\OutboxWebhooksBridge\OutboxWebhookPublisher;
use Rasuvaeff\OutboxWebhooksBridge\WebhookEndpointProvider;
use Rasuvaeff\Webhooks\StandardWebhooksSigner;
use Rasuvaeff\Webhooks\WebhookDeliveryStorage;
use Rasuvaeff\Webhooks\WebhookDispatcher;
use Rasuvaeff\Webhooks\WebhookSigner;
use Rasuvaeff\WebhooksPdo\PdoWebhookDeliveryStorage;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $container->parameters()
        ->set('env(DATABASE_URL)', 'sqlite:///%kernel.project_dir%/var/app.sqlite')
        ->set('env(WEBHOOK_URL)', 'http://127.0.0.1:8099/')
        ->set('env(WEBHOOK_SECRET)', 'whsec_ZGVtby1zZWNyZXQtZGVtby1zZWNyZXQ=')
        ->set('env(OUTBOX_RETRY_DELAY)', '60');

    $services = $container->services()->defaults()->autowire()->autoconfigure();

    $services->load('App\\', '../src/')->exclude('../src/Kernel.php');

    // The storages take the PDO object of the Doctrine connection — the same
    // one `Connection::transactional()` opens its transaction on. That is the
    // whole integration: a message recorded inside the callback commits or
    // rolls back with everything else the callback wrote.
    $services->set(PDO::class, PDO::class)->factory([service('doctrine.dbal.default_connection'), 'getNativeConnection']);

    // --- outbox ---------------------------------------------------------------
    $services->set(PdoOutboxStorage::class)
        // a record() outside a transaction throws instead of silently losing the guarantee
        ->arg('$requireTransaction', true);
    $services->alias(StorageInterface::class, PdoOutboxStorage::class);
    $services->alias(ManageableStorageInterface::class, PdoOutboxStorage::class);
    $services->set(Outbox::class);

    // --- webhooks ---------------------------------------------------------------
    $services->set(PdoWebhookDeliveryStorage::class);
    $services->alias(WebhookDeliveryStorage::class, PdoWebhookDeliveryStorage::class);
    $services->set(StandardWebhooksSigner::class);
    $services->alias(WebhookSigner::class, StandardWebhooksSigner::class);

    // the PSR-18 client is `psr18.http_client`, which the framework registers
    // over its own HTTP client; the PSR-17 factories come from nyholm/psr7
    $services->set(Psr17Factory::class);
    $services->alias(RequestFactoryInterface::class, Psr17Factory::class);
    $services->alias(StreamFactoryInterface::class, Psr17Factory::class);

    $services->set(ConfigWebhookEndpointProvider::class)
        ->factory([Endpoints::class, 'fromConfiguration'])
        ->args(['%env(WEBHOOK_URL)%', '%env(WEBHOOK_SECRET)%']);
    $services->alias(WebhookEndpointProvider::class, ConfigWebhookEndpointProvider::class);

    $services->alias(WebhookDispatcher::class, HttpWebhookDispatcher::class);

    // --- the bridge: the outbox worker delivers webhooks -------------------------
    $services->set(OutboxWebhookPublisher::class);
    $services->alias(PublisherInterface::class, OutboxWebhookPublisher::class);
    $services->set(Processor::class)
        ->factory([ProcessorFactory::class, 'create'])
        ->arg('$retryDelaySeconds', '%env(int:OUTBOX_RETRY_DELAY)%');
};
