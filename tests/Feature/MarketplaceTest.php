<?php

use App\Enums\AccountStatus;
use App\Enums\ProductStatus;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\MarketplaceAudit;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductAccess;
use App\Models\ProductAsset;
use App\Models\User;
use App\Services\CheckoutService;
use Database\Seeders\CategorySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

it('seeds fixed categories idempotently and keeps disabled categories private', function () {
    $this->seed(CategorySeeder::class);
    $this->seed(CategorySeeder::class);
    $this->assertDatabaseCount('categories', 3);
    Category::factory()->create(['code' => 'disabled-category', 'is_enabled' => false]);
    $this->getJson('/api/categories')->assertOk()->assertJsonCount(3, 'data')
        ->assertJsonFragment(['code' => 'video', 'name' => 'Video'])
        ->assertJsonFragment(['code' => 'collection', 'name' => 'Collection'])
        ->assertJsonFragment(['code' => 'manga', 'name' => 'Manga']);
});

it('completes seller approval publication checkout and library access', function () {
    $seller = User::factory()->create();
    $category = Category::factory()->create();
    Passport::actingAs($seller);
    $this->postJson('/api/seller/register', ['shop_name' => 'Learning', 'description' => 'Licensed content'])->assertCreated();
    $profile = $seller->sellerProfile()->sole();
    expect($profile->slug)->toBe('seller-'.$profile->id);
    $this->postJson('/api/seller/products', ['title' => 'Lessons', 'slug' => 'lessons', 'category_id' => $category->id])->assertForbidden();
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    Passport::actingAs($admin);
    $this->patchJson('/api/admin/seller-profiles/'.$profile->id.'/status', ['status' => 'active', 'reason' => 'Verified ownership'])->assertOk();
    Passport::actingAs($seller->fresh());
    $productId = $this->postJson('/api/seller/products', ['title' => 'Lessons', 'slug' => 'lessons', 'category_id' => $category->id])->assertCreated()->json('data.id');
    $this->postJson('/api/seller/products/'.$productId.'/publish')->assertUnprocessable();
    ProductAsset::factory()->ready()->create(['product_id' => $productId]);
    $this->postJson('/api/seller/products/'.$productId.'/publish')->assertOk()->assertJsonPath('data.status', 'published');
    $buyer = User::factory()->create();
    Passport::actingAs($buyer);
    $key = (string) Str::uuid();
    $orderId = $this->postJson('/api/orders', ['product_id' => $productId, 'checkout_key' => $key])->assertCreated()
        ->assertJsonPath('data.amount_mmk', 0)->assertJsonPath('data.status', 'pending')->assertJsonPath('data.paid_at', null)->json('data.id');
    $this->getJson('/api/library')->assertOk()->assertJsonCount(0, 'data');
    Passport::actingAs($seller->fresh());
    $this->postJson("/api/seller/orders/$orderId/approve")->assertOk()->assertJsonPath('data.status', 'paid');
    Passport::actingAs($buyer);
    $this->getJson('/api/library')->assertOk()->assertJsonPath('data.0.id', $productId);
    $this->getJson('/api/library/'.$productId)->assertOk()->assertJsonCount(1, 'data.assets');
    Product::whereKey($productId)->update(['status' => 'archived', 'price_mmk' => 5000]);
    $this->postJson('/api/orders', ['product_id' => $productId, 'checkout_key' => $key])->assertOk()->assertJsonPath('data.id', $orderId);
    $this->assertDatabaseCount('orders', 1);
    $this->assertDatabaseCount('product_accesses', 1);
    $this->assertDatabaseHas('marketplace_audits', ['actor_id' => $admin->id, 'action' => 'seller.status_changed']);
});

