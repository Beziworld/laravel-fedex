<?php

declare(strict_types=1);

use Beziworld\Fedex\Data\Parcel;
use Beziworld\Fedex\Data\Party;
use Beziworld\Fedex\Enums\TrackingStatus;
use Beziworld\Fedex\Events\ShipmentStatusChanged;
use Beziworld\Fedex\Events\TrackingWebhookReceived;
use Beziworld\Fedex\Exceptions\ApiException;
use Beziworld\Fedex\Facades\Fedex;
use Beziworld\Fedex\FedexConfig;
use Beziworld\Fedex\FedexManager;
use Beziworld\Fedex\Support\HttpLogger;
use Beziworld\Fedex\Support\RetryPolicy;
use Beziworld\Fedex\Tests\TestCase;
use Beziworld\Fedex\Tracking\StatusHistory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\AssertionFailedError;

it('retries rate limited and failed reads up to the configured attempts', function (): void {
    config()->set('fedex.retry.attempts', 2);
    $this->fakeFedex([TestCase::API . '/track/v1/trackingnumbers' => Http::response([], 429)]);

    expect(fn() => Fedex::track('794953535000'))->toThrow(ApiException::class);

    Http::assertSentCount(3);
});

it('does not retry client errors', function (): void {
    $this->fakeFedex([TestCase::API . '/track/v1/trackingnumbers' => Http::response(['errors' => [['code' => 'BAD', 'message' => 'bad']]], 400)]);

    expect(fn() => Fedex::track('794953535000'))->toThrow(ApiException::class);

    Http::assertSentCount(2);
});

it('never retries a cancellation', function (): void {
    $this->fakeFedex([TestCase::API . '/ship/v1/shipments/cancel' => Http::response([], 503)]);

    expect(fn() => Fedex::cancelShipment('794953535000'))->toThrow(ApiException::class);

    Http::assertSentCount(2);
});

it('can disable retrying', function (): void {
    config()->set('fedex.retry.attempts', 1);
    $this->fakeFedex([TestCase::API . '/track/v1/trackingnumbers' => Http::response([], 500)]);

    expect(fn() => Fedex::track('794953535000'))->toThrow(ApiException::class);

    Http::assertSentCount(2);
});

it('retries token requests after a server error', function (): void {
    Http::fake([TestCase::API . '/oauth/token' => Http::sequence()->push([], 503)->push(['access_token' => 'token-1', 'expires_in' => 3599])]);

    expect(Fedex::accessToken())->toBe('token-1');

    Http::assertSentCount(2);
});

it('retries connection errors and wraps the last one', function (): void {
    $attempts = 0;
    $this->fakeFedex([TestCase::API . '/track/*' => function () use (&$attempts): never {
        $attempts++;

        throw new ConnectionException('timed out');
    }]);

    expect(fn() => Fedex::track('794953535000'))->toThrow(ApiException::class)
        ->and($attempts)->toBe(3);
});

it('reads the retry options, including the keys of earlier releases', function (): void {
    $config = FedexConfig::fromArray(['client_id' => 'a', 'client_secret' => 'b', 'retry' => ['attempts' => 5, 'sleep' => 50]]);
    $legacy = FedexConfig::fromArray(['client_id' => 'a', 'client_secret' => 'b', 'retries' => 1, 'retry_delay' => 300]);

    expect($config->retryPolicy())->toEqual(new RetryPolicy(5, 50))
        ->and($legacy->retryPolicy())->toEqual(new RetryPolicy(2, 300))
        ->and($config->retryPolicy()->delay(3))->toBe(200);
});

it('classifies transient failures', function (): void {
    expect(RetryPolicy::isTransient(new ConnectionException('x')))->toBeTrue()
        ->and(RetryPolicy::isTransient(new RuntimeException('x')))->toBeFalse()
        ->and(RetryPolicy::isTransientResponse(new Response(new GuzzleHttp\Psr7\Response(429))))->toBeTrue()
        ->and(RetryPolicy::isTransientResponse(new Response(new GuzzleHttp\Psr7\Response(429, ['Retry-After' => '10']))))->toBeFalse()
        ->and(RetryPolicy::isTransientStatus(503))->toBeTrue()
        ->and(RetryPolicy::isTransientStatus(404))->toBeFalse();
});

