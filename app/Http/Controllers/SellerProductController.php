<?php

namespace App\Http\Controllers;

use App\Enums\ProductStatus;
use App\Http\Requests\ProductRequest;
use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\SellerProfile;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SellerProductController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('create', Product::class);

        return ProductResource::collection($request->user()->sellerProfile->products()->with(['category', 'sellerProfile'])->latest('id')->paginate(20));
    }

    public function store(ProductRequest $request): JsonResponse
    {
        Gate::authorize('create', Product::class);
        try {
            $product = DB::transaction(function () use ($request): Product {
                $profile = SellerProfile::where('user_id', $request->user()->id)->lockForUpdate()->firstOrFail();
                abort_unless($profile->status->value === 'active', 403);
                Category::where('is_enabled', true)->lockForUpdate()->findOrFail($request->integer('category_id'));

                return $profile->products()->create($request->validated())->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => 'This seller already uses that slug.']);
        }

        return ProductResource::make($product->load(['category', 'sellerProfile']))->response()->setStatusCode(201);
    }

    public function show(Product $product): ProductResource
    {
        Gate::authorize('update', $product);

        return ProductResource::make($product->load(['category', 'sellerProfile', 'assets' => fn ($query) => $query->orderBy('sort_order')->orderBy('id')]));
    }

    public function update(ProductRequest $request, Product $product): ProductResource
    {
        Gate::authorize('update', $product);
        try {
            $product = DB::transaction(function () use ($request, $product): Product {
                SellerProfile::whereKey($product->seller_profile_id)->lockForUpdate()->firstOrFail();
                $product = Product::lockForUpdate()->findOrFail($product->id);
                Gate::authorize('update', $product);
                $categoryId = $request->validated('category_id', $product->category_id);
                Category::where('is_enabled', true)->lockForUpdate()->findOrFail($categoryId);
                $product->update($request->validated());

                return $product;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => 'This seller already uses that slug.']);
        }

        return ProductResource::make($product->load(['category', 'sellerProfile']));
    }

    public function publish(Product $product): ProductResource
    {
        return $this->transition($product, ProductStatus::Published);
    }

    public function archive(Product $product): ProductResource
    {
        return $this->transition($product, ProductStatus::Archived);
    }

    private function transition(Product $product, ProductStatus $status): ProductResource
    {
        Gate::authorize('update', $product);
        $product = DB::transaction(function () use ($product, $status): Product {
            SellerProfile::whereKey($product->seller_profile_id)->lockForUpdate()->firstOrFail();
            $product = Product::lockForUpdate()->findOrFail($product->id);
            Gate::authorize('update', $product);
            if ($status === ProductStatus::Published) {
                $category = Category::lockForUpdate()->findOrFail($product->category_id);
                if (! $category->is_enabled || $product->price_mmk !== 0
                    || ! $product->assets()->where('status', 'ready')->where('is_preview', false)->exists()
                    || $product->assets()->where('status', '!=', 'ready')->exists()) {
                    throw ValidationException::withMessages(['product' => 'Publishing requires an enabled category, zero price and ready content including a non-preview asset.']);
                }
                $product->first_published_at ??= now();
            }
            $product->status = $status;
            $product->save();

            return $product;
        });

        return ProductResource::make($product->load(['category', 'sellerProfile']));
    }
}
