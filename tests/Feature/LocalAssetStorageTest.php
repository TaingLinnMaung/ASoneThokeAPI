<?php

use App\Enums\UploadStatus;
use App\Models\Asset;
use App\Models\User;
use App\Services\Assets\AssetStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['assets.disk' => 'local']);
});

it('uploads validates delivers and deletes a private local asset after switching the default disk', function () {
    $this->freezeTime();
    Storage::fake('local');
    Process::preventStrayProcesses();
    Process::fake();
    Passport::actingAs(User::factory()->create());
    $response = $this->postJson('/api/assets/initiate', [
        'filename' => 'notes.txt', 'mime_type' => 'text/plain', 'expected_size_bytes' => 12,
    ])->assertCreated()->assertJsonMissingPath('data.disk')->assertJsonMissingPath('data.object_key');
    $asset = Asset::sole();
    expect($asset->disk)->toBe('local');
    expect($asset->object_key)->toStartWith('assets/'.$asset->user_id.'/'.$asset->id.'/');
    expect($response->json('upload.headers'))->toBe(['Content-Type' => 'text/plain']);
    $uploadUrl = $response->json('upload.url');
    Auth::forgetGuards();
    $this->call('PUT', $uploadUrl, [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'Hello world!')->assertNoContent();
    Storage::disk('local')->assertExists($asset->staging_key);
    expect(Storage::disk('local')->getVisibility($asset->staging_key))->toBe('private');
    Passport::actingAs($asset->owner);
    Storage::fake('b2');
    config(['assets.disk' => 'b2']);
    $this->postJson('/api/assets/'.$asset->id.'/complete')->assertOk()->assertJsonPath('data.status', 'ready');
    expect($asset->fresh()->status)->toBe(UploadStatus::Ready);
    expect($asset->fresh()->size_bytes)->toBe(12);
    Process::assertNothingRan();
    $url = $this->getJson('/api/assets/'.$asset->id.'/access')->assertOk()->json('data.url');
    Auth::forgetGuards();
    $download = $this->get($url)->assertOk()->assertDownload()
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($download->headers->get('Cache-Control'))->toContain('private', 'no-store');
    expect($download->headers->get('Content-Disposition'))->toContain("filename*=utf-8''notes.txt");
    expect(file_get_contents($download->baseResponse->getFile()->getPathname()))->toBe('Hello world!');
    $this->call('PUT', $uploadUrl, [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'Changed text')->assertConflict();
    expect(Storage::disk('local')->get($asset->object_key))->toBe('Hello world!');
    $this->get('/storage/'.$asset->object_key)->assertNotFound();
    Passport::actingAs($asset->owner);
    $this->deleteJson('/api/assets/'.$asset->id)->assertAccepted();
    Storage::disk('local')->assertMissing($asset->object_key);
    $this->get($url)->assertConflict();
    $this->travel(16)->minutes();
    $this->artisan('assets:cleanup')->assertSuccessful();
    Storage::disk('local')->assertMissing($asset->staging_key);
    expect($asset->fresh()->status)->toBe(UploadStatus::Deleted);
    expect(Storage::disk('b2')->allFiles())->toBeEmpty();
});

it('accepts local PUT uploads for every supported format without changing metadata', function (string $name, string $mime) {
    Storage::fake('local');
    Passport::actingAs(User::factory()->create());
    $response = $this->postJson('/api/assets/initiate', [
        'filename' => $name, 'mime_type' => $mime, 'expected_size_bytes' => 12,
    ])->assertCreated();
    $this->call('PUT', $response->json('upload.url'), [], [], [], ['CONTENT_TYPE' => $mime], 'Hello world!')->assertNoContent();
    $asset = Asset::sole();
    expect($asset->original_name)->toBe($name);
    expect($asset->mime_type)->toBe($mime);
    expect($asset->status)->toBe(UploadStatus::Pending);
    expect(Storage::disk('local')->get($asset->staging_key))->toBe('Hello world!');
})->with([
    ['photo.jpg', 'image/jpeg'], ['photo.png', 'image/png'], ['photo.webp', 'image/webp'],
    ['book.pdf', 'application/pdf'], ['notes.txt', 'text/plain'], ['song.mp3', 'audio/mpeg'],
    ['movie.mp4', 'video/mp4'], ['files.zip', 'application/zip'],
]);

it('returns 422 for incorrect local upload sizes and content types without replacing existing bytes', function (string $contents, string $mime, string $message) {
    Storage::fake('local');
    $asset = Asset::factory()->create(['disk' => 'local']);
    Storage::disk('local')->put($asset->staging_key, 'Hello world!');
    $url = app(AssetStorage::class)->uploadUrl($asset)['url'];
    $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => $mime], $contents)
        ->assertUnprocessable()->assertJsonPath('errors.file.0', $message);
    expect(Storage::disk('local')->get($asset->staging_key))->toBe('Hello world!');
    expect(Storage::disk('local')->allFiles())->toHaveCount(1);
})->with([
    ['short', 'text/plain', 'File size does not match the declared size.'],
    ['too many bytes', 'text/plain', 'File size does not match the declared size.'],
    ['Hello world!', 'application/pdf', 'Content type does not match the declared format.'],
]);