it('logs requests to the configured channel without credentials', function (): void {
    config()->set('fedex.log.channel', 'fedex-test');
    $logger = Mockery::mock(Psr\Log\LoggerInterface::class);
    $logger->shouldReceive('log')->twice()->withArgs(fn(string $level, string $message, array $context): bool => $level === 'info'
        && $message === 'FedEx API request'
        && $context['method'] === 'POST'
        && $context['status'] === 200
        && is_int($context['duration_ms'])
        && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret-key'));
    Log::shouldReceive('channel')->with('fedex-test')->andReturn($logger);
    $this->fakeFedex([TestCase::API . '/track/v1/trackingnumbers' => Http::response(TestCase::fixture('track'))]);

    app()->forgetInstance(FedexManager::class);
    Fedex::clearResolvedInstances();

    expect(Fedex::track('794953535000')->status)->toBe(TrackingStatus::Delivered);
});

it('masks credential-like query parameters in logged URLs', function (): void {
    expect(HttpLogger::maskedUrl('https://user:pw@api.test/v1/x?apiKey=abc&page=2&access_token=t'))
        ->toBe('https://api.test/v1/x?apiKey=***&page=2&access_token=***')
        ->and(HttpLogger::maskedUrl('https://api.test/v1/x'))->toBe('https://api.test/v1/x');
});

it('adds a section to the about command', function (): void {
    Artisan::call('about', ['--only' => 'fedex', '--json' => true]);

    $about = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($about['fed_ex'])->toMatchArray(['environment' => 'sandbox', 'connections' => 1, 'webhook' => '/fedex/webhook', 'log_channel' => 'none'])
        ->and(json_encode($about, JSON_THROW_ON_ERROR))->not->toContain('secret-key');
});

it('pings the API', function (): void {
    Fedex::fake();

    $this->artisan('fedex:ping')->assertSuccessful();

    Fedex::assertSent(fn(Request $request): bool => str_ends_with($request->url(), '/oauth/token'));
});

it('reports a failed ping', function (): void {
    Http::fake([TestCase::API . '/oauth/token' => Http::response(['errors' => [['code' => 'NOT.AUTHORIZED.ERROR', 'message' => 'Invalid client']]], 401)]);

    $this->artisan('fedex:ping')->expectsOutputToContain('NOT.AUTHORIZED.ERROR')->assertFailed();
});

it('fakes the whole shipment flow', function (): void {
    Fedex::fake();

    $shipment = Fedex::shipment()
        ->to(new Party('Max Mustermann', 'Potsdamer Str. 1', 'Berlin', '10785', 'DE', '49301234'))
        ->service('FEDEX_INTERNATIONAL_PRIORITY')
        ->parcel(new Parcel(1.5))
        ->create();

    $package = Fedex::track('794953535000');
    $cancel = Fedex::cancelShipment('794953535000');

    expect($shipment->trackingNumbers)->toBe(['794953535000'])
        ->and($shipment->labels)->toHaveCount(1)
        ->and($package->status)->toBe(TrackingStatus::InTransit)
        ->and($cancel->cancelled)->toBeTrue()
        ->and(Fedex::rates(['accountNumber' => ['value' => '740561073']]))->toHaveCount(1);

    Fedex::assertShipmentCreated(fn(array $body): bool => ($body['requestedShipment']['serviceType'] ?? null) === 'FEDEX_INTERNATIONAL_PRIORITY');
    Fedex::assertShipmentCancelled('794953535000');
    Fedex::assertSent(fn(Request $request): bool => $request->hasHeader('Authorization', 'Bearer fake-fedex-token'));
    Fedex::assertSentCount(5);
});

it('accepts response overrides', function (): void {
    Fedex::fake(['/track/v1/trackingnumbers' => TestCase::fixture('track')]);

    expect(Fedex::track('794953535000')->isDelivered())->toBeTrue();
});

it('fakes the production host', function (): void {
    Fedex::fake();
    $client = Fedex::using(['client_id' => 'p', 'client_secret' => 's', 'sandbox' => false]);

    expect($client->track('794953535000')->trackingNumber)->toBe('794953535000');

    Fedex::assertSent(fn(Request $request): bool => str_starts_with($request->url(), 'https://apis.fedex.com/track/'));
});

it('fails assertions when nothing matches', function (): void {
    Fedex::fake();
    Fedex::assertNothingSent();
    Fedex::assertNotSent();

    expect(fn() => Fedex::assertShipmentCreated())->toThrow(AssertionFailedError::class)
        ->and(fn() => Fedex::assertShipmentCancelled('1'))->toThrow(AssertionFailedError::class)
        ->and(fn() => Fedex::assertPickupScheduled())->toThrow(AssertionFailedError::class)
        ->and(Fedex::recorded())->toBeEmpty();
});

it('ignores requests to other services in assertions', function (): void {
    Fedex::fake();
    Http::fake(['https://other.test/*' => Http::response([])]);
    Http::get('https://other.test/ping');

    Fedex::assertNothingSent();
});

it('dispatches a status change once per new webhook status', function (): void {
    Event::fake([ShipmentStatusChanged::class, TrackingWebhookReceived::class]);
    $send = function (string $code): void {
        $data = TestCase::fixture('webhook');
        $data['scanEvent']['eventCode'] = $code;
        $payload = (string) json_encode($data);
        $signature = base64_encode(hash_hmac('sha256', $payload, TestCase::WEBHOOK_TOKEN, true));

        $this->call('POST', '/fedex/webhook', [], [], [], ['HTTP_FDX_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], $payload)->assertOk();
    };

    $send('IT');
    $send('IT');
    $send('DL');

    Event::assertDispatchedTimes(TrackingWebhookReceived::class, 3);
    Event::assertDispatchedTimes(ShipmentStatusChanged::class, 2);
    Event::assertDispatched(ShipmentStatusChanged::class, fn(ShipmentStatusChanged $event): bool => $event->trackingNumber === '794953535000'
        && $event->previousStatus === null && $event->status === 'IT' && $event->connection === 'default');
    Event::assertDispatched(ShipmentStatusChanged::class, fn(ShipmentStatusChanged $event): bool => $event->previousStatus === 'IT'
        && $event->status === 'DL' && $event->event->status() === TrackingStatus::Delivered);

    $history = app(StatusHistory::class);

    expect($history->last('794953535000'))->toBe('DL');

    $history->forget('794953535000');

    expect($history->last('794953535000'))->toBeNull();
});
