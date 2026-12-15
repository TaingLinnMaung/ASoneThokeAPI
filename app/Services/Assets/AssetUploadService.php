<?php

namespace App\Services\Assets;

use App\Enums\UploadStatus;
use App\Jobs\DeleteAssetJob;
use App\Jobs\ValidateAssetJob;
use App\Models\Asset;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class AssetUploadService
{
    public function __construct(private AssetStorage $storage) {}

    /** @param resource $source */
    public function receive(Asset $asset, mixed $source, string $contentType): void
    {
        $this->authorizeUpload($asset);
        if (strtolower(trim(explode(';', $contentType)[0])) !== $asset->mime_type) {
            throw ValidationException::withMessages(['file' => 'Content type does not match the declared format.']);
        }
        $temporary = tmpfile();
        if ($temporary === false || ! is_resource($source)) {
            if (is_resource($temporary)) {
                fclose($temporary);
            }
            throw new HttpException(503, 'Asset storage is temporarily unavailable.');
        }
        try {
            $bytes = stream_copy_to_stream($source, $temporary, $asset->expected_size_bytes + 1);
            if ($bytes === false) {
                throw new HttpException(503, 'Asset storage is temporarily unavailable.');
            }
            if ($bytes !== $asset->expected_size_bytes) {
                throw ValidationException::withMessages(['file' => 'File size does not match the declared size.']);
            }
            DB::transaction(function () use ($asset, $temporary): void {
                $asset = Asset::lockForUpdate()->findOrFail($asset->id);
                $this->authorizeUpload($asset);
                $temporaryKey = $asset->staging_key.'.'.Str::uuid().'.upload';
                $disk = null;
                try {
                    $disk = Storage::disk($asset->disk);
                    rewind($temporary);
                    if (! $disk->put($temporaryKey, $temporary, ['visibility' => 'private'])
                        || ! $disk->move($temporaryKey, $asset->staging_key)) {
                        throw new HttpException(503, 'Asset storage is temporarily unavailable.');
                    }
                } catch (Throwable) {
                    throw new HttpException(503, 'Asset storage is temporarily unavailable.');
                } finally {
                    try {
                        $disk?->delete($temporaryKey);
                    } catch (Throwable) {
                        // Orphan cleanup retries temporary files after storage recovers.
                    }
                }
            });
        } finally {
            fclose($temporary);
        }
    }

    private function authorizeUpload(Asset $asset): void
    {
        abort_unless($this->storage->isLocal($asset) && $asset->owner !== null, 404);
        Gate::forUser($asset->owner)->authorize('update', $asset);
        abort_unless($asset->status === UploadStatus::Pending && $asset->staging_key !== null, 409, 'This upload cannot be completed.');
        abort_if($asset->upload_expires_at->isPast(), 409, 'This upload has expired.');
    }

    /** @param array{filename: string, mime_type: string, expected_size_bytes: int} $input */
    public function initiate(User $user, array $input): array
    {
        return DB::transaction(function () use ($user, $input): array {
            DB::table('asset_upload_locks')->where('id', 1)->lockForUpdate()->firstOrFail();
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $reserved = Asset::whereNull('storage_cleaned_at');
            $size = (int) $input['expected_size_bytes'];
            if ((clone $reserved)->sum('expected_size_bytes') + $size > config('assets.global_quota_bytes')
                || (clone $reserved)->where('user_id', $user->id)->sum('expected_size_bytes') + $size > config('assets.user_quota_bytes')) {
                throw ValidationException::withMessages(['expected_size_bytes' => 'Asset storage quota exceeded.']);
            }
            if ($user->assets()->whereIn('status', [UploadStatus::Pending, UploadStatus::Validating])->count() >= config('assets.pending_limit')) {
                throw ValidationException::withMessages(['expected_size_bytes' => 'Too many unfinished uploads.']);
            }
            $id = (string) Str::uuid();
            $asset = new Asset;
            $asset->forceFill([
                'id' => $id, 'user_id' => $user->id, 'disk' => config('assets.disk'),
                'object_key' => 'assets/'.$user->id.'/'.$id.'/'.Str::uuid(),
                'staging_key' => 'staging/'.$user->id.'/'.$id.'/'.Str::uuid(),
                'original_name' => $input['filename'], 'mime_type' => $input['mime_type'],
                'expected_size_bytes' => $size,
                'type' => config('assets.formats')[$input['mime_type']]['type'],
                'status' => UploadStatus::Pending,
                'upload_expires_at' => now()->addMinutes(config('assets.upload_minutes')),
            ])->save();

            return ['asset' => $asset, 'upload' => $this->storage->uploadUrl($asset)];
        }, 3);
    }

    public function complete(Asset $asset): Asset
    {
        $asset = DB::transaction(function () use ($asset): Asset {
            $asset = Asset::lockForUpdate()->findOrFail($asset->id);
            if (in_array($asset->status, [UploadStatus::Ready, UploadStatus::Validating], true)) {
                return $asset;
            }
            abort_unless($asset->status === UploadStatus::Pending, 409, 'This upload cannot be completed.');
            if ($asset->upload_expires_at->isPast()) {
                $asset->status = UploadStatus::Expired;
                $asset->save();
                DeleteAssetJob::dispatch($asset->id)->afterCommit();

                return $asset;
            }
            $asset->status = UploadStatus::Validating;
            $asset->save();

            return $asset;
        }, 3);
        abort_if($asset->status === UploadStatus::Expired, 409, 'This upload has expired.');

        if ($asset->status === UploadStatus::Validating) {
            try {
                Bus::dispatchNow(new ValidateAssetJob($asset->id));
            } catch (Throwable) {
                throw new HttpException(503, 'Asset storage is temporarily unavailable. Retry to finish this upload.');
            }
            $asset->refresh();
        }
        if ($asset->status === UploadStatus::Rejected) {
            throw ValidationException::withMessages(['file' => $asset->metadata['failure_reason'] ?? 'This file could not be accepted.']);
        }

        return $asset;
    }

    public function delete(Asset $asset): Asset
    {
        return DB::transaction(function () use ($asset): Asset {
            $asset = Asset::lockForUpdate()->findOrFail($asset->id);
            if ($asset->status === UploadStatus::Deleted || $asset->status === UploadStatus::Deleting) {
                return $asset;
            }
            abort_unless($asset->status === UploadStatus::Ready, 409, 'Only ready assets can be deleted.');
            $asset->status = UploadStatus::Deleting;
            $asset->save();
            DeleteAssetJob::dispatch($asset->id)->afterCommit();

            return $asset;
        }, 3);
    }
}
