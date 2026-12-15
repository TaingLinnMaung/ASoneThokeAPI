<?php

namespace App\Jobs;

use App\Enums\UploadStatus;
use App\Models\Asset;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class DeleteAssetJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public array $backoff = [30, 120];

    public function __construct(public string $assetId) {}

    public function handle(): void
    {
        try {
            DB::transaction(function (): void {
                $asset = Asset::lockForUpdate()->find($this->assetId);
                if ($asset === null || $asset->storage_cleaned_at !== null
                    || ! in_array($asset->status, [UploadStatus::Deleting, UploadStatus::Expired, UploadStatus::Rejected], true)) {
                    return;
                }
                $disk = Storage::disk($asset->disk);
                if (! $disk->delete($asset->object_key)) {
                    throw new RuntimeException('Asset deletion failed.');
                }
                if ($asset->upload_expires_at->isFuture()) {
                    return;
                }
                if ($asset->staging_key !== null && ! $disk->delete($asset->staging_key)) {
                    throw new RuntimeException('Staging deletion failed.');
                }
                $asset->staging_key = null;
                $asset->storage_cleaned_at = now();
                if ($asset->status === UploadStatus::Deleting) {
                    $asset->status = UploadStatus::Deleted;
                }
                $asset->save();
            });
        } catch (Throwable) {
            throw new RuntimeException('Asset cleanup storage is unavailable.');
        }
    }
}
