<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\PublishProductJob;
use App\Models\Product;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Lab, step 5 (jobs): enqueue one PublishProductJob per new product.
 *
 * The fake marketplace API fails at random (MARKETPLACE_FAILURE_RATE, 0.5 by default), so some jobs
 * come back with their backoff. To watch it in Redis (DB 0): stop the worker first
 * (`docker compose stop horizon`), run this command, then start it again and look at
 * queues:default (list), queues:default:delayed (sorted set: score = now + backoff, in seconds)
 * and queues:default:reserved (sorted set: the job while it runs).
 * Results: marketplace_publications (published / failed) and failed_jobs.
 */
#[Signature('app:lab-publish-products {--count=10 : Products to create and enqueue} {--marketplace=mercadolibre : Target marketplace}')]
#[Description('Lab: create products and enqueue one PublishProductJob for each')]
class LabPublishProducts extends Command
{
    public function handle(): int
    {
        $count = (int) $this->option('count');
        $marketplace = (string) $this->option('marketplace');

        if (! in_array($marketplace, PublishProductJob::MARKETPLACES, true)) {
            $this->error("Unknown marketplace {$marketplace}. Use one of: ".implode(', ', PublishProductJob::MARKETPLACES).'.');

            return self::FAILURE;
        }

        if ($count < 1) {
            $this->error('--count must be at least 1.');

            return self::FAILURE;
        }

        Product::factory()
            ->count($count)
            ->create()
            ->each(fn (Product $product) => PublishProductJob::dispatch($product->id, $marketplace));

        $this->info("{$count} jobs enqueued for {$marketplace}.");

        return self::SUCCESS;
    }
}
