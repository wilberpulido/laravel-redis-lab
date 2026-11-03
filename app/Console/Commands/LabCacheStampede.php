<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Process\Pool;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;

/**
 * Lab, step 4 (cache): cache stampede and how Cache::lock prevents it.
 *
 * Empties the key and launches N processes of app:lab-categories-cache at the same time, like N
 * requests hitting an expired key. Without --lock every process misses and recomputes (N x 2 s of
 * slow work); with --lock only the first one does and the rest wait for it and get a hit.
 * The report reads the shared counter in Redis, so it shows the real number of recomputations.
 */
#[Signature('app:lab-cache-stampede {--lock : Run the workers with Cache::lock} {--requests=10 : Simultaneous workers}')]
#[Description('Lab: N simultaneous cache misses, with or without Cache::lock')]
class LabCacheStampede extends Command
{
    public function handle(): int
    {
        $requests = (int) $this->option('requests');
        $command = 'php artisan app:lab-categories-cache'.($this->option('lock') ? ' --lock' : '');

        Cache::forget(LabCategoriesCache::KEY);
        Cache::forget(LabCategoriesCache::COUNTER);

        $start = microtime(true);

        $results = Process::pool(function (Pool $pool) use ($requests, $command): void {
            for ($i = 0; $i < $requests; $i++) {
                $pool->path(base_path())->command($command);
            }
        })->run();
        /** @var ProcessResult $result */
        foreach ($results as $result) {
            $this->line(trim($result->output()) ?: trim($result->errorOutput()));
        }

        $this->newLine();
        $recomputations = Cache::get(LabCategoriesCache::COUNTER, 0);
        $this->info(sprintf(
            '%d requests, %d recomputations, %d ms total (%s).',
            $requests,
            is_numeric($recomputations) ? (int) $recomputations : 0,
            (microtime(true) - $start) * 1000,
            $this->option('lock') ? 'with lock' : 'no lock',
        ));

        return self::SUCCESS;
    }
}