it('rejects mismatched checkout keys duplicate access and another pending order', function () {
    $buyer = User::factory()->create();
    $product = Product::factory()->published()->create();
    $other = Product::factory()->published()->create();
    Passport::actingAs($buyer);
    $key = (string) Str::uuid();
    $this->postJson('/api/orders', ['product_id' => $product->id, 'checkout_key' => $key])->assertCreated();
    app(CheckoutService::class)->approve($product->sellerProfile->user, Order::sole());
    $this->postJson('/api/orders', ['product_id' => $other->id, 'checkout_key' => $key])->assertConflict();
    $this->postJson('/api/orders', ['product_id' => $product->id, 'checkout_key' => (string) Str::uuid()])->assertConflict()->assertJsonPath('product_id', $product->id);
    $pending = Order::factory()->create(['buyer_id' => $buyer->id, 'product_id' => $other->id, 'status' => 'pending', 'paid_at' => null]);
    $this->postJson('/api/orders', ['product_id' => $other->id, 'checkout_key' => (string) Str::uuid()])->assertConflict()->assertJsonPath('order_id', $pending->id);
    $this->assertDatabaseCount('orders', 2);
});

it('denies self purchase and paid checkout and client supplied money', function () {
    $product = Product::factory()->published()->create();
    Passport::actingAs($product->sellerProfile->user);
    $this->postJson('/api/orders', ['product_id' => $product->id, 'checkout_key' => (string) Str::uuid()])->assertForbidden();
    Passport::actingAs(User::factory()->create());
    $this->postJson('/api/orders', ['product_id' => $product->id, 'checkout_key' => (string) Str::uuid(), 'amount_mmk' => 0])->assertUnprocessable();
    $product->forceFill(['price_mmk' => 1000])->save();
    $this->postJson('/api/orders', ['product_id' => $product->id, 'checkout_key' => (string) Str::uuid()])->assertUnprocessable();
    $this->assertDatabaseCount('orders', 0);
});

it('hides unavailable listings from browsing and checkout', function (string $condition) {
    $product = Product::factory()->published()->create();
    match ($condition) {
        'draft' => $product->forceFill(['status' => 'draft'])->save(),
        'blocked' => $product->forceFill(['blocked_at' => now()])->save(),
        'category' => $product->category->update(['is_enabled' => false]),
        'seller' => $product->sellerProfile->forceFill(['status' => 'suspend'])->save(),
        'account' => $product->sellerProfile->user->forceFill(['status' => 'suspended'])->save(),
    };
    $this->getJson('/api/products/'.$product->id)->assertNotFound();
    Passport::actingAs(User::factory()->create());
    $this->postJson('/api/orders', ['product_id' => $product->id, 'checkout_key' => (string) Str::uuid()])->assertNotFound();
})->with(['draft', 'blocked', 'category', 'seller', 'account']);

it('protects seller ownership publication and server controlled fields', function () {
    $product = Product::factory()->create();
    Passport::actingAs(User::factory()->create());
    $this->patchJson('/api/seller/products/'.$product->id, ['title' => 'Stolen'])->assertNotFound();
    Passport::actingAs($product->sellerProfile->user);
    $this->patchJson('/api/seller/products/'.$product->id, ['status' => 'published'])->assertUnprocessable();
    $this->patchJson('/api/seller/products/'.$product->id, ['price_mmk' => 100])->assertUnprocessable();
    $disabled = Category::factory()->create(['is_enabled' => false]);
    $this->patchJson('/api/seller/products/'.$product->id, ['category_id' => $disabled->id])->assertUnprocessable();
    ProductAsset::factory()->ready()->create(['product_id' => $product->id, 'is_preview' => true]);
    $this->postJson('/api/seller/products/'.$product->id.'/publish')->assertUnprocessable();
    ProductAsset::factory()->create(['product_id' => $product->id]);
    $this->postJson('/api/seller/products/'.$product->id.'/publish')->assertUnprocessable();
    expect($product->fresh()->status)->toBe(ProductStatus::Draft);
});

