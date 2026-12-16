<?php

use App\Models\MarketplaceAudit;
use App\Models\Product;
use App\Models\ProductAsset;
use App\Models\User;
use App\Services\CheckoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

it('routes each purchase to its own shop and keeps buyer history separate', function () {
    $buyer = User::factory()->create();
    $first = Product::factory()->published()->create();
    $other = Product::factory()->published()->create();
    $asset = ProductAsset::factory()->ready()->create(['product_id' => $first->id, 'is_preview' => false]);
    Passport::actingAs($buyer);
    $payload = ['product_id' => $first->id, 'checkout_key' => (string) Str::uuid()];
    $id = $this->postJson('/api/orders', $payload)->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
    $this->postJson('/api/orders', $payload)->assertOk()->assertJsonPath('data.id', $id);
    $foreign = $this->postJson('/api/orders', ['product_id' => $other->id, 'checkout_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    $this->getJson('/api/orders')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/library/'.$first->id)->assertNotFound();
    $this->postJson('/api/assets/'.$asset->id.'/access')->assertForbidden();
    $this->assertDatabaseEmpty('product_accesses');

    $owner = $first->sellerProfile->user;
    Passport::actingAs($owner);
    $this->getJson('/api/orders')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/orders/$id")->assertNotFound();
    $this->getJson('/api/seller/orders')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.seller_profile_id', $first->seller_profile_id)
        ->assertJsonMissingPath('data.0.checkout_key');
    $this->getJson("/api/seller/orders/$id")->assertOk()->assertJsonPath('data.buyer_id', $buyer->id)
        ->assertJsonMissingPath('data.checkout_key');
    $this->getJson("/api/seller/orders/$foreign")->assertNotFound();
    $this->postJson("/api/seller/orders/$foreign/approve")->assertNotFound();
    $this->postJson("/api/seller/orders/$foreign/reject")->assertNotFound();
    $this->postJson("/api/seller/orders/$id/approve")->assertOk()->assertJsonPath('data.status', 'paid');
    $this->postJson("/api/seller/orders/$id/reject")->assertConflict();
    $this->assertDatabaseHas('marketplace_audits', ['action' => 'access.granted', 'actor_id' => $owner->id,
        'seller_profile_id' => $first->seller_profile_id, 'user_id' => $buyer->id, 'order_id' => $id]);
    $this->assertDatabaseHas('orders', ['id' => $foreign, 'status' => 'pending']);
    $this->assertDatabaseCount('product_accesses', 1);

    Passport::actingAs($buyer);
    $this->getJson("/api/orders/$id")->assertOk()->assertJsonPath('data.status', 'paid');
    $this->getJson('/api/library/'.$first->id)->assertOk()->assertJsonPath('data.assets.0.id', $asset->id);
    $this->postJson('/api/assets/'.$asset->id.'/access')->assertOk();
    $this->getJson('/api/library/'.$other->id)->assertNotFound();
});

it('returns 404 for decisions and details without ownership', function (string $role) {
    $product = Product::factory()->published()->create();
    $buyer = User::factory()->create();
    $order = app(CheckoutService::class)->checkout($buyer, $product->id, (string) Str::uuid())['order'];
    Passport::actingAs($role === 'buyer' ? $buyer : User::factory()->create(['role' => $role]));
    $this->getJson('/api/seller/orders')->assertForbidden();
    $this->getJson("/api/seller/orders/{$order->id}")->assertNotFound();
    $this->postJson("/api/seller/orders/{$order->id}/approve")->assertNotFound();
    $this->postJson("/api/seller/orders/{$order->id}/reject")->assertNotFound();
    $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'pending']);
    $this->assertDatabaseEmpty('product_accesses');
})->with(['buyer', 'admin', 'super-admin']);

it('returns 401 for anonymous seller order requests', function () {
    $this->getJson('/api/seller/orders')->assertUnauthorized();
    $this->getJson('/api/seller/orders/1')->assertUnauthorized();
    $this->postJson('/api/seller/orders/1/approve')->assertUnauthorized();
    $this->postJson('/api/seller/orders/1/reject')->assertUnauthorized();
});

