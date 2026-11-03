<?php

declare(strict_types=1);

use App\Jobs\PublishProductJob;
use App\Marketplace\FakeMarketplaceClient;
use App\Marketplace\MarketplaceUnavailableException;
use App\Models\MarketplacePublication;
use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    // A healthy API unless a test says otherwise.
    config(['services.marketplace.failure_rate' => 0]);
});

function runJob(PublishProductJob $job): void
{
    $job->handle(app(FakeMarketplaceClient::class));
}

test('publishes a product and records the external id', function () {
    $product = Product::factory()->create();

    runJob(new PublishProductJob($product->id, 'mercadolibre'));

    $publication = MarketplacePublication::firstWhere('product_id', $product->id);

    expect($publication->status)->toBe(MarketplacePublication::STATUS_PUBLISHED)
        ->and($publication->external_id)->not->toBeNull()
        ->and($publication->published_at)->not->toBeNull();
});

test('running the same job twice keeps a single publication', function () {
    $product = Product::factory()->create();

    runJob(new PublishProductJob($product->id, 'mercadolibre'));
    $firstId = MarketplacePublication::first()->external_id;
    runJob(new PublishProductJob($product->id, 'mercadolibre'));

    expect(MarketplacePublication::count())->toBe(1)
        ->and(MarketplacePublication::first()->external_id)->toBe($firstId);
});

test('does not call the API again when the product is already published', function () {
    $product = Product::factory()->create();
    MarketplacePublication::factory()->create(['product_id' => $product->id]);

    $this->mock(FakeMarketplaceClient::class)->shouldNotReceive('publish');

    runJob(new PublishProductJob($product->id, 'mercadolibre'));

    expect(MarketplacePublication::count())->toBe(1);
});

test('the same product can be published in different marketplaces', function () {
    $product = Product::factory()->create();

    runJob(new PublishProductJob($product->id, 'mercadolibre'));
    runJob(new PublishProductJob($product->id, 'amazon'));

    expect(MarketplacePublication::count())->toBe(2);
});

test('a repeated API key returns the same external id', function () {
    $product = Product::factory()->create();
    $client = app(FakeMarketplaceClient::class);

    $first = $client->publish($product, 'mercadolibre', "{$product->id}:mercadolibre");
    $second = $client->publish($product, 'mercadolibre', "{$product->id}:mercadolibre");

    expect($second)->toBe($first);
});

test('a transient API failure is rethrown so the worker retries with backoff', function () {
    config(['services.marketplace.failure_rate' => 1]);
    $product = Product::factory()->create();

    expect(fn () => runJob(new PublishProductJob($product->id, 'mercadolibre')))
        ->toThrow(MarketplaceUnavailableException::class);

    expect(MarketplacePublication::count())->toBe(0);
});

test('any other error fails the job without retrying', function () {
    $product = Product::factory()->create();
    $this->mock(FakeMarketplaceClient::class)
        ->shouldReceive('publish')->andThrow(new RuntimeException('boom'));

    $job = (new PublishProductJob($product->id, 'mercadolibre'))->withFakeQueueInteractions();
    runJob($job);

    $job->assertFailedWith(RuntimeException::class);
});

test('an unknown marketplace fails the job', function () {
    $product = Product::factory()->create();

    $job = (new PublishProductJob($product->id, 'ebay'))->withFakeQueueInteractions();
    runJob($job);

    $job->assertFailed();
    expect(MarketplacePublication::count())->toBe(0);
});

test('a missing product deletes the job without touching the table', function () {
    $job = (new PublishProductJob(999999, 'mercadolibre'))->withFakeQueueInteractions();
    runJob($job);

    $job->assertDeleted();
    expect(MarketplacePublication::count())->toBe(0);
});

test('failed() marks the publication as failed', function () {
    $product = Product::factory()->create();

    (new PublishProductJob($product->id, 'mercadolibre'))->failed(new RuntimeException('gave up'));

    expect(MarketplacePublication::first()->status)->toBe(MarketplacePublication::STATUS_FAILED);
});

