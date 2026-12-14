<?php

namespace App\Models;

use App\Enums\ProductStatus;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['category_id', 'description', 'price_mmk', 'slug', 'title'])]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'status' => ProductStatus::class,
            'price_mmk' => 'integer',
            'first_published_at' => 'datetime',
            'blocked_at' => 'datetime',
        ];
    }

    public function sellerProfile(): BelongsTo
    {
        return $this->belongsTo(SellerProfile::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function assets(): HasMany
    {
        return $this->hasMany(ProductAsset::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function accesses(): HasMany
    {
        return $this->hasMany(ProductAccess::class);
    }

    #[Scope]
    protected function publiclyVisible(Builder $query): Builder
    {
        return $query->where('status', ProductStatus::Published)->whereNull('blocked_at')
            ->whereHas('category', fn (Builder $query) => $query->where('is_enabled', true))
            ->whereHas('sellerProfile', fn (Builder $query) => $query->where('status', 'active')
                ->whereHas('user', fn (Builder $query) => $query->where('status', 'active')));
    }
}
