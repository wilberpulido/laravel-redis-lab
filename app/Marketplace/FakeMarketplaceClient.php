<?php

declare(strict_types=1);

namespace App\Marketplace;

use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Stand-in for a marketplace API that sometimes fails.
 *
 * Like a real API it is idempotent per key: a repeated key returns the identifier of the first
 * publication instead of creating another one. The keys live in the cache (Redis), so a
 * `cache:clear` forgets them; a real provider stores them on its side.
 */
class FakeMarketplaceClient
{
    /**
     * @throws MarketplaceUnavailableException
     */
    public function publish(Product $product, string $marketplace, string $idempotencyKey): string
    {
        $cacheKey = "marketplace:idempotency:{$idempotencyKey}";

        $existing = Cache::get($cacheKey);

        if (is_string($existing)) {
            return $existing;
        }

        $failureRate = config('services.marketplace.failure_rate');

        if (is_numeric($failureRate) && random_int(1, 1000) <= (float) $failureRate * 1000) {
            throw new MarketplaceUnavailableException("{$marketplace} is unavailable (product {$product->id}).");
        }

        $externalId = 'ML-'.Str::upper(Str::random(10));

        // add() is an atomic SET NX: if another process stored its id first, ours is discarded.
        if (Cache::add($cacheKey, $externalId)) {
            return $externalId;
        }

        $stored = Cache::get($cacheKey);

        // The key vanished between add() and get() (eviction): never persist an empty id;
        // treat it as transient so the retry starts clean.
        if (! is_string($stored) || $stored === '') {
            throw new MarketplaceUnavailableException("Idempotency key {$idempotencyKey} was lost, retry.");
        }

        return $stored;
    }
}
