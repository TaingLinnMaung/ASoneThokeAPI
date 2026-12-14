<?php

namespace App\Http\Controllers;

use App\Enums\AccountStatus;
use App\Enums\SellerStatus;
use App\Http\Resources\ProductResource;
use App\Http\Resources\SellerProfileResource;
use App\Models\Product;
use App\Models\ProductAccess;
use App\Models\SellerProfile;
use App\Models\User;
use App\Services\MarketplaceModeration;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class MarketplaceAdminController extends Controller
{
    public function seller(Request $request, SellerProfile $sellerProfile, MarketplaceModeration $moderation): SellerProfileResource
    {
        Gate::authorize('moderate-marketplace');
        $data = $request->validate(['status' => ['required', Rule::enum(SellerStatus::class)], 'reason' => ['required', 'string', 'max:2000']]);

        return SellerProfileResource::make($moderation->seller($request->user(), $sellerProfile, SellerStatus::from($data['status']), $data['reason']));
    }

    public function product(Request $request, Product $product, MarketplaceModeration $moderation): ProductResource
    {
        Gate::authorize('moderate-marketplace');
        $data = $request->validate(['blocked' => ['required', 'boolean'], 'reason' => ['required', 'string', 'max:2000']]);

        return ProductResource::make($moderation->product($request->user(), $product, (bool) $data['blocked'], $data['reason']));
    }

    public function revoke(Request $request, ProductAccess $access, MarketplaceModeration $moderation): Response
    {
        Gate::authorize('moderate-marketplace');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $moderation->revoke($request->user(), $access, $data['reason']);

        return response()->noContent();
    }

    public function account(Request $request, User $user, MarketplaceModeration $moderation): Response
    {
        Gate::authorize('manage-user-roles');
        $data = $request->validate(['status' => ['required', Rule::enum(AccountStatus::class)], 'reason' => ['required', 'string', 'max:2000']]);
        $moderation->account($request->user(), $user, AccountStatus::from($data['status']), $data['reason']);

        return response()->noContent();
    }
}
