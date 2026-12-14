<?php

namespace App\Http\Controllers;

use App\Http\Resources\ProductResource;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class LibraryController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return ProductResource::collection(Product::whereHas('accesses', fn ($query) => $query
            ->where('user_id', $request->user()->id)->whereNull('revoked_at'))
            ->with(['category', 'sellerProfile'])->latest('id')->paginate(20));
    }

    public function show(Request $request, Product $product): ProductResource
    {
        abort_unless($request->user()->productAccesses()->where('product_id', $product->id)->whereNull('revoked_at')->exists(), 404);

        return ProductResource::make($product->load(['category', 'sellerProfile',
            'assets' => fn ($query) => $query->where('status', 'ready')->orderBy('sort_order')->orderBy('id')]));
    }
}
