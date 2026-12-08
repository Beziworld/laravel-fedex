<?php

declare(strict_types=1);

namespace Beziworld\Fedex\Events;

use Beziworld\Fedex\Data\WebhookEvent;

/**
 * Dispatched by the tracking webhook when the status of a package differs from the last one received.
 *
 * Status values are FedEx event codes (for example "PU", "IT", "DL").
 * $previousStatus is null when the package is seen for the first time.
 * Repeated deliveries of the same status do not dispatch the event again,
 * while TrackingWebhookReceived is dispatched for every valid webhook.
 */
final readonly class ShipmentStatusChanged
{
    public function __construct(
        public string $trackingNumber,
        public WebhookEvent $event,
        public ?string $previousStatus,
        public string $status,
        public string $connection = 'default',
    ) {}
}
