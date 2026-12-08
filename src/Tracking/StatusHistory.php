<?php

declare(strict_types=1);

namespace Beziworld\Fedex\Tracking;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * Remembers the last status seen for every tracking number.
 *
 * Statuses are kept in the cache store configured in tracking.cache_store
 * for tracking.ttl seconds (30 days by default).
 */
final class StatusHistory
{
    public const int DEFAULT_TTL = 60 * 60 * 24 * 30;

    public function __construct(
        private readonly CacheFactory $cache,
        private readonly Config $config,
    ) {}

    /**
     * Status last seen for a tracking number, or null when none has been seen yet.
     */
    public function last(string $trackingNumber, string $connection = 'default'): ?string
    {
        $status = $this->repository()->get($this->key($connection, $trackingNumber));

        return is_string($status) ? $status : null;
    }

    public function remember(string $trackingNumber, string $status, string $connection = 'default'): void
    {
        $this->repository()->put($this->key($connection, $trackingNumber), $status, $this->ttl());
    }

    public function forget(string $trackingNumber, string $connection = 'default'): void
    {
        $this->repository()->forget($this->key($connection, $trackingNumber));
    }

    private function key(string $connection, string $trackingNumber): string
    {
        return sprintf('fedex:tracking:%s:%s', $connection, $trackingNumber);
    }

    private function ttl(): int
    {
        $ttl = $this->config->get('fedex.tracking.ttl');

        return is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl : self::DEFAULT_TTL;
    }

    private function repository(): Repository
    {
        $store = $this->config->get('fedex.tracking.cache_store');

        return $this->cache->store(is_string($store) && $store !== '' ? $store : null);
    }
}
