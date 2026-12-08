<?php

declare(strict_types=1);

namespace Beziworld\Fedex\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Retry rules for transient failures.
 *
 * A request is repeated only after a connection error, a 5xx response or
 * HTTP 429 without a Retry-After header, with an exponential delay. A rate
 * limit that names its own waiting time is reported to the caller at once,
 * because a short delay would only consume more of the quota.
 *
 * Callers apply the policy only to requests that are safe to repeat:
 * reads and token requests, never to calls that create or cancel
 * something.
 */
final readonly class RetryPolicy
{
    /**
     * @param int $attempts Total number of attempts, 1 disables retrying.
     * @param int $sleepMilliseconds Delay before the first retry, doubled for every next one.
     */
    public function __construct(
        public int $attempts = 3,
        public int $sleepMilliseconds = 200,
    ) {}

    public function apply(PendingRequest $request): PendingRequest
    {
        if ($this->attempts <= 1) {
            return $request;
        }

        return $request->retry(
            $this->attempts,
            $this->delay(...),
            static fn(Throwable $exception): bool => self::isTransient($exception),
            throw: false,
        );
    }

    public static function isTransient(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        if ($exception instanceof RequestException) {
            return self::isTransientResponse($exception->response);
        }

        return false;
    }

    public static function isTransientResponse(Response $response): bool
    {
        if ($response->status() === 429) {
            return $response->header('Retry-After') === '';
        }

        return self::isTransientStatus($response->status());
    }

    public static function isTransientStatus(int $status): bool
    {
        return $status === 429 || $status >= 500;
    }

    /**
     * Delay in milliseconds before the given retry (1 for the first retry).
     */
    public function delay(int $attempt): int
    {
        return $this->sleepMilliseconds * (2 ** max(0, $attempt - 1));
    }
}
