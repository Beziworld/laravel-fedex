<?php

declare(strict_types=1);

namespace Beziworld\Fedex\Webhooks;

use Beziworld\Fedex\Data\WebhookEvent;
use Beziworld\Fedex\Events\ShipmentStatusChanged;
use Beziworld\Fedex\Events\TrackingWebhookReceived;
use Beziworld\Fedex\Exceptions\WebhookSignatureException;
use Beziworld\Fedex\Tracking\StatusHistory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Receives FedEx tracking webhooks, verifies their signature and dispatches TrackingWebhookReceived.
 *
 * When the event code of the package differs from the last one received,
 * ShipmentStatusChanged is dispatched as well, so applications can react
 * to status changes in the same way as with the polling packages; repeated
 * deliveries of one status are ignored for that event.
 *
 * FedEx treats any status other than 200 or 202 as a failed delivery, so
 * a valid request is acknowledged with 200 before listeners do heavy work
 * (queue the listener when processing takes time).
 */
final class WebhookController
{
    public function __construct(
        private readonly SignatureVerifier $verifier,
        private readonly Dispatcher $events,
        private readonly string $connection = 'default',
        private readonly ?StatusHistory $history = null,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $payload = $request->getContent();

        try {
            $this->verifier->verify($payload, $request->header('fdx-signature'));
        } catch (WebhookSignatureException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], 401);
        }

        $data = json_decode($payload, true);

        if (! is_array($data)) {
            return new JsonResponse(['message' => 'The payload is not valid JSON.'], 400);
        }

        $event = WebhookEvent::fromArray($data);
        $this->events->dispatch(new TrackingWebhookReceived($this->connection, $event));
        $this->dispatchStatusChange($event);

        return new JsonResponse(['received' => true]);
    }

    private function dispatchStatusChange(WebhookEvent $event): void
    {
        if ($this->history === null || $event->trackingNumber === null || $event->eventCode === null) {
            return;
        }

        $previous = $this->history->last($event->trackingNumber, $this->connection);

        if ($previous !== $event->eventCode) {
            $this->events->dispatch(new ShipmentStatusChanged($event->trackingNumber, $event, $previous, $event->eventCode, $this->connection));
        }

        $this->history->remember($event->trackingNumber, $event->eventCode, $this->connection);
    }
}
