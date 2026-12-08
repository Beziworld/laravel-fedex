<?php

declare(strict_types=1);

namespace Beziworld\Fedex\Testing;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Assert as PHPUnit;

/**
 * Test double for applications that use the FedEx client.
 *
 * It works at the HTTP layer: it registers canned FedEx responses (including
 * the OAuth token endpoint) for the sandbox and production hosts on the
 * application's HTTP client factory, so the real client, its builders and
 * its data objects run unchanged while no request leaves the test.
 * Assertions inspect only the requests sent to the FedEx hosts.
 */
final class FedexFake
{
    /** @var list<string> */
    public const array HOSTS = ['https://apis-sandbox.fedex.com', 'https://apis.fedex.com'];

    public function __construct(private readonly HttpFactory $http) {}

    /**
     * Registers the canned responses.
     *
     * @param array<string, array<array-key, mixed>|PromiseInterface|Response|(Closure(Request): mixed)> $responses
     *        Overrides keyed by a path pattern such as "/track/v1/trackingnumbers" or "/ship/v1/shipments".
     *        An array becomes a JSON response with HTTP 200.
     */
    public function fake(array $responses = []): self
    {
        $stubs = [];

        foreach ($responses + self::defaults() as $path => $response) {
            foreach (self::HOSTS as $host) {
                $stubs[$host . '/' . ltrim($path, '/')] = is_array($response) ? HttpFactory::response($response) : $response;
            }
        }

        $this->http->fake($stubs);

        return $this;
    }

    /**
     * Asserts that at least one FedEx request matched the callback.
     *
     * @param (Closure(Request): bool)|null $callback
     */
    public function assertSent(?Closure $callback = null): void
    {
        PHPUnit::assertTrue($this->recorded($callback)->isNotEmpty(), 'No matching FedEx request was sent.');
    }

    /**
     * @param (Closure(Request): bool)|null $callback
     */
    public function assertNotSent(?Closure $callback = null): void
    {
        PHPUnit::assertTrue($this->recorded($callback)->isEmpty(), 'An unexpected FedEx request was sent.');
    }

    public function assertSentCount(int $count): void
    {
        PHPUnit::assertCount($count, $this->recorded(), sprintf('Expected %d FedEx requests, %d were sent.', $count, $this->recorded()->count()));
    }

    public function assertNothingSent(): void
    {
        $this->assertSentCount(0);
    }

    /**
     * Asserts that a shipment was created, optionally matching the decoded request body.
     *
     * @param (Closure(array<array-key, mixed>): bool)|null $callback
     */
    public function assertShipmentCreated(?Closure $callback = null): void
    {
        $this->assertSent(static fn(Request $request): bool => $request->method() === 'POST'
            && self::path($request) === '/ship/v1/shipments'
            && ($callback === null || $callback($request->data())));
    }

    /**
     * Asserts that a shipment was cancelled, optionally the one with the given tracking number.
     */
    public function assertShipmentCancelled(?string $trackingNumber = null): void
    {
        $this->assertSent(static fn(Request $request): bool => $request->method() === 'PUT'
            && self::path($request) === '/ship/v1/shipments/cancel'
            && ($trackingNumber === null || ($request->data()['trackingNumber'] ?? null) === $trackingNumber));
    }

    /**
     * Asserts that a courier pickup was scheduled, optionally matching the decoded request body.
     *
     * @param (Closure(array<array-key, mixed>): bool)|null $callback
     */
    public function assertPickupScheduled(?Closure $callback = null): void
    {
        $this->assertSent(static fn(Request $request): bool => $request->method() === 'POST'
            && self::path($request) === '/pickup/v1/pickups'
            && ($callback === null || $callback($request->data())));
    }

    /**
     * Requests sent to FedEx, optionally filtered by the callback.
     *
     * @param (Closure(Request): bool)|null $callback
     * @return Collection<int, Request>
     */
    public function recorded(?Closure $callback = null): Collection
    {
        $hosts = array_map(static fn(string $url): mixed => parse_url($url, PHP_URL_HOST), self::HOSTS);

        return $this->http->recorded()
            ->map(static fn(array $pair): Request => $pair[0])
            ->filter(static fn(Request $request): bool => in_array(parse_url($request->url(), PHP_URL_HOST), $hosts, true)
                && ($callback === null || $callback($request)))
            ->values();
    }

