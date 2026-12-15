<?php

namespace App\Jobs;

use App\Enums\UploadStatus;
use App\Models\Asset;
use App\Services\Assets\AssetInspector;
use App\Services\Assets\AssetStorage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ValidateAssetJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public array $backoff = [30, 120];

    public function __construct(public string $assetId) {}

    public function handle(AssetInspector $inspector, AssetStorage $storage): void
    {
        try {
            DB::transaction(function () use ($inspector, $storage): void {
                $asset = Asset::lockForUpdate()->find($this->assetId);
                if ($asset === null || $asset->status !== UploadStatus::Validating) {
                    return;
                }
                $disk = Storage::disk($asset->disk);
                if (! $disk->exists($asset->object_key)) {
                    if (! $disk->exists($asset->staging_key)) {
                        $this->reject($asset, 'Uploaded file is missing.');

                        return;
                    }
                    if ($disk->size($asset->staging_key) !== $asset->expected_size_bytes) {
                        $this->reject($asset, 'File size does not match the declared size.');

                        return;
                    }
                    $disk->getDriver()->copy($asset->staging_key, $asset->object_key, [
                        'visibility' => 'private',
                        'MetadataDirective' => 'REPLACE', 'ContentType' => $asset->mime_type,
                        'ContentDisposition' => $storage->disposition($asset), 'CacheControl' => 'private, no-store',
                    ]);
                }
                if ($disk->size($asset->object_key) !== $asset->expected_size_bytes) {
                    $this->reject($asset, 'File size does not match the declared size.');

                    return;
                }
                $temporary = tmpfile();
                if ($temporary === false) {
                    throw new RuntimeException('Unable to allocate asset validation storage.');
                }
                $source = null;
                try {
                    $source = $disk->readStream($asset->object_key);
                    if (! is_resource($source)) {
                        throw new RuntimeException('Unable to read asset snapshot.');
                    }
                    $bytes = stream_copy_to_stream($source, $temporary, $asset->expected_size_bytes + 1);
                    if ($bytes !== $asset->expected_size_bytes) {
                        $this->reject($asset, 'File size does not match the declared size.');

                        return;
                    }
                    fflush($temporary);
                    $reason = $inspector->rejectionReason($asset, stream_get_meta_data($temporary)['uri']);
                    if ($reason !== null) {
                        $this->reject($asset, $reason);

                        return;
                    }
                    $asset->forceFill(['status' => UploadStatus::Ready, 'size_bytes' => $bytes])->save();
                } finally {
                    if (is_resource($source)) {
                        fclose($source);
                    }
                    fclose($temporary);
                }
            });
        } catch (Throwable) {
            // Provider exceptions may contain signed requests or credentials.
            throw new RuntimeException('Asset validation infrastructure is unavailable.');
        }
    }

    private function reject(Asset $asset, string $reason): void
    {
        $asset->forceFill(['status' => UploadStatus::Rejected, 'metadata' => ['failure_reason' => $reason]])->save();
        DeleteAssetJob::dispatch($asset->id)->afterCommit();
    }

    public function failed(?Throwable $exception): void
    {
        Asset::whereKey($this->assetId)->where('status', UploadStatus::Validating)->update([
            'status' => UploadStatus::Rejected->value,
            'metadata' => json_encode(['failure_reason' => 'Validation could not complete. Start a new upload.']),
        ]);
    }
}
