<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Lab, step 4 (cache): cache-aside with Cache::remember.
 *
 * The first run is a miss: the callback runs (2 s of fake slow work) and the result is stored in
 * Redis (DB 1, key laravel-database-laravel-cache-marketplace:categories) with an 8 hour TTL.
 * The next runs are hits: the callback is skipped and the answer is immediate.
 * `--forget` invalidates the key, which is what a real app does when categories change.
 */
#[Signature('app:lab-categories-cache {--forget : Invalidate the key instead of reading it} {--lock : Recompute under Cache::lock (stampede protection)}')]
#[Description('Lab: Cache::remember demo (hit vs miss) over the marketplace:categories key')]
class LabCategoriesCache extends Command
{
    public const KEY = 'marketplace:categories';

    /** Counts how many times the slow callback really ran, across all processes (see LabCacheStampede). */
    public const COUNTER = 'lab:categories-recomputations';

    public function handle(): int
    {
        if ($this->option('forget')) {
            Cache::forget(self::KEY);
            $this->info('Key '.self::KEY.' invalidated.');

            return self::SUCCESS;
        }

        $computed = false;
        $start = microtime(true);

        // A plain closure, not `fn`: arrow functions capture outer variables by value, so the
        // `&$computed` below would point to a copy and the outer $computed would stay false.
        $load = function () use (&$computed) {
            return Cache::remember(self::KEY, now()->addSeconds(30), function () use (&$computed): array {
                $computed = true;
                Cache::increment(self::COUNTER);
                sleep(2);

                return ['Electronics', 'Home', 'Sports'];
            });
        };

        // With --lock: read first, without the lock, so hits never queue up. Only a miss (`??`
        // falls through on null) takes the lock. block(5) waits up to 5 s for it; whoever gets it
        // second finds the key already filled by the first one, so remember() is a hit again.
        /** @var list<string> $categories */
        $categories = $this->option('lock')
            ? Cache::get(self::KEY) ?? Cache::lock(self::KEY.':lock', 10)->block(5, $load)
            : $load();

        $this->line(sprintf(
            '%s in %d ms: %s',
            $computed ? 'MISS' : 'HIT',
            (microtime(true) - $start) * 1000,
            implode(', ', $categories),
        ));

        return self::SUCCESS;
    }
}
