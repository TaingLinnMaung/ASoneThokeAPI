<?php

use App\Enums\UploadStatus;
use App\Jobs\DeleteAssetJob;
use App\Jobs\ValidateAssetJob;
use App\Models\Asset;
use App\Services\Assets\AssetInspector;
use App\Services\Assets\AssetStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('validates an immutable snapshot and ignores later staging overwrites and duplicate jobs', function () {
    Storage::fake('r2');
    Process::preventStrayProcesses();
    Process::fake();
    $asset = Asset::factory()->validating()->create();
    Storage::disk('r2')->put($asset->staging_key, 'Hello world!');
    $job = new ValidateAssetJob($asset->id);

    $job->handle(app(AssetInspector::class), app(AssetStorage::class));
    Storage::disk('r2')->put($asset->staging_key, '<?php evil();');
    $job->handle(app(AssetInspector::class), app(AssetStorage::class));

    expect($asset->fresh()->status)->toBe(UploadStatus::Ready);
    expect(Storage::disk('r2')->get($asset->object_key))->toBe('Hello world!');
    Process::assertNothingRan();
});

it('retries the same snapshot after storage outages without trusting overwritten staging', function () {
    Storage::fake('r2');
    Process::preventStrayProcesses();
    Process::fake();
    $disk = Storage::disk('r2');
    $failingDisk = Mockery::mock($disk);
    $failingDisk->shouldReceive('readStream')->once()->andThrow(new RuntimeException('Storage is unavailable.'));
    Storage::set('r2', $failingDisk);
    $asset = Asset::factory()->validating()->create();
    Storage::disk('r2')->put($asset->staging_key, 'Hello world!');
    $job = new ValidateAssetJob($asset->id);
    expect(fn () => $job->handle(app(AssetInspector::class), app(AssetStorage::class)))->toThrow(RuntimeException::class);
    expect($asset->fresh()->status)->toBe(UploadStatus::Validating);
    Storage::set('r2', $disk);
    Process::assertNothingRan();
    Storage::disk('r2')->put($asset->staging_key, 'changed text');
    Process::fake();

    $job->handle(app(AssetInspector::class), app(AssetStorage::class));

    expect(Storage::disk('r2')->get($asset->object_key))->toBe('Hello world!');
    expect($asset->fresh()->status)->toBe(UploadStatus::Ready);
    Process::assertNothingRan();
});

it('rejects incorrect size and forged file types without publishing the asset', function (string $contents, string $mime, int $size) {
    Storage::fake('r2');
    Queue::fake([DeleteAssetJob::class]);
    Process::preventStrayProcesses();
    Process::fake();
    $asset = Asset::factory()->validating()->create(['mime_type' => $mime, 'expected_size_bytes' => $size]);
    Storage::disk('r2')->put($asset->staging_key, $contents);

    (new ValidateAssetJob($asset->id))->handle(app(AssetInspector::class), app(AssetStorage::class));

    expect($asset->fresh()->status)->toBe(UploadStatus::Rejected);
    Queue::assertPushed(DeleteAssetJob::class, fn ($job) => $job->assetId === $asset->id);
})->with([
    'size' => ['Hello world!', 'text/plain', 5],
    'signature' => ['Hello world!', 'application/pdf', 12],
    'executable disguised as text' => ['<?php echo 1;', 'text/plain', 12],
]);

it('rejects missing staging files and makes terminal infrastructure failures inaccessible', function () {
    Storage::fake('r2');
    Queue::fake([DeleteAssetJob::class]);
    $asset = Asset::factory()->validating()->create();
    (new ValidateAssetJob($asset->id))->handle(app(AssetInspector::class), app(AssetStorage::class));
    expect($asset->fresh()->status)->toBe(UploadStatus::Rejected);
    Queue::assertPushed(DeleteAssetJob::class);
    $failed = Asset::factory()->validating()->create();
    (new ValidateAssetJob($failed->id))->failed(new RuntimeException('private provider diagnostic'));
    expect($failed->fresh()->status)->toBe(UploadStatus::Rejected);
    expect($failed->fresh()->metadata['failure_reason'])->not->toContain('private provider diagnostic');
});

