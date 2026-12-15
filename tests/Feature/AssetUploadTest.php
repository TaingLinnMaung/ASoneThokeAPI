<?php

use App\Enums\AssetStatus;
use App\Jobs\ValidateProductAsset;
use App\Models\Product;
use App\Models\ProductAsset;
use App\Services\AssetInspector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

it('returns a ready private upload without a queue worker or external scanner', function (string $kind, string $filename, string $contents) {
    Storage::fake('marketplace');
    Queue::fake([ValidateProductAsset::class]);
    Process::fake();
    Process::preventStrayProcesses();
    $product = Product::factory()->create();
    Passport::actingAs($product->sellerProfile->user);
    $this->postJson('/api/seller/products/'.$product->id.'/assets', [
        'title' => 'Chapter', 'kind' => $kind, 'file' => UploadedFile::fake()->createWithContent($filename, $contents)
            ->mimeType($kind === 'video' ? 'video/mp4' : 'application/pdf'),
    ])->assertCreated()->assertJsonPath('data.status', 'ready')->assertJsonMissingPath('data.storage_key');
    $asset = ProductAsset::sole();
    Storage::disk('marketplace')->assertExists($asset->storage_key);
    Queue::assertNothingPushed();
    Process::assertNothingRan();
    expect($asset->uploaded_at)->not->toBeNull();
})->with([
    ['file', 'chapter.pdf', "%PDF-1.4\n%%EOF"],
    ['video', 'lesson.mp4', hex2bin('00000018667479706d703432000000006d70343269736f6d')],
]);

it('rejects spoofed files unsupported extensions oversize uploads and quota exhaustion', function (string $case) {
    Storage::fake('marketplace');
    Queue::fake([ValidateProductAsset::class]);
    $product = Product::factory()->create();
    Passport::actingAs($product->sellerProfile->user);
    $file = UploadedFile::fake()->createWithContent('chapter.pdf', "%PDF-1.4\n%%EOF");
    if ($case === 'spoof') {
        $file = UploadedFile::fake()->createWithContent('chapter.pdf', '<?php echo 1;');
    } elseif ($case === 'extension') {
        $file = UploadedFile::fake()->createWithContent('chapter.exe', "%PDF-1.4\n%%EOF");
    } elseif ($case === 'size') {
        config(['marketplace.file_max_bytes' => 1024]);
        $file = UploadedFile::fake()->createWithContent('chapter.pdf', '%PDF-1.4'.str_repeat('x', 2048));
    } else {
        config(['marketplace.seller_quota_bytes' => 1]);
    }
    $this->postJson('/api/seller/products/'.$product->id.'/assets', ['title' => 'Chapter', 'kind' => 'file', 'file' => $file])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    $this->assertDatabaseCount('product_assets', 0);
    Queue::assertNothingPushed();
})->with(['spoof', 'extension', 'size', 'quota']);

it('makes existing pending PDFs ready without requiring a scanner', function (int $exit, string $status) {
    Storage::fake('marketplace');
    Process::preventStrayProcesses();
    Process::fake(["'clamscan' *" => Process::result(exitCode: $exit)]);
    $contents = "%PDF-1.4\n%%EOF";
    $asset = ProductAsset::factory()->create(['size_bytes' => strlen($contents), 'uploaded_at' => now()]);
    Storage::disk('marketplace')->put($asset->storage_key, $contents);
    (new ValidateProductAsset($asset->id))->handle(app(AssetInspector::class));
    expect($asset->fresh()->status->value)->toBe($status);
    Process::assertNothingRan();
})->with([[0, 'ready'], [2, 'ready']]);

it('keeps uploads inaccessible when storage is unavailable and marks terminal failures', function () {
    Storage::fake('marketplace');
    Process::preventStrayProcesses();
    Process::fake();
    $contents = "%PDF-1.4\n%%EOF";
    $asset = ProductAsset::factory()->create(['size_bytes' => strlen($contents), 'uploaded_at' => now()]);
    Storage::disk('marketplace')->put($asset->storage_key, $contents);
    $disk = Storage::disk('marketplace');
    $failingDisk = Mockery::mock($disk);
    $failingDisk->shouldReceive('exists')->once()->andThrow(new RuntimeException('Storage unavailable'));
    Storage::set('marketplace', $failingDisk);
    $job = new ValidateProductAsset($asset->id);
    expect(fn () => $job->handle(app(AssetInspector::class)))->toThrow(RuntimeException::class);
    expect($asset->fresh()->status)->toBe(AssetStatus::Pending);
    $job->failed(new RuntimeException('Unavailable'));
    expect($asset->fresh()->status)->toBe(AssetStatus::Failed);
    Process::assertNothingRan();
});

