<?php

namespace App\Policies;

use App\Enums\SellerStatus;
use App\Models\Product;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ProductPolicy
{
    public function create(User $user): bool
    {
        return $user->isActive() && $user->sellerProfile?->status === SellerStatus::Active;
    }

    public function update(User $user, Product $product): Response
    {
        if ($product->sellerProfile->user_id !== $user->id) {
            return Response::denyAsNotFound();
        }

        return $this->create($user) && $product->blocked_at === null
            ? Response::allow() : Response::deny('Seller or product is not authorized.');
    }
}