it('returns 403 for expired tampered and unsigned local capabilities', function (string $operation, string $change) {
    $this->freezeTime();
    $asset = Asset::factory()->ready()->create(['disk' => 'local']);
    $url = URL::temporarySignedRoute('assets.'.$operation, now()->addMinute(), ['uploadAsset' => $asset->id]);
    if ($change === 'expired') {
        $this->travel(2)->minutes();
    } elseif ($change === 'tampered') {
        $url .= '&path=../other';
    } else {
        $url = strtok($url, '?');
    }
    $this->call($operation === 'upload' ? 'PUT' : 'GET', $url)->assertForbidden();
})->with(['upload', 'download'])->with(['expired', 'tampered', 'unsigned']);

it('returns 404 for suspended owners and nonlocal assets on signed routes', function (string $operation, string $change) {
    $asset = Asset::factory()->ready()->create(['disk' => 'local']);
    $url = URL::temporarySignedRoute('assets.'.$operation, now()->addMinute(), ['uploadAsset' => $asset->id]);
    if ($change === 'suspended') {
        $asset->owner->forceFill(['status' => 'suspended'])->save();
    } else {
        $asset->forceFill(['disk' => 'r2'])->save();
    }
    $this->call($operation === 'upload' ? 'PUT' : 'GET', $url)->assertNotFound();
})->with(['upload', 'download'])->with(['suspended', 'remote']);

it('returns 409 for uploads after the asset leaves pending state', function (string $status) {
    Storage::fake('local');
    $asset = Asset::factory()->create(['disk' => 'local', 'status' => $status]);
    $url = app(AssetStorage::class)->uploadUrl($asset)['url'];
    $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'Hello world!')->assertConflict();
    expect(Storage::disk('local')->allFiles())->toBeEmpty();
})->with(['validating', 'ready', 'expired', 'rejected', 'deleting', 'deleted']);

it('rechecks state under the lock when completion occurs during upload', function () {
    Storage::fake('local');
    $asset = Asset::factory()->create(['disk' => 'local']);
    $url = app(AssetStorage::class)->uploadUrl($asset)['url'];
    Gate::after(function ($user, $ability) use ($asset) {
        if ($ability === 'update') {
            Asset::whereKey($asset->id)->update(['status' => 'validating']);
        }
    });
    $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'Hello world!')->assertConflict();
    expect(Storage::disk('local')->allFiles())->toBeEmpty();
});

it('serves local video ranges and HEAD with inline disposition', function () {
    Storage::fake('local');
    $asset = Asset::factory()->ready()->create(['disk' => 'local', 'type' => 'video', 'mime_type' => 'video/mp4', 'original_name' => 'movie.mp4']);
    Storage::disk('local')->put($asset->object_key, '0123456789');
    $url = app(AssetStorage::class)->accessUrl($asset)['url'];
    $response = $this->get($url, ['Range' => 'bytes=2-5'])->assertStatus(206)
        ->assertHeader('Content-Range', 'bytes 2-5/10')->assertHeader('Content-Length', '4');
    expect($response->headers->get('Content-Disposition'))->toStartWith('inline;');
    $this->head($url)->assertOk()->assertHeader('Content-Length', '10');
    $this->get($url, ['Range' => 'bytes=20-30'])->assertStatus(416);
});

it('returns 404 for missing local files and paths outside the private disk', function (string $key) {
    Storage::fake('local');
    $asset = Asset::factory()->ready()->create(['disk' => 'local', 'object_key' => $key]);
    $this->get(app(AssetStorage::class)->accessUrl($asset)['url'])->assertNotFound();
})->with(['assets/missing', '../../../../.env']);

it('keeps identical filenames isolated and rejects traversal declarations', function () {
    Storage::fake('local');
    Passport::actingAs(User::factory()->create());
    for ($i = 0; $i < 2; $i++) {
        $response = $this->postJson('/api/assets/initiate', [
            'filename' => 'notes.txt', 'mime_type' => 'text/plain', 'expected_size_bytes' => 12,
        ])->assertCreated();
        $this->call('PUT', $response->json('upload.url'), [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'Hello world!')->assertNoContent();
    }
    expect(Asset::pluck('object_key')->unique())->toHaveCount(2);
    expect(Storage::disk('local')->allFiles())->toHaveCount(2);
    $this->postJson('/api/assets/initiate', [
        'filename' => '../notes.txt', 'mime_type' => 'text/plain', 'expected_size_bytes' => 12,
    ])->assertUnprocessable()->assertJsonValidationErrors('filename');
});

it('returns 503 without storage details when local writes fail', function () {
    $asset = Asset::factory()->create(['disk' => 'local']);
    $url = app(AssetStorage::class)->uploadUrl($asset)['url'];
    Storage::shouldReceive('disk')->with('local')->once()->andThrow(new RuntimeException('private path and secret'));
    $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'Hello world!')
        ->assertServiceUnavailable()->assertJsonPath('message', 'Asset storage is temporarily unavailable.');
    expect($asset->fresh()->status)->toBe(UploadStatus::Pending);
});