it('revokes and regrants the single entitlement while retaining audit and order history', function () {
    $product = Product::factory()->published()->create();
    $buyer = User::factory()->create();
    $first = app(CheckoutService::class)->checkout($buyer, $product->id, (string) Str::uuid())['order'];
    app(CheckoutService::class)->approve($product->sellerProfile->user, $first);
    $access = ProductAccess::sole();
    Passport::actingAs(User::factory()->create(['role' => 'admin']));
    $this->postJson('/api/admin/accesses/'.$access->id.'/revoke', ['reason' => 'Requested by buyer'])->assertNoContent();
    Passport::actingAs($buyer);
    $this->getJson('/api/library/'.$product->id)->assertNotFound();
    $this->postJson('/api/orders', ['product_id' => $product->id, 'checkout_key' => $first->checkout_key])
        ->assertOk()->assertJsonPath('data.id', $first->id)->assertJsonPath('data.status', 'paid');
    $this->assertDatabaseCount('orders', 1);
    $this->assertDatabaseCount('marketplace_audits', 3);
    $this->getJson('/api/library/'.$product->id)->assertNotFound();
    Passport::actingAs($product->sellerProfile->user);
    $this->postJson("/api/seller/orders/{$first->id}/approve")->assertConflict();
    Passport::actingAs($buyer);
    $secondId = $this->postJson('/api/orders', ['product_id' => $product->id, 'checkout_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    expect($access->fresh()->revoked_at)->not->toBeNull();
    $this->getJson('/api/library/'.$product->id)->assertNotFound();
    app(CheckoutService::class)->approve($product->sellerProfile->user, Order::findOrFail($secondId));
    $this->getJson('/api/library/'.$product->id)->assertOk();
    expect($access->fresh()->order_id)->toBe($secondId)->not->toBe($first->id);
    expect($access->fresh()->revoked_at)->toBeNull();
    $this->assertDatabaseCount('product_accesses', 1);
    $this->assertDatabaseCount('orders', 2);
    $this->assertDatabaseHas('marketplace_audits', ['order_id' => $first->id, 'action' => 'access.revoked']);
});

it('restricts moderation and records account suspension without changing roles', function () {
    $user = User::factory()->create();
    $admin = User::factory()->create(['role' => 'admin']);
    Passport::actingAs($admin);
    $this->patchJson('/api/admin/users/'.$user->id.'/status', ['status' => 'suspended', 'reason' => 'Abuse'])->assertForbidden();
    $super = User::factory()->create(['role' => 'super-admin']);
    Passport::actingAs($super);
    $this->patchJson('/api/admin/users/'.$super->id.'/status', ['status' => 'suspended', 'reason' => 'Self'])->assertUnprocessable();
    $this->patchJson('/api/admin/users/'.$user->id.'/status', ['status' => 'suspended', 'reason' => 'Abuse'])->assertNoContent();
    expect($user->fresh()->status)->toBe(AccountStatus::Suspended);
    expect($user->fresh()->role)->toBe(UserRole::User);
    Passport::actingAs($user->fresh());
    $this->getJson('/api/library')->assertForbidden();
    $this->getJson('/api/auth/me')->assertOk();
    $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertForbidden();
});

it('hides another buyers orders and library', function () {
    $access = ProductAccess::factory()->create();
    Passport::actingAs(User::factory()->create());
    $this->getJson('/api/orders/'.$access->order_id)->assertNotFound();
    $this->getJson('/api/library/'.$access->product_id)->assertNotFound();
});

it('requires authentication for marketplace writes and library', function () {
    $this->postJson('/api/orders')->assertUnauthorized();
    $this->getJson('/api/library')->assertUnauthorized();
    $this->postJson('/api/seller/products')->assertUnauthorized();
});

it('enforces entitlement identity pending uniqueness and nonnegative money in PostgreSQL', function () {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL integrity coverage.');
    }
    $order = Order::factory()->create(['status' => 'pending', 'paid_at' => null]);
    $wrongBuyer = User::factory()->create();
    expect(fn () => DB::transaction(fn () => ProductAccess::factory()->create(['order_id' => $order->id, 'user_id' => $wrongBuyer->id, 'product_id' => $order->product_id])))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => Order::factory()->create(['buyer_id' => $order->buyer_id, 'product_id' => $order->product_id, 'status' => 'pending'])))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => $order->forceFill(['amount_mmk' => -1])->save()))->toThrow(QueryException::class);
    $audit = MarketplaceAudit::factory()->create();
    expect(fn () => DB::transaction(fn () => DB::table('marketplace_audits')->where('id', $audit->id)->delete()))->toThrow(QueryException::class);
});

