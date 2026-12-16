<?php

use App\Models\Product;
use App\Models\ProductAccess;
use App\Models\ProductAsset;
use App\Models\User;
use App\Services\CheckoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

it('delivers private PDFs only to entitled viewers and never leaks storage keys', function () {
    Storage::fake('marketplace');
    $asset = ProductAsset::factory()->ready()->create();
    $asset->product->forceFill(['status' => 'published'])->save();
    Storage::disk('marketplace')->put($asset->storage_key, '%PDF-1.4 private content');
    $buyer = User::factory()->create();
    Passport::actingAs($buyer);
    $this->postJson('/api/assets/'.$asset->id.'/access')->assertForbidden();
    $pending = app(CheckoutService::class)->checkout($buyer, $asset->product_id, (string) Str::uuid())['order'];
    app(CheckoutService::class)->approve($asset->product->sellerProfile->user, $pending);
    $url = $this->postJson('/api/assets/'.$asset->id.'/access')->assertOk()->json('url');
    expect($url)->not->toContain($asset->storage_key);
    $this->get($url)->assertOk()->assertDownload('asset-'.$asset->id.'.pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->getJson('/api/library/'.$asset->product_id)->assertOk()->assertJsonMissingPath('data.assets.0.storage_key');
    Auth::forgetGuards();
    $this->get('/storage/'.$asset->storage_key)->assertNotFound();
});

it('rechecks entitlement account and takedown state on previously issued links', function (string $change) {
    Storage::fake('marketplace');
    $asset = ProductAsset::factory()->ready()->create();
    $asset->product->forceFill(['status' => 'published'])->save();
    Storage::disk('marketplace')->put($asset->storage_key, '%PDF-1.4 test');
    $buyer = User::factory()->create();
    $pending = app(CheckoutService::class)->checkout($buyer, $asset->product_id, (string) Str::uuid())['order'];
    app(CheckoutService::class)->approve($asset->product->sellerProfile->user, $pending);
    Passport::actingAs($buyer);
    $url = $this->postJson('/api/assets/'.$asset->id.'/access')->assertOk()->json('url');
    match ($change) {
        'revoked' => ProductAccess::query()->update(['revoked_at' => now()]),
        'suspended' => $buyer->forceFill(['status' => 'suspended'])->save(),
        'blocked' => $asset->product->forceFill(['blocked_at' => now()])->save(),
    };
    $this->get($url)->assertForbidden();
})->with(['revoked', 'suspended', 'blocked']);

it('keeps paid access after archive category disablement and seller suspension', function (string $change) {
    Storage::fake('marketplace');
    $asset = ProductAsset::factory()->ready()->create();
    $asset->product->forceFill(['status' => 'published'])->save();
    Storage::disk('marketplace')->put($asset->storage_key, '%PDF-1.4 test');
    $buyer = User::factory()->create();
    $pending = app(CheckoutService::class)->checkout($buyer, $asset->product_id, (string) Str::uuid())['order'];
    app(CheckoutService::class)->approve($asset->product->sellerProfile->user, $pending);
    match ($change) {
        'archived' => $asset->product->forceFill(['status' => 'archived'])->save(),
        'category' => $asset->product->category->update(['is_enabled' => false]),
        'seller' => $asset->product->sellerProfile->forceFill(['status' => 'suspend'])->save(),
        'seller account' => $asset->product->sellerProfile->user->forceFill(['status' => 'suspended'])->save(),
    };
    Passport::actingAs($buyer);
    $this->getJson('/api/library/'.$asset->product_id)->assertOk();
    $url = $this->postJson('/api/assets/'.$asset->id.'/access')->assertOk()->json('url');
    $this->get($url)->assertOk();
})->with(['archived', 'category', 'seller', 'seller account']);

it('limits anonymous previews to ready publicly visible content', function () {
    Storage::fake('marketplace');
    $product = Product::factory()->published()->create();
    $asset = ProductAsset::factory()->ready()->create(['product_id' => $product->id, 'is_preview' => true]);
    Storage::disk('marketplace')->put($asset->storage_key, '%PDF-1.4 preview');
    $url = $this->postJson('/api/assets/'.$asset->id.'/access')->assertOk()->json('url');
    $this->get($url)->assertOk();
    $product->forceFill(['status' => 'archived'])->save();
    $this->get($url)->assertForbidden();
    $this->postJson('/api/assets/'.$asset->id.'/access')->assertForbidden();
    $product->forceFill(['status' => 'published'])->save();
    $asset->forceFill(['status' => 'pending'])->save();
    $this->postJson('/api/assets/'.$asset->id.'/access')->assertForbidden();
});

it('rejects expired or tampered URLs and invalid bearer tokens', function () {
    $asset = ProductAsset::factory()->ready()->create(['is_preview' => true]);
    $asset->product->forceFill(['status' => 'published'])->save();
    $url = $this->postJson('/api/assets/'.$asset->id.'/access')->assertOk()->json('url');
    $this->get($url.'&extra=1')->assertForbidden();
    $this->travel(6)->minutes();
    $this->get($url)->assertForbidden();
    $this->postJson('/api/assets/'.$asset->id.'/access', [], ['Authorization' => 'Bearer invalid'])->assertUnauthorized();
});

it('serves byte ranges for video playback and supports HEAD', function () {
    Storage::fake('marketplace');
    $asset = ProductAsset::factory()->ready()->create(['kind' => 'video', 'mime_type' => 'video/mp4']);
    Storage::disk('marketplace')->put($asset->storage_key, '0123456789');
    Passport::actingAs($asset->product->sellerProfile->user);
    $url = $this->postJson('/api/assets/'.$asset->id.'/access')->assertOk()->json('url');
    $this->get($url, ['Range' => 'bytes=2-5'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 2-5/10')->assertHeader('Content-Length', '4');
    $this->head($url)->assertOk()->assertHeader('Content-Length', '10');
    $this->get($url, ['Range' => 'bytes=20-30'])->assertStatus(416);
});

it('permits explicit admin moderation but forbids blocked delivery even to admins', function () {
    $asset = ProductAsset::factory()->ready()->create();
    Passport::actingAs(User::factory()->create(['role' => 'admin']));
    $this->postJson('/api/assets/'.$asset->id.'/access')->assertOk();
    $asset->product->forceFill(['blocked_at' => now()])->save();
    $this->postJson('/api/assets/'.$asset->id.'/access')->assertForbidden();
});
