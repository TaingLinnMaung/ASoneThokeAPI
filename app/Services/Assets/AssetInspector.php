<?php

namespace App\Services\Assets;

use App\Enums\AssetType;
use App\Models\Asset;

class AssetInspector
{
    /** Infrastructure errors throw; a reason means permanent rejection. */
    public function rejectionReason(Asset $asset, string $path): ?string
    {
        $format = config('assets.formats')[$asset->mime_type] ?? null;
        if ($format === null || filesize($path) !== $asset->expected_size_bytes || filesize($path) > $format['max_bytes']) {
            return 'File size does not match the declared size or permitted limit.';
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if ($mime !== $asset->mime_type) {
            return 'File contents do not match the declared format.';
        }
        if ($asset->type === AssetType::Image && @getimagesize($path) === false) {
            return 'Image cannot be decoded.';
        }

        return null;
    }
}
