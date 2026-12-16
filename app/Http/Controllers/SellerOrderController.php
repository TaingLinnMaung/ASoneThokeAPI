<?php

namespace App\Http\Controllers;

use App\Http\Resources\SellerOrderResource;
use App\Models\Order;
use App\Services\CheckoutService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class SellerOrderController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewSales', Order::class);

        return SellerOrderResource::collection($request->user()->sellerProfile->orders()
            ->with('product')->latest('orders.id')->paginate(20));
    }

    public function show(Order $order): SellerOrderResource
    {
        Gate::authorize('manageSale', $order);

        return SellerOrderResource::make($order);
    }

    public function approve(Request $request, Order $order, CheckoutService $checkout): SellerOrderResource
    {
        return SellerOrderResource::make($checkout->approve($request->user(), $order));
    }

    public function reject(Request $request, Order $order, CheckoutService $checkout): SellerOrderResource
    {
        return SellerOrderResource::make($checkout->reject($request->user(), $order));
    }
}
