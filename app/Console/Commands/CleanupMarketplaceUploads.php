<?php

namespace App\Console\Commands;

use App\Enums\AssetStatus;
use App\Models\Asset;
use App\Models\Product;
use App\Models\ProductAsset;
use App\Models\SellerProfile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CleanupMarketplaceUploads extends Command
{
    protected $signature = 'marketplace:cleanup-uploads';

    protected $description = 'Remove abandoned uploads and unreferenced private files older than 24 hours';

    public function handle(): int
    {
        $cutoff = now()->subDay();
        ProductAsset::where('status', '!=', AssetStatus::Ready)->where('updated_at', '<', $cutoff)
            ->eachById(function (ProductAsset $asset) use ($cutoff): void {
                DB::transaction(function () use ($asset, $cutoff): void {
                    $product = Product::find($asset->product_id);
                    if ($product === null) {
                        return;
                    }
                    SellerProfile::whereKey($product->seller_profile_id)->lockForUpdate()->firstOrFail();
                    Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
                    $asset = ProductAsset::lockForUpdate()->find($asset->id);
                    if ($asset === null || $asset->status === AssetStatus::Ready || $asset->updated_at->greaterThanOrEqualTo($cutoff)) {
                        return;
                    }
                    Storage::disk($asset->storage_disk)->delete($asset->storage_key);
                    $asset->delete();
                });
            });
        $diskName = config('marketplace.disk');
        $disk = Storage::disk($diskName);
        foreach ($disk->getDriver()->listContents('assets', true) as $item) {
            if ($item->isFile() && $item->lastModified() < $cutoff->timestamp
                && ! ProductAsset::where('storage_disk', $diskName)->where('storage_key', $item->path())->exists()
                && ! Asset::where('disk', $diskName)->where('object_key', $item->path())->exists()) {
                $disk->delete($item->path());
            }
        }

        return self::SUCCESS;
    }
}