test('failed() never downgrades a publication that succeeded', function () {
    $product = Product::factory()->create();
    MarketplacePublication::factory()->create(['product_id' => $product->id]);

    (new PublishProductJob($product->id, 'mercadolibre'))->failed(new RuntimeException('late timeout'));

    expect(MarketplacePublication::first()->status)->toBe(MarketplacePublication::STATUS_PUBLISHED);
});

test('a failed publication becomes published when a later run succeeds', function () {
    $product = Product::factory()->create();
    MarketplacePublication::factory()->failed()->create(['product_id' => $product->id]);

    runJob(new PublishProductJob($product->id, 'mercadolibre'));

    $publication = MarketplacePublication::first();

    expect(MarketplacePublication::count())->toBe(1)
        ->and($publication->status)->toBe(MarketplacePublication::STATUS_PUBLISHED)
        ->and($publication->external_id)->not->toBeNull();
});

test('is configured for 4 attempts with growing waits in seconds', function () {
    $job = new PublishProductJob(1, 'mercadolibre');

    expect($job->tries)->toBe(4)
        ->and($job->backoff())->toBe([2, 10, 50])
        ->and($job->timeout)->toBeLessThan(90);
});

test('the lab command enqueues one job per product', function () {
    Queue::fake();

    $this->artisan('app:lab-publish-products', ['--count' => 3])->assertSuccessful();

    Queue::assertPushed(PublishProductJob::class, 3);
    expect(Product::count())->toBe(3);
});

test('the lab command rejects an unknown marketplace or an invalid count', function () {
    Queue::fake();

    $this->artisan('app:lab-publish-products', ['--marketplace' => 'ebay'])->assertFailed();
    $this->artisan('app:lab-publish-products', ['--count' => 0])->assertFailed();

    Queue::assertNothingPushed();
    expect(Product::count())->toBe(0);
});

test('failed() leaves no row for an unknown marketplace', function () {
    $product = Product::factory()->create();

    (new PublishProductJob($product->id, 'ebay'))->failed(new InvalidArgumentException('Unknown marketplace ebay.'));

    expect(MarketplacePublication::count())->toBe(0);
});

test('failed() updates an existing failed row instead of duplicating it', function () {
    $product = Product::factory()->create();
    MarketplacePublication::factory()->failed()->create(['product_id' => $product->id]);

    (new PublishProductJob($product->id, 'mercadolibre'))->failed(new RuntimeException('again'));

    expect(MarketplacePublication::count())->toBe(1)
        ->and(MarketplacePublication::first()->status)->toBe(MarketplacePublication::STATUS_FAILED);
});

test('goes to the low priority queue', function () {
    expect((new PublishProductJob(1, 'mercadolibre'))->queue)->toBe('low');
});

test('a duplicate is dropped while another worker holds the same product and marketplace', function () {
    $product = Product::factory()->create();
    $job = new PublishProductJob($product->id, 'mercadolibre');

    $lock = Cache::lock($job->middleware()[0]->getLockKey($job), 60);
    $lock->get();

    dispatch_sync(new PublishProductJob($product->id, 'mercadolibre'));

    expect(MarketplacePublication::count())->toBe(0);

    $lock->release();
    dispatch_sync(new PublishProductJob($product->id, 'mercadolibre'));

    expect(MarketplacePublication::count())->toBe(1);
});

test('the overlap lock is per marketplace, so another store is not blocked', function () {
    $product = Product::factory()->create();
    $job = new PublishProductJob($product->id, 'mercadolibre');

    Cache::lock($job->middleware()[0]->getLockKey($job), 60)->get();

    dispatch_sync(new PublishProductJob($product->id, 'amazon'));

    expect(MarketplacePublication::where('marketplace', 'amazon')->count())->toBe(1);
});
