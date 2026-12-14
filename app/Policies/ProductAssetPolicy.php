<?php

namespace App\Policies;

use App\Enums\AssetStatus;
use App\Enums\SellerStatus;
use App\Models\Product;
use App\Models\ProductAsset;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class ProductAssetPolicy
{
    public function view(?User $user, ProductAsset $asset): bool
    {
        if ($asset->status !== AssetStatus::Ready || $asset->product->blocked_at !== null) {
            return false;
        }
        if ($user !== null && ! $user->isActive()) {
            return false;
        }
        if ($asset->is_preview && Product::publiclyVisible()->whereKey($asset->product_id)->exists()) {
            return true;
        }
        if ($user === null) {
            return false;
        }
        if (Gate::forUser($user)->allows('moderate-marketplace')) {
            return true;
        }
        if ($asset->product->sellerProfile->user_id === $user->id
            && $asset->product->sellerProfile->status === SellerStatus::Active) {
            return true;
        }

        return $user->productAccesses()->where('product_id', $asset->product_id)->whereNull('revoked_at')->exists();
    }
}
