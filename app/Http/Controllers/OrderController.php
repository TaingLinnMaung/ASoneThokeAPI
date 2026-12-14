<?php

namespace App\Http\Controllers;

use App\Http\Requests\CheckoutRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Services\CheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrderController extends Controller
{
    public function store(CheckoutRequest $request, CheckoutService $checkout): JsonResponse
    {
        $result = $checkout->checkout($request->user(), $request->integer('product_id'), strtolower($request->validated('checkout_key')));

        return OrderResource::make($result['order'])->response()->setStatusCode($result['created'] ? 201 : 200);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        return OrderResource::collection($request->user()->orders()->latest('id')->paginate(20));
    }

    public function show(Request $request, Order $order): OrderResource
    {
        abort_unless($order->buyer_id === $request->user()->id, 404);

        return OrderResource::make($order);
    }
}