it('returns 422 for forged routing and decision fields at checkout', function (string $key) {
    $product = Product::factory()->published()->create();
    Passport::actingAs(User::factory()->create());
    $this->postJson('/api/orders', ['product_id' => $product->id, 'checkout_key' => (string) Str::uuid(), $key => 1])
        ->assertUnprocessable()->assertJsonValidationErrors($key);
    $this->assertDatabaseEmpty('orders');
})->with(['seller_profile_id', 'seller_id', 'buyer_id', 'status', 'paid_at']);

it('keeps rejection final on replay without granting access', function () {
    $buyer = User::factory()->create();
    $product = Product::factory()->published()->create();
    $key = (string) Str::uuid();
    $order = app(CheckoutService::class)->checkout($buyer, $product->id, $key)['order'];
    Passport::actingAs($product->sellerProfile->user);
    $this->postJson("/api/seller/orders/{$order->id}/reject")->assertOk()
        ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.paid_at', null);
    $this->postJson("/api/seller/orders/{$order->id}/approve")->assertConflict();
    Passport::actingAs($buyer);
    $this->postJson('/api/orders', ['product_id' => $product->id, 'checkout_key' => strtoupper($key)])
        ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.id', $order->id);
    $this->getJson("/api/library/{$product->id}")->assertNotFound();
    $this->assertDatabaseCount('orders', 1);
    $this->assertDatabaseEmpty('product_accesses');
    $this->assertDatabaseHas('marketplace_audits', ['order_id' => $order->id, 'action' => 'order.rejected']);
    $this->assertDatabaseCount('marketplace_audits', 2);
});

it('rechecks eligibility before granting private content', function (string $change, int $status) {
    $product = Product::factory()->published()->create();
    $buyer = User::factory()->create();
    $order = app(CheckoutService::class)->checkout($buyer, $product->id, (string) Str::uuid())['order'];
    $owner = $product->sellerProfile->user;
    match ($change) {
        'profile' => $product->sellerProfile->forceFill(['status' => 'suspend'])->save(),
        'seller' => $owner->forceFill(['status' => 'suspended'])->save(),
        'buyer' => $buyer->forceFill(['status' => 'suspended'])->save(),
        'blocked' => $product->forceFill(['blocked_at' => now()])->save(),
        'archived' => $product->forceFill(['status' => 'archived'])->save(),
        'category' => $product->category->update(['is_enabled' => false]),
        'amount' => $order->forceFill(['amount_mmk' => 10])->save(),
    };
    Passport::actingAs($owner);
    $this->postJson("/api/seller/orders/{$order->id}/approve")->assertStatus($status);
    if ($status === 403) {
        $this->getJson('/api/seller/orders')->assertForbidden();
        $this->postJson("/api/seller/orders/{$order->id}/reject")->assertForbidden();
    }
    $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'pending']);
    $this->assertDatabaseEmpty('product_accesses');
})->with([['profile', 403], ['seller', 403], ['buyer', 409], ['blocked', 409], ['archived', 409], ['category', 409], ['amount', 409]]);

it('rolls back approval and the grant when recording the decision fails', function () {
    $product = Product::factory()->published()->create();
    $service = app(CheckoutService::class);
    $order = $service->checkout(User::factory()->create(), $product->id, (string) Str::uuid())['order'];
    MarketplaceAudit::creating(fn () => throw new RuntimeException('Audit unavailable'));
    try {
        expect(fn () => $service->approve($product->sellerProfile->user, $order))->toThrow(RuntimeException::class, 'Audit unavailable');
    } finally {
        MarketplaceAudit::flushEventListeners();
        MarketplaceAudit::clearBootedModels();
    }
    $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'pending', 'paid_at' => null]);
    $this->assertDatabaseEmpty('product_accesses');
    $this->assertDatabaseCount('marketplace_audits', 1);
});
