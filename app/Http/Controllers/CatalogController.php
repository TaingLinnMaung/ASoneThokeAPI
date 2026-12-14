<?php

namespace App\Http\Controllers;

use App\Http\Resources\CategoryResource;
use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CatalogController extends Controller
{
    public function categories(): AnonymousResourceCollection
    {
        return CategoryResource::collection(Category::where('is_enabled', true)->orderBy('id')->get());
    }

    public function index(): AnonymousResourceCollection
    {
        return ProductResource::collection(Product::publiclyVisible()->with(['category', 'sellerProfile'])->latest('id')->paginate(20));
    }

    public function show(int $product): ProductResource
    {
        return ProductResource::make(Product::publiclyVisible()->with(['category', 'sellerProfile',
            'assets' => fn ($query) => $query->where('status', 'ready')->orderBy('sort_order')->orderBy('id'),
        ])->findOrFail($product));
    }
}
