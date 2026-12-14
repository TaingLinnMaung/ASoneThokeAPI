<?php

namespace App\Models;

use App\Enums\AssetKind;
use App\Enums\AssetStatus;
use Database\Factories\ProductAssetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['is_preview', 'sort_order', 'title'])]
class ProductAsset extends Model
{
    /** @use HasFactory<ProductAssetFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'kind' => AssetKind::class,
            'status' => AssetStatus::class,
            'size_bytes' => 'integer',
            'sort_order' => 'integer',
            'is_preview' => 'boolean',
            'uploaded_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
