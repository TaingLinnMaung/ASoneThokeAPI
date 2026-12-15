<?php

use App\Enums\UploadStatus;
use App\Jobs\DeleteAssetJob;
use App\Jobs\ValidateAssetJob;
use App\Models\Asset;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'assets.disk' => 'r2',
        'filesystems.disks.r2.key' => 'test-key',
        'filesystems.disks.r2.secret' => 'test-secret',
        'filesystems.disks.r2.bucket' => 'test-bucket',
        'filesystems.disks.r2.endpoint' => 'https://test.r2.cloudflarestorage.com',
    ]);
});

it('returns 401 for unauthenticated asset requests', function (string $method, string $path) {
    $this->json($method, $path)->assertUnauthorized();
})->with([['POST', '/api/assets/initiate'], ['GET', '/api/assets']]);

it('reserves an owned asset and signs only its staging PUT without exposing credentials', function () {
    $this->freezeTime();
    $user = User::factory()->create();
    Passport::actingAs($user);

    $response = $this->postJson('/api/assets/initiate', [
        'filename' => 'notes.txt', 'mime_type' => 'text/plain', 'expected_size_bytes' => 12,
    ])->assertCreated()->assertJsonPath('data.status', 'pending')
        ->assertJsonMissingPath('data.object_key')->assertJsonMissingPath('data.disk')
        ->assertJsonMissingPath('upload.headers.Host')->assertJsonMissingPath('upload.headers.Content-Length');

    $asset = Asset::sole();
    expect($asset->user_id)->toBe($user->id);
    expect($asset->upload_expires_at->timestamp)->toBe(now()->addMinutes(15)->timestamp);
    expect($response->json('upload.url'))->toContain($asset->staging_key)->not->toContain($asset->object_key, 'test-secret');
    expect($response->json('upload.headers.Content-Type'))->toBe('text/plain');
});

it('returns 422 for invalid upload declarations', function (array $input, string $field) {
    Passport::actingAs(User::factory()->create());
    $this->postJson('/api/assets/initiate', array_replace([
        'filename' => 'notes.txt', 'mime_type' => 'text/plain', 'expected_size_bytes' => 12,
    ], $input))->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->assertDatabaseCount('assets', 0);
})->with([
    'missing filename' => [['filename' => null], 'filename'],
    'path traversal' => [['filename' => '../notes.txt'], 'filename'],
    'backslash' => [['filename' => 'folder\\notes.txt'], 'filename'],
    'control character' => [['filename' => "notes\n.txt"], 'filename'],
    'wrong extension' => [['filename' => 'notes.exe'], 'filename'],
    'unsupported MIME' => [['mime_type' => 'text/html'], 'mime_type'],
    'zero bytes' => [['expected_size_bytes' => 0], 'expected_size_bytes'],
    'fractional bytes' => [['expected_size_bytes' => 1.5], 'expected_size_bytes'],
    'oversized' => [['expected_size_bytes' => 5242881], 'expected_size_bytes'],
    'forged owner' => [['user_id' => 200], 'user_id'],
    'forged key' => [['object_key' => 'assets/other'], 'object_key'],
    'forged state' => [['status' => 'ready'], 'status'],
]);

it('returns 422 when reserved bytes exhaust a quota', function (string $setting) {
    $user = User::factory()->create();
    Asset::factory()->for($user, 'owner')->create();
    Passport::actingAs($user);
    config([$setting => 20]);

    $this->postJson('/api/assets/initiate', [
        'filename' => 'notes.txt', 'mime_type' => 'text/plain', 'expected_size_bytes' => 12,
    ])->assertUnprocessable()->assertJsonPath('errors.expected_size_bytes.0', 'Asset storage quota exceeded.');
    $this->assertDatabaseCount('assets', 1);
})->with(['assets.user_quota_bytes', 'assets.global_quota_bytes']);

