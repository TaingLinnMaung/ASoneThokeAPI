<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Category;
use App\Models\MarketplaceAudit;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductAccess;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

class CheckoutService
{
    /** @return array{order: Order, created: bool} */
    public function checkout(User $buyer, int $productId, string $key): array
    {
        return DB::transaction(function () use ($buyer, $productId, $key): array {
            $buyer = User::lockForUpdate()->findOrFail($buyer->id);
            abort_unless($buyer->isActive(), 403, 'Account is suspended.');
            $existing = $buyer->orders()->where('checkout_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                abort_unless($existing->product_id === $productId, 409, 'Checkout key belongs to another product.');

                return ['order' => $existing, 'created' => false];
            }
            $listing = Product::findOrFail($productId);
            $profile = SellerProfile::lockForUpdate()->findOrFail($listing->seller_profile_id);
            $product = Product::lockForUpdate()->findOrFail($productId);
            Category::lockForUpdate()->findOrFail($product->category_id);
            abort_unless(Product::publiclyVisible()->whereKey($productId)->exists(), 404);
            abort_if($profile->user_id === $buyer->id, 403, 'Self-purchase is not allowed.');
            abort_unless($product->price_mmk === 0, 422, 'Paid checkout is not enabled.');
            $pending = $buyer->orders()->where('product_id', $productId)->where('status', OrderStatus::Pending)->lockForUpdate()->first();
            if ($pending !== null) {
                throw new HttpResponseException(response()->json(['message' => 'A pending order already exists.', 'order_id' => $pending->id], 409));
            }
            $access = $buyer->productAccesses()->where('product_id', $productId)->lockForUpdate()->first();
            if ($access !== null && $access->revoked_at === null) {
                throw new HttpResponseException(response()->json(['message' => 'Product is already in your library.', 'product_id' => $productId], 409));
            }
            $order = new Order;
            $order->forceFill(['buyer_id' => $buyer->id, 'product_id' => $productId, 'amount_mmk' => $product->price_mmk,
                'checkout_key' => $key, 'status' => OrderStatus::Paid, 'paid_at' => now()])->save();
            $access ??= new ProductAccess;
            $access->forceFill(['user_id' => $buyer->id, 'product_id' => $productId, 'order_id' => $order->id,
                'granted_at' => now(), 'revoked_at' => null])->save();
            (new MarketplaceAudit)->forceFill(['actor_id' => $buyer->id, 'action' => 'access.granted',
                'reason' => 'Free checkout completed.', 'user_id' => $buyer->id, 'product_id' => $productId,
                'order_id' => $order->id, 'product_access_id' => $access->id])->save();

            return ['order' => $order, 'created' => true];
        }, 3);
    }
}