    /**
     * Canned responses in the shape returned by the FedEx APIs.
     *
     * @return array<string, array<array-key, mixed>>
     */
    private static function defaults(): array
    {
        $trackingNumber = '794953535000';
        $track = ['transactionId' => 'fake', 'output' => ['completeTrackResults' => [[
            'trackingNumber' => $trackingNumber,
            'trackResults' => [[
                'trackingNumberInfo' => ['trackingNumber' => $trackingNumber, 'carrierCode' => 'FDXE'],
                'latestStatusDetail' => ['code' => 'IT', 'derivedCode' => 'IT', 'description' => 'In transit'],
                'serviceDetail' => ['type' => 'FEDEX_INTERNATIONAL_PRIORITY', 'description' => 'FedEx International Priority'],
                'scanEvents' => [
                    ['date' => '2026-11-05T18:00:00+01:00', 'eventType' => 'PU', 'eventDescription' => 'Picked up', 'derivedStatusCode' => 'PU', 'scanLocation' => ['city' => 'WARSAW', 'countryCode' => 'PL']],
                    ['date' => '2026-11-06T07:45:00+01:00', 'eventType' => 'IT', 'eventDescription' => 'In transit', 'derivedStatusCode' => 'IT', 'scanLocation' => ['city' => 'BERLIN', 'countryCode' => 'DE']],
                ],
            ]],
        ]]]];

        return [
            '/oauth/token' => ['access_token' => 'fake-fedex-token', 'token_type' => 'bearer', 'expires_in' => 3599, 'scope' => 'CXS'],
            '/ship/v1/shipments' => ['transactionId' => 'fake', 'output' => ['transactionShipments' => [[
                'serviceType' => 'FEDEX_INTERNATIONAL_PRIORITY',
                'serviceName' => 'FedEx International Priority',
                'masterTrackingNumber' => $trackingNumber,
                'pieceResponses' => [[
                    'masterTrackingNumber' => $trackingNumber,
                    'trackingNumber' => $trackingNumber,
                    'packageSequenceNumber' => 1,
                    'packageDocuments' => [['contentType' => 'LABEL', 'copiesToPrint' => 1, 'encodedLabel' => 'JVBERi0xLjcgbGFiZWw=', 'docType' => 'PDF']],
                ]],
            ]]]],
            '/ship/v1/shipments/packages/validate' => ['transactionId' => 'fake', 'output' => ['alerts' => []]],
            '/ship/v1/shipments/cancel' => ['transactionId' => 'fake', 'output' => ['cancelledShipment' => true, 'message' => 'Shipment is successfully cancelled']],
            '/rate/v1/rates/quotes' => ['transactionId' => 'fake', 'output' => ['rateReplyDetails' => [[
                'serviceType' => 'FEDEX_INTERNATIONAL_PRIORITY',
                'serviceName' => 'FedEx International Priority',
                'ratedShipmentDetails' => [['rateType' => 'ACCOUNT', 'totalNetCharge' => 120.5, 'shipmentRateDetail' => ['currency' => 'EUR']]],
            ]]]],
            '/track/v1/trackingnumbers' => $track,
            '/track/v1/referencenumbers' => $track,
            '/track/v1/trackingdocuments' => ['transactionId' => 'fake', 'output' => ['document' => ['JVBERi0xLjcgcG9k']]],
            '/track/v1/notifications' => ['transactionId' => 'fake', 'output' => []],
            '/address/v1/addresses/resolve' => ['transactionId' => 'fake', 'output' => ['resolvedAddresses' => []]],
            '/location/v1/locations' => ['transactionId' => 'fake', 'output' => ['locationDetailList' => []]],
            '/pickup/v1/pickups/availabilities' => ['transactionId' => 'fake', 'output' => ['options' => []]],
            '/pickup/v1/pickups/cancel' => ['transactionId' => 'fake', 'output' => ['pickupConfirmationCode' => '1']],
            '/pickup/v1/pickups' => ['transactionId' => 'fake', 'output' => ['pickupConfirmationCode' => '7', 'location' => 'NQAA']],
        ];
    }

    private static function path(Request $request): string
    {
        $path = parse_url($request->url(), PHP_URL_PATH);

        return is_string($path) ? $path : '';
    }
}
