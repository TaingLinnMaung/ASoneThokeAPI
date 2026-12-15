<?php

use App\Enums\UploadStatus;
use App\Models\Asset;
use App\Models\Product;
use App\Models\ProductAsset;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

uses(DatabaseMigrations::class);

/** @return list<array<string, int>> */
function runConcurrentMarketplaceRequests(array $first, array $second, Closure $lock): array
{
    $workers = [];
    DB::beginTransaction();
    try {
        $lock();
        foreach ([$first, $second] as $input) {
            $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/marketplace-worker.php')], base_path(), ['PAO_DISABLE' => '1', 'APP_ENV' => 'testing']);
            $worker->setInput(json_encode([...$input, 'database' => config('database.connections.pgsql')], JSON_THROW_ON_ERROR));
            $worker->setTimeout(15);
            $worker->start();
            $workers[] = $worker;
        }
        $deadline = microtime(true) + 8;
        do {
            foreach ($workers as $worker) {
                if (! $worker->isRunning()) {
                    throw new RuntimeException('Worker exited before lock contention: '.$worker->getErrorOutput().$worker->getOutput());
                }
            }
            DB::select('SELECT pg_stat_clear_snapshot()');
            $waiting = DB::selectOne("SELECT count(*) AS total FROM pg_stat_activity WHERE application_name = 'marketplace_test_worker' AND wait_event_type = 'Lock'")->total;
            if ((int) $waiting === 2) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        expect((int) $waiting)->toBe(2);
        DB::commit();
        $results = [];
        foreach ($workers as $worker) {
            $worker->wait();
            expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
            $results[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }

        return $results;
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        foreach ($workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
    }
}

it('serializes simultaneous checkouts with same or different keys', function (bool $sameKey) {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Requires PostgreSQL row locks and separate processes.');
    }
    $buyer = User::factory()->create();
    $product = Product::factory()->published()->create();
    $input = ['operation' => 'checkout', 'user_id' => $buyer->id, 'product_id' => $product->id, 'key' => (string) Str::uuid()];
    $results = runConcurrentMarketplaceRequests($input, [...$input, 'key' => $sameKey ? $input['key'] : (string) Str::uuid()],
        fn () => User::whereKey($buyer->id)->lockForUpdate()->firstOrFail());
    $statuses = array_column($results, 'status');
    sort($statuses);
    expect($statuses)->toBe($sameKey ? [200, 201] : [201, 409]);
    $this->assertDatabaseCount('orders', 1);
    $this->assertDatabaseCount('product_accesses', 1);
    $this->assertDatabaseCount('marketplace_audits', 1);
})->with([true, false]);

it('reserves seller storage quota atomically across simultaneous uploads', function () {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Requires PostgreSQL row locks and separate processes.');
    }
    $product = Product::factory()->create();
    $directory = sys_get_temp_dir().'/marketplace-concurrency-'.Str::uuid();
    File::makeDirectory($directory);
    $contents = "%PDF-1.4\n%%EOF";
    File::put($directory.'/source.pdf', $contents);
    try {
        $input = ['operation' => 'upload', 'user_id' => $product->sellerProfile->user_id,
            'product_id' => $product->id, 'file' => $directory.'/source.pdf', 'storage' => $directory.'/private', 'quota' => strlen($contents)];
        $results = runConcurrentMarketplaceRequests($input, $input,
            fn () => SellerProfile::whereKey($product->seller_profile_id)->lockForUpdate()->firstOrFail());
        $statuses = array_column($results, 'status');
        sort($statuses);
        expect($statuses)->toBe([202, 422]);
        expect((int) ProductAsset::sum('size_bytes'))->toBe(strlen($contents));
        $this->assertDatabaseCount('product_assets', 1);
        $this->assertDatabaseCount('jobs', 1);
    } finally {
        File::deleteDirectory($directory);
    }
});

it('serializes standalone asset quota reservations for the same and different users', function (bool $sameUser) {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Requires PostgreSQL row locks and separate processes.');
    }
    $user = User::factory()->create();
    $other = $sameUser ? $user : User::factory()->create();
    $input = ['operation' => 'initiate-asset', 'user_id' => $user->id, 'quota' => 12];

    $results = runConcurrentMarketplaceRequests($input, [...$input, 'user_id' => $other->id],
        fn () => DB::table('asset_upload_locks')->where('id', 1)->lockForUpdate()->firstOrFail());

    $statuses = array_column($results, 'status');
    sort($statuses);
    expect($statuses)->toBe([201, 422]);
    $this->assertDatabaseCount('assets', 1);
})->with([true, false]);

it('queues validation only once for simultaneous asset completion requests', function () {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Requires PostgreSQL row locks and separate processes.');
    }
    $asset = Asset::factory()->create();
    $input = ['operation' => 'complete-asset', 'user_id' => $asset->user_id, 'asset_id' => $asset->id];

    $results = runConcurrentMarketplaceRequests($input, $input,
        fn () => Asset::whereKey($asset->id)->lockForUpdate()->firstOrFail());

    expect(array_column($results, 'status'))->toBe([202, 202]);
    $this->assertDatabaseCount('jobs', 1);
    expect($asset->fresh()->status)->toBe(UploadStatus::Validating);
});
