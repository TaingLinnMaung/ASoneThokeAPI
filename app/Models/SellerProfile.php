<?php

namespace App\Models;

use App\Enums\SellerStatus;
use Database\Factories\SellerProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Str;

#[Fillable(['shop_name', 'description'])]
class SellerProfile extends Model
{
    /** @use HasFactory<SellerProfileFactory> */
    use HasFactory;

    protected $table = 'seller_profile';

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected static function booted(): void
    {
        static::creating(function (SellerProfile $profile): void {
            $profile->slug = 'seller-'.Str::uuid();
        });
        static::created(function (SellerProfile $profile): void {
            $profile->slug = 'seller-'.$profile->id;
            $profile->saveQuietly();
        });
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** @return HasManyThrough<Order, Product, $this> */
    public function orders(): HasManyThrough
    {
        return $this->hasManyThrough(Order::class, Product::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => SellerStatus::class];
    }
}
