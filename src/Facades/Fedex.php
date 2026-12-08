<?php

declare(strict_types=1);

namespace Beziworld\Fedex\Facades;

use Beziworld\Fedex\FedexManager;
use Beziworld\Fedex\Testing\FedexFake;
use Closure;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Beziworld\Fedex\FedexClient connection(?string $name = null)
 * @method static \Beziworld\Fedex\FedexClient using(\Beziworld\Fedex\FedexConfig|array<string, mixed> $config, string $name = 'runtime')
 * @method static string getDefaultConnection()
 * @method static list<string> connectionNames()
 * @method static void purge(?string $name = null)
 * @method static \Beziworld\Fedex\FedexConfig config()
 * @method static string connectionName()
 * @method static \Beziworld\Fedex\Shipments\ShipmentBuilder shipment()
 * @method static \Beziworld\Fedex\Data\ShipmentResult createShipment(\Beziworld\Fedex\Shipments\ShipmentBuilder|array<string, mixed> $shipment)
 * @method static list<string> validateShipment(\Beziworld\Fedex\Shipments\ShipmentBuilder|array<string, mixed> $shipment)
 * @method static \Beziworld\Fedex\Data\ShipmentResult shipmentResults(string $jobId)
 * @method static \Beziworld\Fedex\Data\CancelResult cancelShipment(string $trackingNumber, ?string $senderCountryCode = null)
 * @method static list<\Beziworld\Fedex\Data\Rate> rates(\Beziworld\Fedex\Shipments\ShipmentBuilder|array<string, mixed> $shipment)
 * @method static \Beziworld\Fedex\Data\TrackedPackage track(string $trackingNumber)
 * @method static list<\Beziworld\Fedex\Data\TrackedPackage> trackMany(list<string> $trackingNumbers)
 * @method static list<\Beziworld\Fedex\Data\TrackedPackage> trackByReference(string $reference, \DateTimeInterface $from, \DateTimeInterface $to, string $type = 'CUSTOMER_REFERENCE', ?string $destinationCountry = null, ?string $destinationPostalCode = null)
 * @method static string proofOfDelivery(string $trackingNumber, string $format = 'PDF')
 * @method static void notifyByEmail(string $trackingNumber, list<string> $emails, string $senderName, string $senderEmail, list<string> $events = ['ON_DELIVERY', 'ON_EXCEPTION', 'ON_ESTIMATED_DELIVERY'], string $language = 'en')
 * @method static list<\Beziworld\Fedex\Data\ResolvedAddress> validateAddresses(list<\Beziworld\Fedex\Data\Party> $addresses)
 * @method static \Beziworld\Fedex\Data\ResolvedAddress|null validateAddress(\Beziworld\Fedex\Data\Party $address)
 * @method static list<\Beziworld\Fedex\Data\Location> locations(\Beziworld\Fedex\Data\Party $near, int $radius = 10, int $limit = 10, list<string> $types = [])
 * @method static list<\Beziworld\Fedex\Data\Location> locationsNear(float $latitude, float $longitude, string $countryCode, int $radius = 10, int $limit = 10, list<string> $types = [])
 * @method static list<\Beziworld\Fedex\Data\PickupOption> pickupAvailability(?\Beziworld\Fedex\Data\Party $address = null, string $carrier = 'FDXE', ?\DateTimeInterface $date = null, bool $international = false)
 * @method static \Beziworld\Fedex\Data\PickupConfirmation schedulePickup(\Beziworld\Fedex\Data\PickupRequest $pickup)
 * @method static void cancelPickup(\Beziworld\Fedex\Data\PickupConfirmation $pickup, ?string $remarks = null)
 * @method static array<array-key, mixed> request(string $method, string $path, array<string, mixed> $body = [], bool $write = true)
 * @method static string accessToken()
 * @method static void forgetToken()
 *
 * @see \Beziworld\Fedex\FedexManager
 * @see \Beziworld\Fedex\FedexClient
 */
final class Fedex extends Facade
{
    /**
     * Replaces FedEx HTTP responses with canned ones for the current test.
     *
     * @param array<string, mixed> $responses Overrides keyed by an API path pattern, see FedexFake::fake().
     */
    public static function fake(array $responses = []): FedexFake
    {
        /** @var array<string, array<array-key, mixed>|\GuzzleHttp\Promise\PromiseInterface|\Illuminate\Http\Client\Response|(Closure(\Illuminate\Http\Client\Request): mixed)> $responses */
        return self::testDouble()->fake($responses);
    }

    /**
     * @param (Closure(\Illuminate\Http\Client\Request): bool)|null $callback
     */
    public static function assertSent(?Closure $callback = null): void
    {
        self::testDouble()->assertSent($callback);
    }

    /**
     * @param (Closure(\Illuminate\Http\Client\Request): bool)|null $callback
     */
    public static function assertNotSent(?Closure $callback = null): void
    {
        self::testDouble()->assertNotSent($callback);
    }

    public static function assertSentCount(int $count): void
    {
        self::testDouble()->assertSentCount($count);
    }

    public static function assertNothingSent(): void
    {
        self::testDouble()->assertNothingSent();
    }

    /**
     * @param (Closure(array<array-key, mixed>): bool)|null $callback
     */
    public static function assertShipmentCreated(?Closure $callback = null): void
    {
        self::testDouble()->assertShipmentCreated($callback);
    }

    public static function assertShipmentCancelled(?string $trackingNumber = null): void
    {
        self::testDouble()->assertShipmentCancelled($trackingNumber);
    }

    /**
     * @param (Closure(array<array-key, mixed>): bool)|null $callback
     */
    public static function assertPickupScheduled(?Closure $callback = null): void
    {
        self::testDouble()->assertPickupScheduled($callback);
    }

    /**
     * Requests sent to FedEx, optionally filtered by the callback.
     *
     * @param (Closure(\Illuminate\Http\Client\Request): bool)|null $callback
     * @return \Illuminate\Support\Collection<int, \Illuminate\Http\Client\Request>
     */
    public static function recorded(?Closure $callback = null): \Illuminate\Support\Collection
    {
        return self::testDouble()->recorded($callback);
    }

    protected static function getFacadeAccessor(): string
    {
        return FedexManager::class;
    }

    private static function testDouble(): FedexFake
    {
        return new FedexFake(static::getFacadeApplication()?->make(HttpFactory::class) ?? new HttpFactory());
    }
}
