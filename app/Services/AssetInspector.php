<?php

namespace App\Services;

use App\Enums\AssetKind;
use App\Models\ProductAsset;
use Illuminate\Support\Facades\Storage;

class AssetInspector
{
    /** A non-null result is a permanent rejection; infrastructure errors are retried. */
    public function rejectionReason(ProductAsset $asset): ?string
    {
        $disk = Storage::disk($asset->storage_disk);
        if (! $disk->exists($asset->storage_key)) {
            return 'Uploaded file is missing.';
        }
        $path = $disk->path($asset->storage_key);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $expected = $asset->kind === AssetKind::Video ? 'video/mp4' : 'application/pdf';
        if ($mime !== $expected || $disk->size($asset->storage_key) !== $asset->size_bytes) {
            return 'File contents do not match the declared format or size.';
        }

        return null;
    }
}
