<?php

use App\Enums\AssetStatus;
use App\Enums\UploadStatus;
use App\Models\Asset;
use App\Models\Product;
use App\Models\ProductAsset;
use App\Models\SellerProfile;
use App\Models\User;
use App\Services\CheckoutService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

uses(DatabaseMigrations::class);

/** @return list<array<string, int|string>> */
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
    $this->assertDatabaseHas('orders', ['status' => 'pending', 'paid_at' => null]);
    $this->assertDatabaseEmpty('product_accesses');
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
    try {
        File::put($directory.'/source.pdf', $contents);
        $input = ['operation' => 'upload', 'user_id' => $product->sellerProfile->user_id,
            'product_id' => $product->id, 'file' => $directory.'/source.pdf', 'storage' => $directory.'/private', 'quota' => strlen($contents)];
        $results = runConcurrentMarketplaceRequests($input, $input,
            fn () => SellerProfile::whereKey($product->seller_profile_id)->lockForUpdate()->firstOrFail());
        $asset = ProductAsset::sole();
        expect($results)->toContain(
            ['asset_id' => $asset->id, 'asset_status' => 'ready'],
            ['status' => 422, 'message' => 'Upload exceeds the file limit or seller storage quota.'],
        );
        expect($asset->status)->toBe(AssetStatus::Ready);
        expect(File::get($directory.'/private/'.$asset->storage_key))->toBe($contents);
        expect((int) ProductAsset::sum('size_bytes'))->toBe(strlen($contents));
        $this->assertDatabaseCount('jobs', 0);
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

it('returns the same ready asset for simultaneous completion requests', function () {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Requires PostgreSQL row locks and separate processes.');
    }
    $contents = 'Hello world!';
    $asset = Asset::factory()->create(['disk' => 'local', 'expected_size_bytes' => strlen($contents)]);
    $directory = sys_get_temp_dir().'/marketplace-concurrency-'.Str::uuid();
    File::makeDirectory($directory);
    try {
        File::ensureDirectoryExists(dirname($directory.'/'.$asset->staging_key));
        File::put($directory.'/'.$asset->staging_key, $contents);
        $input = ['operation' => 'complete-asset', 'user_id' => $asset->user_id,
            'asset_id' => $asset->id, 'storage' => $directory];

        $results = runConcurrentMarketplaceRequests($input, $input,
            fn () => Asset::whereKey($asset->id)->lockForUpdate()->firstOrFail());

        $expected = ['asset_id' => $asset->id, 'asset_status' => 'ready'];
        expect($results)->toBe([$expected, $expected]);
        $asset->refresh();
        expect($asset->status)->toBe(UploadStatus::Ready);
        expect($asset->size_bytes)->toBe(strlen($contents));
        expect(File::get($directory.'/'.$asset->object_key))->toBe($contents);
        $this->assertDatabaseCount('assets', 1);
        $this->assertDatabaseCount('jobs', 0);
    } finally {
        File::deleteDirectory($directory);
    }
});

it('commits one seller decision under concurrent requests', function (string $second) {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Requires PostgreSQL row locks and separate processes.');
    }
    $buyer = User::factory()->create();
    $product = Product::factory()->published()->create();
    $order = app(CheckoutService::class)->checkout($buyer, $product->id, (string) Str::uuid())['order'];
    $input = ['operation' => 'approve', 'user_id' => $product->sellerProfile->user_id, 'order_id' => $order->id];

    $results = runConcurrentMarketplaceRequests($input, [...$input, 'operation' => $second],
        fn () => User::whereKey($buyer->id)->lockForUpdate()->firstOrFail());
    $statuses = array_column($results, 'status');
    sort($statuses);
    expect($statuses)->toBe([200, 409]);
    $decision = array_column($results, 'decision')[0];
    expect($order->fresh()->status->value)->toBe($decision);
    $this->assertDatabaseCount('marketplace_audits', 2);
    if ($decision === 'paid') {
        $this->assertDatabaseHas('product_accesses', ['order_id' => $order->id, 'revoked_at' => null]);
        $this->assertDatabaseHas('marketplace_audits', ['order_id' => $order->id, 'action' => 'access.granted']);
    } else {
        expect($second)->toBe('reject');
        $this->assertDatabaseEmpty('product_accesses');
        $this->assertDatabaseHas('marketplace_audits', ['order_id' => $order->id, 'action' => 'order.rejected']);
    }
})->with(['approve', 'reject']);
