<?php

declare(strict_types=1);

namespace App\Webhook;

use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\Webhooks\WebhookDispatcher;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Rasuvaeff\Webhooks\WebhookSigner;

/**
 * One delivery attempt over any PSR-18 client.
 *
 * `rasuvaeff/webhooks` ships the interface and no HTTP client. In production
 * give this class a client that refuses private addresses and redirects —
 * `rasuvaeff/pinned-http-client` is one: an endpoint URL is input from whoever
 * registered it.
 */
final readonly class HttpWebhookDispatcher implements WebhookDispatcher
{
    public function __construct(
        private ClientInterface $httpClient,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        private WebhookSigner $signer,
        private ClockInterface $clock,
    ) {}

    #[\Override]
    public function dispatch(WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery): WebhookDelivery
    {
        $now = $this->clock->now();
        $request = $this->requestFactory
            ->createRequest('POST', $endpoint->getUrl())
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Webhook-Event', $event->getType())
            ->withBody($this->streamFactory->createStream($event->getPayload()));

        // the signer owns the wire format, header names included; a retry is signed anew
        foreach ($this->signer->sign(event: $event, endpoint: $endpoint, at: $now) as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        try {
            $statusCode = $this->httpClient->sendRequest($request)->getStatusCode();
        } catch (ClientExceptionInterface) {
            // fixed text: the exception message names the address that was tried
            return $delivery->withAttempt(at: $now, error: 'Request not sent');
        }

        if ($statusCode >= 200 && $statusCode < 300) {
            return $delivery->withAttempt(at: $now)->withStatus(status: WebhookDeliveryStatus::Delivered);
        }

        return $delivery->withAttempt(at: $now, error: 'HTTP ' . $statusCode);
    }
}
