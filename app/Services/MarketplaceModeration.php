<?php

namespace App\Services;

use App\Enums\AccountStatus;
use App\Enums\SellerStatus;
use App\Models\MarketplaceAudit;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductAccess;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class MarketplaceModeration
{
    public function seller(User $actor, SellerProfile $profile, SellerStatus $status, string $reason): SellerProfile
    {
        return DB::transaction(function () use ($actor, $profile, $status, $reason): SellerProfile {
            Gate::forUser($actor->fresh())->authorize('moderate-marketplace');
            $profile = SellerProfile::lockForUpdate()->findOrFail($profile->id);
            $before = $profile->status->value;
            $profile->status = $status;
            $profile->save();
            $this->audit($actor, 'seller.status_changed', $reason, ['seller_profile_id' => $profile->id], ['from' => $before, 'to' => $status->value]);

            return $profile;
        });
    }

    public function product(User $actor, Product $product, bool $blocked, string $reason): Product
    {
        return DB::transaction(function () use ($actor, $product, $blocked, $reason): Product {
            Gate::forUser($actor->fresh())->authorize('moderate-marketplace');
            $product = Product::lockForUpdate()->findOrFail($product->id);
            $product->blocked_at = $blocked ? ($product->blocked_at ?? now()) : null;
            $product->save();
            $this->audit($actor, $blocked ? 'product.blocked' : 'product.unblocked', $reason, ['product_id' => $product->id]);

            return $product;
        });
    }

    public function revoke(User $actor, ProductAccess $access, string $reason): void
    {
        DB::transaction(function () use ($actor, $access, $reason): void {
            Gate::forUser($actor->fresh())->authorize('moderate-marketplace');
            User::whereKey($access->user_id)->lockForUpdate()->firstOrFail();
            $current = ProductAccess::findOrFail($access->id);
            Order::whereKey($current->order_id)->lockForUpdate()->firstOrFail();
            $current = ProductAccess::lockForUpdate()->findOrFail($access->id);
            if ($current->revoked_at !== null) {
                return;
            }
            $current->revoked_at = now();
            $current->save();
            $this->audit($actor, 'access.revoked', $reason, ['product_access_id' => $current->id,
                'order_id' => $current->order_id, 'product_id' => $current->product_id, 'user_id' => $current->user_id]);
        }, 3);
    }

    public function account(User $actor, User $target, AccountStatus $status, string $reason): void
    {
        DB::transaction(function () use ($actor, $target, $status, $reason): void {
            $users = User::whereKey([$actor->id, $target->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $users->get($actor->id);
            Gate::forUser($actor)->authorize('manage-user-roles');
            abort_if($actor->id === $target->id && $status === AccountStatus::Suspended, 422, 'You cannot suspend your own account.');
            $target = $users->get($target->id);
            $before = $target->status->value;
            $target->status = $status;
            $target->save();
            $this->audit($actor, 'account.status_changed', $reason, ['user_id' => $target->id], ['from' => $before, 'to' => $status->value]);
        }, 3);
    }

    private function audit(User $actor, string $action, string $reason, array $references, array $details = []): void
    {
        (new MarketplaceAudit)->forceFill([...$references, 'actor_id' => $actor->id,
            'action' => $action, 'reason' => $reason, 'details' => $details])->save();
    }
}
