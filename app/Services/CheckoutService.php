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
use Illuminate\Support\Facades\Gate;

class CheckoutService
{
    /** @return array{order: Order, created: bool} */
    public function checkout(User $buyer, int $productId, string $key): array
    {
        return DB::transaction(function () use ($buyer, $productId, $key): array {
            $buyer = User::lockForUpdate()->findOrFail($buyer->id);
            abort_unless($buyer->isActive(), 403, 'Account is suspended.');
            $existing = $buyer->orders()->where('checkout_key', strtolower($key))->lockForUpdate()->first();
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
                'checkout_key' => strtolower($key), 'status' => OrderStatus::Pending])->save();
            (new MarketplaceAudit)->forceFill([
                'actor_id' => $buyer->id, 'action' => 'order.placed', 'reason' => 'Awaiting seller approval.',
                'user_id' => $buyer->id, 'product_id' => $productId, 'seller_profile_id' => $profile->id,
                'order_id' => $order->id,
            ])->save();

            return ['order' => $order, 'created' => true];
        }, 3);
    }

    public function approve(User $seller, Order $order): Order
    {
        return $this->decide($seller, $order, OrderStatus::Paid);
    }

    public function reject(User $seller, Order $order): Order
    {
        return $this->decide($seller, $order, OrderStatus::Cancelled);
    }

    private function decide(User $seller, Order $order, OrderStatus $decision): Order
    {
        Gate::forUser($seller)->authorize('manageSale', $order);

        return DB::transaction(function () use ($seller, $order, $decision): Order {
            $users = User::whereKey([$seller->id, $order->buyer_id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $seller = $users->get($seller->id);
            $buyer = $users->get($order->buyer_id);
            $profile = $seller->sellerProfile()->lockForUpdate()->firstOrFail();
            $seller->setRelation('sellerProfile', $profile);
            $product = $profile->products()->lockForUpdate()->findOrFail($order->product_id);
            $order = $product->orders()->where('buyer_id', $buyer->id)->lockForUpdate()->findOrFail($order->id);
            $order->setRelation('product', $product);
            Gate::forUser($seller)->authorize('manageSale', $order);
            abort_unless($order->status === OrderStatus::Pending, 409, 'Order has already been decided.');

            $approved = $decision === OrderStatus::Paid;
            $access = $approved ? $this->grant($order, $product, $buyer, $seller) : null;
            $order->status = $decision;
            $order->paid_at = $access?->granted_at;
            $order->save();

            (new MarketplaceAudit)->forceFill([
                'actor_id' => $seller->id, 'seller_profile_id' => $profile->id,
                'action' => $approved ? 'access.granted' : 'order.rejected',
                'reason' => $approved ? 'Seller approved order.' : 'Seller rejected order.',
                'user_id' => $buyer->id, 'product_id' => $product->id,
                'order_id' => $order->id, 'product_access_id' => $access?->id,
            ])->save();

            return $order;
        }, 3);
    }

    private function grant(Order $order, Product $product, User $buyer, User $seller): ProductAccess
    {
        Category::lockForUpdate()->findOrFail($product->category_id);
        abort_unless($buyer->isActive() && $buyer->id !== $seller->id, 409, 'Buyer is ineligible.');
        abort_unless($order->amount_mmk === 0 && $product->price_mmk === 0
            && Product::publiclyVisible()->whereKey($product->id)->exists(), 409, 'Product is unavailable.');

        $access = $buyer->productAccesses()->where('product_id', $product->id)->lockForUpdate()->first();
        abort_if($access !== null && $access->revoked_at === null, 409, 'Product already granted.');
        $access ??= new ProductAccess;
        $access->forceFill([
            'user_id' => $buyer->id, 'product_id' => $product->id,
            'order_id' => $order->id, 'granted_at' => now(), 'revoked_at' => null,
        ])->save();

        return $access;
    }
}