it('limits unfinished reservations and releases quota only after cleanup', function () {
    $user = User::factory()->create();
    Asset::factory()->for($user, 'owner')->create();
    Passport::actingAs($user);
    config(['assets.pending_limit' => 1]);
    $this->postJson('/api/assets/initiate', [
        'filename' => 'notes.txt', 'mime_type' => 'text/plain', 'expected_size_bytes' => 12,
    ])->assertUnprocessable()->assertJsonPath('errors.expected_size_bytes.0', 'Too many unfinished uploads.');
    $this->assertDatabaseCount('assets', 1);
});

it('returns 503 without storage diagnostics and rolls back failed signing', function () {
    Passport::actingAs(User::factory()->create());
    config(['assets.disk' => 'missing-disk']);
    $this->postJson('/api/assets/initiate', [
        'filename' => 'notes.txt', 'mime_type' => 'text/plain', 'expected_size_bytes' => 12,
    ])->assertServiceUnavailable()->assertJsonPath('message', 'Asset storage is temporarily unavailable.');
    $this->assertDatabaseCount('assets', 0);
});

it('lists only owned assets and denies another user all asset capabilities', function () {
    $user = User::factory()->create();
    $own = Asset::factory()->for($user, 'owner')->create();
    $foreign = Asset::factory()->create();
    Passport::actingAs($user);

    $this->getJson('/api/assets')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
    foreach (['view', 'update', 'delete'] as $ability) {
        expect(Gate::forUser($user)->allows($ability, $own))->toBeTrue();
        expect(Gate::forUser($user)->allows($ability, $foreign))->toBeFalse();
    }
    $this->getJson('/api/assets/'.$foreign->id)->assertNotFound();
    $this->postJson('/api/assets/'.$foreign->id.'/complete')->assertNotFound();
    $this->getJson('/api/assets/'.$foreign->id.'/access')->assertNotFound();
    $this->deleteJson('/api/assets/'.$foreign->id)->assertNotFound();
});

it('completes immediately without a queue worker and returns ready on duplicates', function () {
    Storage::fake('r2');
    Queue::fake([ValidateAssetJob::class]);
    Process::fake();
    Process::preventStrayProcesses();
    $asset = Asset::factory()->create();
    Storage::disk('r2')->put($asset->staging_key, 'Hello world!');
    Passport::actingAs($asset->owner);
    $this->postJson('/api/assets/'.$asset->id.'/complete')->assertOk()->assertJsonPath('data.status', 'ready');
    $this->postJson('/api/assets/'.$asset->id.'/complete')->assertOk()->assertJsonPath('data.status', 'ready');
    Queue::assertNothingPushed();
    Process::assertNothingRan();
    expect($asset->fresh()->status)->toBe(UploadStatus::Ready);
});

it('returns 409 and records expired uploads before queuing cleanup', function () {
    $this->freezeTime();
    Queue::fake([DeleteAssetJob::class]);
    $asset = Asset::factory()->create(['upload_expires_at' => now()->subSecond()]);
    Passport::actingAs($asset->owner);
    $this->postJson('/api/assets/'.$asset->id.'/complete')->assertConflict();
    expect($asset->fresh()->status)->toBe(UploadStatus::Expired);
    Queue::assertPushed(DeleteAssetJob::class, fn ($job) => $job->assetId === $asset->id);
});

it('signs ready owned files for attachment delivery with no-store responses', function () {
    $asset = Asset::factory()->ready()->create();
    Passport::actingAs($asset->owner);
    $response = $this->getJson('/api/assets/'.$asset->id.'/access')->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $query = [];
    parse_str(parse_url($response->json('data.url'), PHP_URL_QUERY), $query);
    expect($query['response-content-disposition'])->toStartWith('attachment;');
    expect($query['response-content-type'])->toBe('text/plain');
    expect($response->json('data.url'))->toContain($asset->object_key)->not->toContain($asset->staging_key);
});

