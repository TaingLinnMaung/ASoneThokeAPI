<?php

namespace App\Policies;

use App\Enums\SellerStatus;
use App\Models\Order;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class OrderPolicy
{
    public function viewSales(User $user): bool
    {
        return $user->isActive() && $user->sellerProfile?->status === SellerStatus::Active;
    }

    public function manageSale(User $user, Order $order): Response
    {
        if ($user->sellerProfile?->id !== $order->product->seller_profile_id) {
            return Response::denyAsNotFound();
        }

        return $this->viewSales($user)
            ? Response::allow()
            : Response::deny('An active seller profile is required.');
    }
}
