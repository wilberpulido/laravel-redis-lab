<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Lab, step 3 (explore Redis by hand): enqueue 3 closure jobs, one of them delayed.
 *
 * Original version, pasted into `php artisan tinker --execute`:
 *
 *     dispatch(function () { logger("job 1"); });
 *     dispatch(function () { logger("job 2"); });
 *     dispatch(function () { logger("job con delay"); })->delay(now()->addMinutes(10));
 *
 * Those 3 jobs ended in `failed_jobs` with "Call to a member function bindTo() on null": a closure
 * is serialized by reading its source file, and code run through tinker --execute has no file
 * (it goes through eval()). From a real file, like this one, the closures serialize correctly.
 *
 * Redis keys to watch (DB 0): queues:default (list), queues:default:delayed (sorted set, score =
 * available-at timestamp) and queues:default:notify (list, one token per push).
 * Stop the worker first (`docker compose stop horizon`) or it will consume the jobs right away.
 */
#[Signature('app:lab-dispatch-closures')]
#[Description('Lab: enqueue 3 closure jobs (2 immediate, 1 delayed 10 min) to inspect them in Redis')]
class LabDispatchClosures extends Command
{
    public function handle(): int
    {
        dispatch(function () {
            logger('job 1');
        });

        dispatch(function () {
            logger('job 2');
        });

        dispatch(function () {
            logger('job con delay');
        })->delay(now()->addMinutes(10));

        $this->info('3 jobs enqueued: 2 in queues:default, 1 in queues:default:delayed.');

        return self::SUCCESS;
    }
}