it('accepts MP4 content without invoking codec inspection', function (string $video, string $audio, string $status) {
    Storage::fake('marketplace');
    Process::preventStrayProcesses();
    Process::fake([
        "'clamscan' *" => Process::result(),
        "'ffprobe' *" => Process::result(output: json_encode(['streams' => [
            ['codec_type' => 'video', 'codec_name' => $video], ['codec_type' => 'audio', 'codec_name' => $audio],
        ], 'format' => ['duration' => '10.0']])),
    ]);
    $contents = hex2bin('00000018667479706d703432000000006d70343269736f6d');
    $asset = ProductAsset::factory()->create(['kind' => 'video', 'mime_type' => 'video/mp4', 'size_bytes' => strlen($contents), 'uploaded_at' => now()]);
    Storage::disk('marketplace')->put($asset->storage_key, $contents);
    (new ValidateProductAsset($asset->id))->handle(app(AssetInspector::class));
    expect($asset->fresh()->status->value)->toBe($status);
    Process::assertNothingRan();
})->with([['h264', 'aac', 'ready'], ['hevc', 'aac', 'ready'], ['h264', 'mp3', 'ready']]);

it('protects nested assets and prevents deletion or replacement of published content', function () {
    Storage::fake('marketplace');
    $product = Product::factory()->published()->create();
    $asset = ProductAsset::factory()->ready()->create(['product_id' => $product->id]);
    $foreign = ProductAsset::factory()->create();
    Passport::actingAs($product->sellerProfile->user);
    $this->patchJson('/api/seller/products/'.$product->id.'/assets/'.$foreign->id, ['title' => 'Wrong'])->assertNotFound();
    $this->deleteJson('/api/seller/products/'.$product->id.'/assets/'.$asset->id)->assertConflict();
    $this->patchJson('/api/seller/products/'.$product->id.'/assets/'.$asset->id, ['storage_key' => 'other'])->assertUnprocessable();
    $this->patchJson('/api/seller/products/'.$product->id.'/assets/'.$asset->id, ['is_preview' => true])->assertUnprocessable();
    $this->patchJson('/api/seller/products/'.$product->id.'/assets/'.$asset->id, ['title' => 'Updated', 'sort_order' => 2])->assertOk()->assertJsonPath('data.sort_order', 2);
    $failed = ProductAsset::factory()->create(['product_id' => $product->id, 'status' => 'failed']);
    $this->deleteJson('/api/seller/products/'.$product->id.'/assets/'.$failed->id)->assertNoContent();
    $this->assertModelMissing($failed);
});

it('cleans abandoned and orphaned files while preserving ready and recent assets', function () {
    Storage::fake('marketplace');
    $old = ProductAsset::factory()->create(['updated_at' => now()->subDays(2)]);
    $ready = ProductAsset::factory()->ready()->create(['updated_at' => now()->subDays(2)]);
    $recent = ProductAsset::factory()->create();
    foreach ([$old, $ready, $recent] as $asset) {
        Storage::disk('marketplace')->put($asset->storage_key, 'content');
    }
    Storage::disk('marketplace')->put('assets/orphan.pdf', 'orphan');
    touch(Storage::disk('marketplace')->path('assets/orphan.pdf'), now()->subDays(2)->timestamp);
    $this->artisan('marketplace:cleanup-uploads')->assertSuccessful();
    $this->assertModelMissing($old);
    Storage::disk('marketplace')->assertMissing($old->storage_key);
    Storage::disk('marketplace')->assertMissing('assets/orphan.pdf');
    Storage::disk('marketplace')->assertExists($ready->storage_key);
    Storage::disk('marketplace')->assertExists($recent->storage_key);
});

it('does not reprocess ready assets or resurrect deleted uploads on retries', function () {
    Process::preventStrayProcesses();
    Process::fake();
    $asset = ProductAsset::factory()->ready()->create();
    (new ValidateProductAsset($asset->id))->handle(app(AssetInspector::class));
    $asset->delete();
    (new ValidateProductAsset($asset->id))->handle(app(AssetInspector::class));
    Process::assertNothingRan();
    $this->assertModelMissing($asset);
});

it('rejects missing or changed file contents during basic checks', function (bool $missing) {
    Storage::fake('marketplace');
    Process::preventStrayProcesses();
    Process::fake();
    $asset = ProductAsset::factory()->create(['uploaded_at' => now()]);
    if (! $missing) {
        Storage::disk('marketplace')->put($asset->storage_key, 'This is not a PDF.');
    }
    (new ValidateProductAsset($asset->id))->handle(app(AssetInspector::class));
    expect($asset->fresh()->status)->toBe(AssetStatus::Failed);
    Process::assertNothingRan();
})->with([true, false]);