it('returns 409 for access before validation and queues ready asset deletion once', function () {
    Queue::fake([DeleteAssetJob::class]);
    $asset = Asset::factory()->create();
    Passport::actingAs($asset->owner);
    $this->getJson('/api/assets/'.$asset->id.'/access')->assertConflict();
    $this->deleteJson('/api/assets/'.$asset->id)->assertConflict();
    $asset->forceFill(['status' => UploadStatus::Ready])->save();
    $this->deleteJson('/api/assets/'.$asset->id)->assertAccepted()->assertJsonPath('data.status', 'deleting');
    $this->deleteJson('/api/assets/'.$asset->id)->assertAccepted();
    Queue::assertPushed(DeleteAssetJob::class, 1);
    $this->assertModelExists($asset);
});

it('returns 429 after the upload request limit', function () {
    Passport::actingAs(User::factory()->create());
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->postJson('/api/assets/initiate', [])->assertUnprocessable();
    }
    $this->postJson('/api/assets/initiate', [])->assertTooManyRequests();
});

it('initiates every allowed upload format', function (string $filename, string $mime, string $type) {
    Passport::actingAs(User::factory()->create());
    $this->postJson('/api/assets/initiate', [
        'filename' => $filename, 'mime_type' => $mime, 'expected_size_bytes' => 12,
    ])->assertCreated()->assertJsonPath('data.type', $type);
    $this->assertDatabaseHas('assets', ['original_name' => $filename, 'mime_type' => $mime]);
})->with([
    ['image.jpg', 'image/jpeg', 'image'], ['image.png', 'image/png', 'image'],
    ['image.webp', 'image/webp', 'image'], ['book.pdf', 'application/pdf', 'pdf'],
    ['notes.txt', 'text/plain', 'text'], ['song.mp3', 'audio/mpeg', 'audio'],
    ['movie.mp4', 'video/mp4', 'video'], ['files.zip', 'application/zip', 'archive'],
]);

it('enforces asset database constraints independently of request validation', function (string $field, mixed $value) {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Requires PostgreSQL check constraints.');
    }
    $asset = Asset::factory()->create();
    expect(fn () => DB::transaction(function () use ($asset, $field, $value) {
        DB::table('assets')->where('id', $asset->id)->update([$field => $value]);
    }))->toThrow(QueryException::class);
})->with([
    ['expected_size_bytes', -1], ['size_bytes', -1], ['status', 'unknown'], ['type', 'executable'],
]);

it('finishes previously validating uploads immediately without a queued job', function () {
    Storage::fake('r2');
    Queue::fake([ValidateAssetJob::class]);
    Process::fake();
    Process::preventStrayProcesses();
    $asset = Asset::factory()->validating()->create();
    Storage::disk('r2')->put($asset->staging_key, 'Hello world!');
    Passport::actingAs($asset->owner);

    $this->postJson('/api/assets/'.$asset->id.'/complete')->assertOk()->assertJsonPath('data.status', 'ready');

    Queue::assertNothingPushed();
    Process::assertNothingRan();
    expect(Storage::disk('r2')->get($asset->object_key))->toBe('Hello world!');
});

it('returns 503 for a completion storage outage and succeeds when the same upload is retried', function () {
    $disk = Storage::fake('r2');
    Queue::fake([ValidateAssetJob::class, DeleteAssetJob::class]);
    $asset = Asset::factory()->create();
    $disk->put($asset->staging_key, 'Hello world!');
    Passport::actingAs($asset->owner);
    $failingDisk = Mockery::mock($disk);
    $failingDisk->shouldReceive('readStream')->once()->andThrow(new RuntimeException('private storage diagnostic'));
    Storage::set('r2', $failingDisk);

    $this->postJson('/api/assets/'.$asset->id.'/complete')->assertServiceUnavailable()
        ->assertJsonPath('message', 'Asset storage is temporarily unavailable. Retry to finish this upload.');
    expect($asset->fresh()->status)->toBe(UploadStatus::Validating);
    expect($asset->fresh()->metadata)->toBeNull();
    $disk->put($asset->staging_key, 'Changed text');
    Storage::set('r2', $disk);
    $this->postJson('/api/assets/'.$asset->id.'/complete')->assertOk()->assertJsonPath('data.status', 'ready');
    expect($disk->get($asset->object_key))->toBe('Hello world!');
    Queue::assertNothingPushed();
});
