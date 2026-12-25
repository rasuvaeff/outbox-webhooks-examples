<?php

declare(strict_types=1);

namespace App\Webhook;

use App\Order\PlaceOrder;
use Rasuvaeff\OutboxWebhooksBridge\ConfigWebhookEndpointProvider;
use Rasuvaeff\Webhooks\WebhookEndpoint;

/**
 * Who receives which event. A real application reads this from the table
 * where partners register their endpoints: implement `WebhookEndpointProvider`
 * over it and alias the interface to that service.
 */
final readonly class Endpoints
{
    public static function fromConfiguration(string $url, #[\SensitiveParameter] string $secret): ConfigWebhookEndpointProvider
    {
        return new ConfigWebhookEndpointProvider(map: [
            PlaceOrder::EVENT => [
                // allowPrivateNetwork: the demo receiver listens on 127.0.0.1;
                // leave it off for endpoints registered by other people
                new WebhookEndpoint(url: $url, secret: $secret, allowPrivateNetwork: true),
            ],
        ]);
    }
}