it('rolls back order and entitlement when audit persistence fails', function () {
    $product = Product::factory()->published()->create();
    $buyer = User::factory()->create();
    MarketplaceAudit::creating(fn () => throw new RuntimeException('Audit unavailable'));
    try {
        expect(fn () => app(CheckoutService::class)->checkout($buyer, $product->id, (string) Str::uuid()))->toThrow(RuntimeException::class, 'Audit unavailable');
    } finally {
        MarketplaceAudit::flushEventListeners();
        MarketplaceAudit::clearBootedModels();
    }
    $this->assertDatabaseCount('orders', 0);
    $this->assertDatabaseCount('product_accesses', 0);
});

it('checks suspension on existing Passport tokens while keeping me and logout available', function () {
    configurePassportTestClient();
    $buyer = User::factory()->create();
    $token = $buyer->createToken('Before suspension');
    $headers = ['Authorization' => 'Bearer '.$token->accessToken];
    $this->getJson('/api/library', $headers)->assertOk();
    $buyer->forceFill(['status' => 'suspended'])->save();
    Auth::forgetGuards();
    $this->getJson('/api/library', $headers)->assertForbidden();
    $this->getJson('/api/auth/me', $headers)->assertOk();
    $this->postJson('/api/auth/logout', [], $headers)->assertNoContent();
});

it('allows both administrator roles to block and unblock products with audited reasons', function (string $role) {
    $product = Product::factory()->published()->create();
    $admin = User::factory()->create(['role' => $role]);
    Passport::actingAs($admin);
    $this->patchJson('/api/admin/products/'.$product->id.'/moderation', ['blocked' => true])->assertUnprocessable();
    $this->patchJson('/api/admin/products/'.$product->id.'/moderation', ['blocked' => true, 'reason' => 'Copyright complaint'])->assertOk();
    expect($product->fresh()->blocked_at)->not->toBeNull();
    $this->assertDatabaseHas('marketplace_audits', ['actor_id' => $admin->id, 'product_id' => $product->id, 'action' => 'product.blocked', 'reason' => 'Copyright complaint']);
    $this->patchJson('/api/admin/products/'.$product->id.'/moderation', ['blocked' => false, 'reason' => 'License verified'])->assertOk();
    expect($product->fresh()->blocked_at)->toBeNull();
})->with(['admin', 'super-admin']);

it('denies ordinary users all administrative marketplace actions', function () {
    $access = ProductAccess::factory()->create();
    Passport::actingAs(User::factory()->create());
    $this->patchJson('/api/admin/products/'.$access->product_id.'/moderation', ['blocked' => true, 'reason' => 'Fake'])->assertForbidden();
    $this->patchJson('/api/admin/seller-profiles/'.$access->product->seller_profile_id.'/status', ['status' => 'active', 'reason' => 'Fake'])->assertForbidden();
    $this->postJson('/api/admin/accesses/'.$access->id.'/revoke', ['reason' => 'Fake'])->assertForbidden();
    $this->assertDatabaseCount('marketplace_audits', 0);
});

it('rejects duplicate seller product slugs without breaking the transaction', function () {
    $product = Product::factory()->create();
    Passport::actingAs($product->sellerProfile->user);
    $this->postJson('/api/seller/products', ['title' => 'Duplicate', 'slug' => $product->slug, 'category_id' => $product->category_id])
        ->assertUnprocessable()->assertJsonValidationErrors('slug');
    $this->assertDatabaseCount('products', 1);
});

it('returns 404 for malformed resource identifiers instead of database errors', function () {
    Passport::actingAs(User::factory()->create());
    $this->getJson('/api/orders/not-a-number')->assertNotFound();
    $this->getJson('/api/library/not-a-number')->assertNotFound();
    $this->postJson('/api/assets/not-a-number/access')->assertNotFound();
});