it('validates supported file signatures without external scanners', function (string $mime, string $type, string $contents) {
    Storage::fake('r2');
    Process::preventStrayProcesses();
    Process::fake();
    $asset = Asset::factory()->validating()->create([
        'mime_type' => $mime, 'type' => $type, 'expected_size_bytes' => strlen($contents),
    ]);
    Storage::disk('r2')->put($asset->staging_key, $contents);

    (new ValidateAssetJob($asset->id))->handle(app(AssetInspector::class), app(AssetStorage::class));

    expect($asset->fresh()->status)->toBe(UploadStatus::Ready);
    Process::assertNothingRan();
})->with([
    'PDF' => ['application/pdf', 'pdf', "%PDF-1.4\n%%EOF"],
    'PNG' => ['image/png', 'image', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aG1EAAAAASUVORK5CYII=')],
]);

it('accepts MP4 without invoking external codec inspection', function (string $video, string $audio, string $status) {
    Storage::fake('r2');
    Queue::fake([DeleteAssetJob::class]);
    Process::preventStrayProcesses();
    Process::fake([
        "'clamscan' *" => Process::result(),
        "'ffprobe' *" => Process::result(output: json_encode(['streams' => [
            ['codec_type' => 'video', 'codec_name' => $video], ['codec_type' => 'audio', 'codec_name' => $audio],
        ], 'format' => ['duration' => '10']])),
    ]);
    $contents = hex2bin('00000018667479706d703432000000006d70343269736f6d');
    $asset = Asset::factory()->validating()->create([
        'mime_type' => 'video/mp4', 'type' => 'video', 'expected_size_bytes' => strlen($contents),
    ]);
    Storage::disk('r2')->put($asset->staging_key, $contents);

    (new ValidateAssetJob($asset->id))->handle(app(AssetInspector::class), app(AssetStorage::class));

    expect($asset->fresh()->status->value)->toBe($status);
    Process::assertNothingRan();
    Queue::assertNothingPushed();
})->with([['h264', 'aac', 'ready'], ['hevc', 'aac', 'ready'], ['h264', 'mp3', 'ready']]);

it('retains deletion tombstones and reservations until staging signing expires', function () {
    $this->freezeTime();
    Storage::fake('r2');
    $asset = Asset::factory()->ready()->create(['status' => 'deleting']);
    Storage::disk('r2')->put($asset->object_key, 'Hello world!');
    Storage::disk('r2')->put($asset->staging_key, 'Hello world!');
    $job = new DeleteAssetJob($asset->id);
    $job->handle();
    Storage::disk('r2')->assertMissing($asset->object_key);
    Storage::disk('r2')->assertExists($asset->staging_key);
    expect($asset->fresh()->storage_cleaned_at)->toBeNull();
    $this->travel(16)->minutes();

    $job->handle();
    $job->handle();

    expect($asset->fresh()->status)->toBe(UploadStatus::Deleted);
    expect($asset->fresh()->storage_cleaned_at)->not->toBeNull();
    Storage::disk('r2')->assertMissing($asset->staging_key);
    $this->assertModelExists($asset);
});

it('keeps tombstones retryable when storage deletion fails', function () {
    $this->freezeTime();
    $asset = Asset::factory()->ready()->create(['status' => 'deleting', 'upload_expires_at' => now()->subMinute()]);
    Storage::shouldReceive('disk')->with('r2')->andReturnSelf();
    Storage::shouldReceive('delete')->with($asset->object_key)->once()->andReturn(false);
    expect(fn () => (new DeleteAssetJob($asset->id))->handle())->toThrow(RuntimeException::class);
    expect($asset->fresh()->status)->toBe(UploadStatus::Deleting);
    expect($asset->fresh()->storage_cleaned_at)->toBeNull();
});

it('expires reservations cleans stale staging and orphans and preserves ready and recent files', function () {
    $this->freezeTime();
    Storage::fake('r2');
    Queue::fake([DeleteAssetJob::class, ValidateAssetJob::class]);
    $expired = Asset::factory()->create(['upload_expires_at' => now()->subMinute()]);
    $ready = Asset::factory()->ready()->create(['upload_expires_at' => now()->subMinute()]);
    $validating = Asset::factory()->validating()->create(['updated_at' => now()->subHour()]);
    Storage::disk('r2')->put($ready->object_key, 'Hello world!');
    Storage::disk('r2')->put($ready->staging_key, 'Hello world!');
    Storage::disk('r2')->put('assets/orphan', 'old');
    touch(Storage::disk('r2')->path('assets/orphan'), now()->subDays(2)->timestamp);
    Storage::disk('r2')->put('assets/recent', 'new');

    $this->artisan('assets:cleanup')->assertSuccessful();

    expect($expired->fresh()->status)->toBe(UploadStatus::Expired);
    expect($ready->fresh()->staging_key)->toBeNull();
    Storage::disk('r2')->assertExists($ready->object_key);
    Storage::disk('r2')->assertExists('assets/recent');
    Storage::disk('r2')->assertMissing('assets/orphan');
    Storage::disk('r2')->assertMissing($ready->staging_key);
    Queue::assertPushed(DeleteAssetJob::class, fn ($job) => $job->assetId === $expired->id);
    Queue::assertPushed(ValidateAssetJob::class, fn ($job) => $job->assetId === $validating->id);
});

it('rejects a snapshot whose size differs even when staging has the declared size', function () {
    Storage::fake('r2');
    Queue::fake([DeleteAssetJob::class]);
    Process::preventStrayProcesses();
    Process::fake();
    $asset = Asset::factory()->validating()->create();
    Storage::disk('r2')->put($asset->staging_key, 'Hello world!');
    Storage::disk('r2')->put($asset->object_key, 'larger overwritten snapshot');

    (new ValidateAssetJob($asset->id))->handle(app(AssetInspector::class), app(AssetStorage::class));

    expect($asset->fresh()->status)->toBe(UploadStatus::Rejected);
    Process::assertNothingRan();
    Queue::assertPushed(DeleteAssetJob::class);
});

it('retries storage failures without exposing provider details or marking an asset ready', function () {
    $asset = Asset::factory()->validating()->create();
    Storage::shouldReceive('disk')->with('r2')->once()->andThrow(new RuntimeException('secret URL query'));

    expect(fn () => (new ValidateAssetJob($asset->id))->handle(app(AssetInspector::class), app(AssetStorage::class)))
        ->toThrow(RuntimeException::class, 'Asset validation infrastructure is unavailable.');

    expect($asset->fresh()->status)->toBe(UploadStatus::Validating);
});

it('accepts ZIP archives without scanning or extracting their contents', function () {
    Storage::fake('r2');
    Process::preventStrayProcesses();
    Process::fake();
    $file = tmpfile();
    try {
        $path = stream_get_meta_data($file)['uri'];
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('notes.txt', 'Hello world!');
        $zip->close();
        $contents = file_get_contents($path);
        $asset = Asset::factory()->validating()->create([
            'mime_type' => 'application/zip', 'type' => 'archive',
            'original_name' => 'files.zip', 'expected_size_bytes' => strlen($contents),
        ]);
        Storage::disk('r2')->put($asset->staging_key, $contents);

        (new ValidateAssetJob($asset->id))->handle(app(AssetInspector::class), app(AssetStorage::class));

        expect($asset->fresh()->status)->toBe(UploadStatus::Ready);
        expect(Storage::disk('r2')->allFiles())->toHaveCount(2);
        expect(app(AssetStorage::class)->disposition($asset))->toStartWith('attachment;');
        Process::assertNothingRan();
    } finally {
        fclose($file);
    }
});