it('rejects local content with a forged MIME type and cleans both copies', function () {
    $this->freezeTime();
    Storage::fake('local');
    Process::preventStrayProcesses();
    Process::fake();
    $asset = Asset::factory()->create(['disk' => 'local', 'mime_type' => 'application/pdf', 'type' => 'pdf', 'original_name' => 'notes.pdf']);
    $this->call('PUT', app(AssetStorage::class)->uploadUrl($asset)['url'], [], [], [], ['CONTENT_TYPE' => 'application/pdf'], 'Hello world!')->assertNoContent();
    Passport::actingAs($asset->owner);
    $this->postJson('/api/assets/'.$asset->id.'/complete')->assertUnprocessable()->assertJsonValidationErrors('file');
    expect($asset->fresh()->status)->toBe(UploadStatus::Rejected);
    $this->getJson('/api/assets/'.$asset->id.'/access')->assertConflict();
    Process::assertNothingRan();
    $this->travel(16)->minutes();
    $this->artisan('assets:cleanup')->assertSuccessful();
    expect(Storage::disk('local')->allFiles())->toBeEmpty();
});

it('signs B2 uploads and downloads using the existing S3 response contract', function () {
    config([
        'assets.disk' => 'b2',
        'filesystems.disks.b2.key' => 'test-key', 'filesystems.disks.b2.secret' => 'test-secret',
        'filesystems.disks.b2.bucket' => 'test-bucket', 'filesystems.disks.b2.region' => 'us-west-004',
        'filesystems.disks.b2.endpoint' => 'https://s3.us-west-004.backblazeb2.com',
    ]);
    Passport::actingAs(User::factory()->create());
    $response = $this->postJson('/api/assets/initiate', [
        'filename' => 'notes.txt', 'mime_type' => 'text/plain', 'expected_size_bytes' => 12,
    ])->assertCreated()->assertJsonPath('upload.headers.Content-Type', 'text/plain');
    $asset = Asset::sole();
    expect($asset->disk)->toBe('b2');
    expect($response->json('upload.url'))->toContain('s3.us-west-004.backblazeb2.com/test-bucket/', $asset->staging_key)->not->toContain('test-secret');
    $asset->forceFill(['status' => 'ready'])->save();
    $url = $this->getJson('/api/assets/'.$asset->id.'/access')->assertOk()->json('data.url');
    expect($url)->toContain($asset->object_key, 'response-content-disposition=attachment')->not->toContain('test-secret');
});

it('cleans temporary local writes when publishing fails and preserves the previous staging file', function () {
    $disk = Storage::fake('local');
    $asset = Asset::factory()->create(['disk' => 'local']);
    $disk->put($asset->staging_key, 'Hello world!');
    $url = app(AssetStorage::class)->uploadUrl($asset)['url'];
    $failingDisk = Mockery::mock($disk);
    $failingDisk->shouldReceive('move')->once()->andReturn(false);
    Storage::set($asset->disk, $failingDisk);
    $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'Changed text')
        ->assertServiceUnavailable()->assertJsonPath('message', 'Asset storage is temporarily unavailable.');
    expect($disk->get($asset->staging_key))->toBe('Hello world!');
    expect($disk->allFiles())->toHaveCount(1);
    expect($asset->fresh()->status)->toBe(UploadStatus::Pending);
});

it('retries local uploads while pending and removes expired reservations and old orphan files', function () {
    $this->freezeTime();
    $disk = Storage::fake('local');
    $asset = Asset::factory()->create(['disk' => 'local']);
    $url = app(AssetStorage::class)->uploadUrl($asset)['url'];
    foreach (['Hello world!', 'Changed text'] as $contents) {
        $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'text/plain'], $contents)->assertNoContent();
    }
    expect($disk->get($asset->staging_key))->toBe('Changed text');
    expect($disk->allFiles())->toHaveCount(1);
    $disk->put('staging/orphan.upload', 'interrupted');
    touch($disk->path('staging/orphan.upload'), now()->subDays(2)->timestamp);
    $this->travel(16)->minutes();
    $this->artisan('assets:cleanup')->assertSuccessful();
    expect($disk->allFiles())->toBeEmpty();
    expect($asset->fresh()->status)->toBe(UploadStatus::Expired);
    expect($asset->fresh()->storage_cleaned_at)->not->toBeNull();
});

it('does not follow local download symlinks outside the storage root', function () {
    $disk = Storage::fake('local');
    $asset = Asset::factory()->ready()->create(['disk' => 'local']);
    $disk->put($asset->object_key, 'placeholder');
    $disk->delete($asset->object_key);
    symlink(base_path('.env.example'), $disk->path($asset->object_key));
    try {
        $this->get(app(AssetStorage::class)->accessUrl($asset)['url'])->assertNotFound();
    } finally {
        unlink($disk->path($asset->object_key));
    }
});
