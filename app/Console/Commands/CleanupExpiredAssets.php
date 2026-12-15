<?php

namespace App\Console\Commands;

use App\Enums\UploadStatus;
use App\Jobs\DeleteAssetJob;
use App\Jobs\ValidateAssetJob;
use App\Models\Asset;
use App\Models\ProductAsset;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class CleanupExpiredAssets extends Command
{
    protected $signature = 'assets:cleanup';

    protected $description = 'Expire uploads, retry interrupted work, and reconcile private asset storage';

    public function handle(): int
    {
        try {
            Asset::whereNull('storage_cleaned_at')->eachById(function (Asset $candidate): void {
                DB::transaction(function () use ($candidate): void {
                    $asset = Asset::lockForUpdate()->findOrFail($candidate->id);
                    if ($asset->status === UploadStatus::Pending && $asset->upload_expires_at->isPast()) {
                        $asset->status = UploadStatus::Expired;
                        $asset->save();
                    }
                    if (in_array($asset->status, [UploadStatus::Expired, UploadStatus::Rejected, UploadStatus::Deleting], true)) {
                        DeleteAssetJob::dispatch($asset->id)->afterCommit();
                    } elseif ($asset->status === UploadStatus::Validating && $asset->updated_at->lt(now()->subMinutes(15))) {
                        ValidateAssetJob::dispatch($asset->id)->afterCommit();
                        $asset->touch();
                    } elseif ($asset->status === UploadStatus::Ready && $asset->staging_key !== null && $asset->upload_expires_at->isPast()) {
                        if (! Storage::disk($asset->disk)->delete($asset->staging_key)) {
                            throw new \RuntimeException('Staging deletion failed.');
                        }
                        $asset->staging_key = null;
                        $asset->save();
                    }
                });
            });
            $disks = Asset::distinct()->pluck('disk')->push(config('assets.disk'))->unique();
            $cutoff = now()->subHours(config('assets.orphan_grace_hours'))->timestamp;
            foreach ($disks as $diskName) {
                $disk = Storage::disk($diskName);
                foreach (['staging', 'assets'] as $prefix) {
                    foreach ($disk->getDriver()->listContents($prefix, true) as $item) {
                        if (! $item->isFile() || $item->lastModified() === null || $item->lastModified() >= $cutoff) {
                            continue;
                        }
                        $referenced = Asset::where('disk', $diskName)->where(function ($query) use ($item): void {
                            $query->where('object_key', $item->path())->orWhere('staging_key', $item->path());
                        })->exists();
                        if (! $referenced && ! ProductAsset::where('storage_disk', $diskName)->where('storage_key', $item->path())->exists()) {
                            if (! $disk->delete($item->path())) {
                                throw new \RuntimeException('Orphan deletion failed.');
                            }
                        }
                    }
                }
            }
        } catch (Throwable) {
            Log::warning('Asset cleanup could not complete; it will retry on the next schedule.');
            $this->error('Asset cleanup infrastructure is unavailable.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
