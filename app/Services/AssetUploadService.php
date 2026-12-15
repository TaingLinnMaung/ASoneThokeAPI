<?php

namespace App\Services;

use App\Enums\AssetKind;
use App\Enums\AssetStatus;
use App\Jobs\ValidateProductAsset;
use App\Models\Product;
use App\Models\ProductAsset;
use App\Models\SellerProfile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AssetUploadService
{
    public function upload(Product $product, UploadedFile $file, array $attributes): ProductAsset
    {
        $asset = DB::transaction(function () use ($product, $file, $attributes): ProductAsset {
            SellerProfile::whereKey($product->seller_profile_id)->lockForUpdate()->firstOrFail();
            $product = Product::lockForUpdate()->findOrFail($product->id);
            Gate::authorize('update', $product);
            $size = $file->getSize();
            $kind = AssetKind::from($attributes['kind']);
            $expectedMime = $kind === AssetKind::Video ? 'video/mp4' : 'application/pdf';
            if ((new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()) !== $expectedMime) {
                throw ValidationException::withMessages(['file' => 'File contents do not match the selected format.']);
            }
            $limit = config($kind === AssetKind::Video ? 'marketplace.video_max_bytes' : 'marketplace.file_max_bytes');
            $used = ProductAsset::whereHas('product', fn ($query) => $query->where('seller_profile_id', $product->seller_profile_id))->sum('size_bytes');
            if ($size > $limit || $used + $size > config('marketplace.seller_quota_bytes')) {
                throw ValidationException::withMessages(['file' => 'Upload exceeds the file limit or seller storage quota.']);
            }
            $asset = new ProductAsset;
            $asset->forceFill([
                'product_id' => $product->id, 'title' => $attributes['title'], 'kind' => $kind,
                'storage_disk' => config('marketplace.disk'),
                'storage_key' => 'assets/'.Str::uuid().($kind === AssetKind::Video ? '.mp4' : '.pdf'),
                'mime_type' => $kind === AssetKind::Video ? 'video/mp4' : 'application/pdf',
                'size_bytes' => $size, 'sort_order' => $attributes['sort_order'] ?? 0,
                'is_preview' => $attributes['is_preview'] ?? false, 'status' => AssetStatus::Pending,
            ])->save();

            return $asset;
        }, 3);
        try {
            $stream = fopen($file->getRealPath(), 'rb');
            try {
                if (! Storage::disk($asset->storage_disk)->put($asset->storage_key, $stream)) {
                    throw new \RuntimeException('Private upload failed.');
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            DB::transaction(function () use ($asset): void {
                $stored = ProductAsset::lockForUpdate()->find($asset->id);
                if ($stored === null) {
                    Storage::disk($asset->storage_disk)->delete($asset->storage_key);
                    abort(409, 'Upload was removed.');
                }
                $stored->uploaded_at = now();
                $stored->save();
            });
            Bus::dispatchNow(new ValidateProductAsset($asset->id));
        } catch (Throwable $exception) {
            ProductAsset::whereKey($asset->id)->where('status', AssetStatus::Pending)->update([
                'status' => AssetStatus::Failed->value, 'failure_reason' => 'Upload could not complete. Remove this upload and retry.',
            ]);
            throw $exception;
        }

        $asset->refresh();
        if ($asset->status === AssetStatus::Failed) {
            throw ValidationException::withMessages(['file' => $asset->failure_reason]);
        }

        return $asset;
    }
}
