<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Marketplace\FakeMarketplaceClient;
use App\Marketplace\MarketplaceUnavailableException;
use App\Models\MarketplacePublication;
use App\Models\Product;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Publishes one product in one marketplace, safely repeatable.
 *
 * The queue delivers at least once, so this job can run twice for the same product (a worker
 * dying mid-run sends it back from `reserved`). Idempotency has three layers:
 *  - WithoutOverlapping: two workers never run the same (product, marketplace) at once.
 *  - The API call carries an idempotency key: a repeat returns the first publication.
 *  - UNIQUE(product_id, marketplace) + createOrFirst: the database refuses a second row.
 */
class PublishProductJob implements ShouldQueue
{
    use Queueable;

    /** @var list<string> */
    public const MARKETPLACES = ['mercadolibre', 'amazon'];

    /** Total attempts: the first run plus 3 retries. */
    public int $tries = 4;

    /** Must stay below `retry_after` (90 s), or a slow run would be picked up a second time. */
    public int $timeout = 30;

    public function __construct(
        public int $productId,
        public string $marketplace,
    ) {
        // High volume and it can wait: last in the priority order of the Horizon supervisor.
        $this->onQueue('low');
    }

    /**
     * Seconds to wait before each retry: 3 values for 4 attempts (it is seconds, not ms).
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [2, 10, 50];
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        // dontRelease: a duplicate that finds the lock taken is dropped instead of released,
        // so it does not burn one of the 4 attempts. expireAfter frees the lock if a worker dies.
        return [
            (new WithoutOverlapping("{$this->productId}:{$this->marketplace}"))
                ->expireAfter(60)
                ->dontRelease(),
        ];
    }

    public function handle(FakeMarketplaceClient $client): void
    {
        if (! in_array($this->marketplace, self::MARKETPLACES, true)) {
            $this->fail(new InvalidArgumentException("Unknown marketplace {$this->marketplace}."));

            return;
        }

        // Before touching the table: a missing product would break the foreign key and the
        // job would be retried 4 times for nothing.
        $product = Product::find($this->productId);

        if ($product === null) {
            $this->delete();

            return;
        }

        $alreadyPublished = MarketplacePublication::query()
            ->where('product_id', $this->productId)
            ->where('marketplace', $this->marketplace)
            ->where('status', MarketplacePublication::STATUS_PUBLISHED)
            ->exists();

        if ($alreadyPublished) {
            return;
        }

        try {
            $externalId = $client->publish($product, $this->marketplace, "{$this->productId}:{$this->marketplace}");
        } catch (MarketplaceUnavailableException $exception) {
            // Transient: rethrow so the worker releases the job with the next backoff value.
            throw $exception;
        } catch (Throwable $exception) {
            // A bug or bad data does not fix itself by retrying.
            $this->fail($exception);

            return;
        }

        // Insert first, select if the unique index refuses: atomic, unlike firstOrCreate.
        $publication = MarketplacePublication::createOrFirst(
            ['product_id' => $this->productId, 'marketplace' => $this->marketplace],
            [
                'status' => MarketplacePublication::STATUS_PUBLISHED,
                'external_id' => $externalId,
                'published_at' => now(),
            ],
        );

        // The row already existed as `failed` from an earlier run: now it succeeded.
        if ($publication->status !== MarketplacePublication::STATUS_PUBLISHED) {
            $publication->update([
                'status' => MarketplacePublication::STATUS_PUBLISHED,
                'external_id' => $externalId,
                'published_at' => now(),
            ]);
        }
    }

    /**
     * Called when the job fails for good. `failed` means "outcome unknown": it also fires on a
     * timeout or too many attempts, when the API may have accepted the publication.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error("Publishing product {$this->productId} in {$this->marketplace} failed.", [
            'exception' => $exception?->getMessage(),
        ]);

        // An unknown marketplace must not leave a row behind (fail() in handle() lands here too).
        if (! in_array($this->marketplace, self::MARKETPLACES, true)) {
            return;
        }

        // The product may be gone (foreign key): there is nothing to mark.
        if (! Product::whereKey($this->productId)->exists()) {
            return;
        }

        $failed = [
            'status' => MarketplacePublication::STATUS_FAILED,
            'external_id' => null,
            'published_at' => null,
        ];

        // One conditional UPDATE instead of read-then-write: a publication that succeeded in
        // the meantime (a duplicate worker) is never downgraded, even under a race.
        $updated = MarketplacePublication::query()
            ->where('product_id', $this->productId)
            ->where('marketplace', $this->marketplace)
            ->where('status', '!=', MarketplacePublication::STATUS_PUBLISHED)
            ->update($failed);

        // No row yet: create it. If a published one appeared, createOrFirst returns it untouched.
        if ($updated === 0) {
            MarketplacePublication::createOrFirst(
                ['product_id' => $this->productId, 'marketplace' => $this->marketplace],
                $failed,
            );
        }
    }
}
