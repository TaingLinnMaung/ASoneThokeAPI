<?php

use App\Http\Controllers\AdminDirectoryController;
use App\Http\Controllers\AssetAccessController;
use App\Http\Controllers\AssetController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\MarketplaceAdminController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductAssetController;
use App\Http\Controllers\SellerOrderController;
use App\Http\Controllers\SellerProductController;
use App\Http\Controllers\SellerProfileController;
use App\Http\Controllers\UploadRulesController;
use App\Http\Controllers\UserRoleController;
use App\Http\Middleware\EnsureActiveAccount;
use Illuminate\Support\Facades\Route;

foreach (['product', 'asset', 'order', 'access', 'sellerProfile', 'user'] as $parameter) {
    Route::pattern($parameter, '[0-9]+');
}

Route::patch('users/{userId}/role', [UserRoleController::class, 'update'])
    ->whereNumber('userId')
    ->middleware(['auth:api', EnsureActiveAccount::class]);

Route::prefix('seller')->middleware(['auth:api', EnsureActiveAccount::class])->group(function (): void {
    Route::post('register', [SellerProfileController::class, 'register']);
    Route::get('profile', [SellerProfileController::class, 'show']);
});

Route::prefix('auth')->group(function (): void {
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:10,1');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:api-login');

    Route::middleware('auth:api')->group(function (): void {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
    });
});

Route::get('categories', [CatalogController::class, 'categories']);
Route::get('products', [CatalogController::class, 'index']);
Route::get('products/{product}', [CatalogController::class, 'show'])->whereNumber('product');
Route::post('assets/{asset}/access', [AssetAccessController::class, 'store'])->middleware('throttle:60,1');
Route::get('assets/{asset}/delivery', [AssetAccessController::class, 'show'])
    ->middleware('signed')->name('assets.deliver');
Route::put('assets/{uploadAsset}/upload', [AssetController::class, 'upload'])
    ->whereUuid('uploadAsset')->middleware(['signed', 'throttle:60,1'])->name('assets.upload');
Route::get('assets/{uploadAsset}/download', [AssetController::class, 'download'])
    ->whereUuid('uploadAsset')->middleware('signed')->name('assets.download');

Route::middleware(['auth:api', EnsureActiveAccount::class])->group(function (): void {
    Route::get('upload-rules', UploadRulesController::class);
    Route::post('assets/initiate', [AssetController::class, 'initiate'])->middleware('throttle:asset-uploads');
    Route::get('assets', [AssetController::class, 'index']);
    Route::get('assets/{uploadAsset}', [AssetController::class, 'show'])->whereUuid('uploadAsset');
    Route::post('assets/{uploadAsset}/complete', [AssetController::class, 'complete'])->whereUuid('uploadAsset')->middleware('throttle:asset-operations');
    Route::get('assets/{uploadAsset}/access', [AssetController::class, 'access'])->whereUuid('uploadAsset')->middleware('throttle:asset-operations');
    Route::delete('assets/{uploadAsset}', [AssetController::class, 'destroy'])->whereUuid('uploadAsset')->middleware('throttle:asset-operations');
    Route::prefix('seller')->group(function (): void {
        Route::get('orders', [SellerOrderController::class, 'index']);
        Route::get('orders/{order}', [SellerOrderController::class, 'show']);
        Route::post('orders/{order}/approve', [SellerOrderController::class, 'approve']);
        Route::post('orders/{order}/reject', [SellerOrderController::class, 'reject']);
        Route::apiResource('products', SellerProductController::class)->except('destroy');
        Route::post('products/{product}/publish', [SellerProductController::class, 'publish']);
        Route::post('products/{product}/archive', [SellerProductController::class, 'archive']);
        Route::post('products/{product}/assets', [ProductAssetController::class, 'store'])->middleware('throttle:10,1');
        Route::patch('products/{product}/assets/{asset}', [ProductAssetController::class, 'update']);
        Route::delete('products/{product}/assets/{asset}', [ProductAssetController::class, 'destroy']);
    });
    Route::apiResource('orders', OrderController::class)->only(['index', 'store', 'show']);
    Route::get('library', [LibraryController::class, 'index']);
    Route::get('library/{product}', [LibraryController::class, 'show']);
    Route::prefix('admin')->group(function (): void {
        Route::get('overview', [AdminDirectoryController::class, 'overview']);
        Route::get('users', [AdminDirectoryController::class, 'users']);
        Route::get('seller-profiles', [AdminDirectoryController::class, 'sellers']);
        Route::patch('seller-profiles/{sellerProfile}/status', [MarketplaceAdminController::class, 'seller']);
        Route::patch('products/{product}/moderation', [MarketplaceAdminController::class, 'product']);
        Route::post('accesses/{access}/revoke', [MarketplaceAdminController::class, 'revoke']);
        Route::patch('users/{user}/status', [MarketplaceAdminController::class, 'account']);
    });
});
