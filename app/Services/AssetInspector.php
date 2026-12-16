<?php

namespace App\Services;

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
        if (! ProductFileFormats::matches($path, $asset->mime_type, $asset->kind) || $disk->size($asset->storage_key) !== $asset->size_bytes) {
            return 'File contents do not match the declared format or size.';
        }

        return null;
    }
}
