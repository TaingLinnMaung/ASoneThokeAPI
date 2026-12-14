<?php

namespace App\Http\Controllers;

use App\Enums\AssetStatus;
use App\Http\Requests\AssetUploadRequest;
use App\Http\Resources\AssetResource;
use App\Models\Product;
use App\Models\ProductAsset;
use App\Models\SellerProfile;
use App\Services\AssetUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class ProductAssetController extends Controller
{
    public function store(AssetUploadRequest $request, Product $product, AssetUploadService $uploads): JsonResponse
    {
        Gate::authorize('update', $product);
        $asset = $uploads->upload($product, $request->file('file'), $request->safe()->except('file'));

        return AssetResource::make($asset)->response()->setStatusCode(202);
    }

    public function update(Request $request, Product $product, ProductAsset $asset): AssetResource
    {
        Gate::authorize('update', $product);
        abort_unless($asset->product_id === $product->id, 404);
        $attributes = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:2147483647'],
            'is_preview' => ['sometimes', 'boolean'],
            'file' => ['missing'], 'storage_key' => ['missing'], 'storage_disk' => ['missing'],
            'status' => ['missing'], 'product_id' => ['missing'], 'kind' => ['missing'],
        ]);
        $asset = DB::transaction(function () use ($product, $asset, $attributes): ProductAsset {
            SellerProfile::whereKey($product->seller_profile_id)->lockForUpdate()->firstOrFail();
            $product = Product::lockForUpdate()->findOrFail($product->id);
            Gate::authorize('update', $product);
            $asset = ProductAsset::lockForUpdate()->findOrFail($asset->id);
            if (($attributes['is_preview'] ?? false) && ! $asset->is_preview && $product->first_published_at !== null) {
                abort_unless($product->assets()->where('id', '!=', $asset->id)->where('status', 'ready')->where('is_preview', false)->exists(), 422, 'A published collection needs non-preview content.');
            }
            $asset->update($attributes);

            return $asset;
        });

        return AssetResource::make($asset);
    }

    public function destroy(Product $product, ProductAsset $asset): Response
    {
        Gate::authorize('update', $product);
        abort_unless($asset->product_id === $product->id, 404);
        DB::transaction(function () use ($product, $asset): void {
            SellerProfile::whereKey($product->seller_profile_id)->lockForUpdate()->firstOrFail();
            $product = Product::lockForUpdate()->findOrFail($product->id);
            Gate::authorize('update', $product);
            $asset = ProductAsset::lockForUpdate()->findOrFail($asset->id);
            abort_if($product->first_published_at !== null && $asset->status === AssetStatus::Ready, 409, 'Published content cannot be deleted.');
            Storage::disk($asset->storage_disk)->delete($asset->storage_key);
            $asset->delete();
        });

        return response()->noContent();
    }
}
