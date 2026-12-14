<?php

namespace App\Jobs;

use App\Enums\AssetStatus;
use App\Models\Product;
use App\Models\ProductAsset;
use App\Services\AssetInspector;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class ValidateProductAsset implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 170;

    public array $backoff = [30, 120];

    public function __construct(public int $assetId) {}

    public function handle(AssetInspector $inspector): void
    {
        $asset = ProductAsset::find($this->assetId);
        if ($asset === null || $asset->status !== AssetStatus::Pending || $asset->uploaded_at === null) {
            return;
        }
        $reason = $inspector->rejectionReason($asset);
        DB::transaction(function () use ($asset, $reason): void {
            Product::whereKey($asset->product_id)->lockForUpdate()->firstOrFail();
            ProductAsset::whereKey($asset->id)->where('status', AssetStatus::Pending)->update([
                'status' => $reason === null ? AssetStatus::Ready->value : AssetStatus::Failed->value,
                'failure_reason' => $reason,
            ]);
        });
    }

    public function failed(?Throwable $exception): void
    {
        ProductAsset::whereKey($this->assetId)->where('status', AssetStatus::Pending)->update([
            'status' => AssetStatus::Failed->value, 'failure_reason' => 'Validation could not complete. Remove this upload and retry.',
        ]);
    }
}
