<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SellerOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'buyer_id' => $this->buyer_id,
            'product_id' => $this->product_id,
            'product_title' => $this->product->title,
            'seller_profile_id' => $this->product->seller_profile_id,
            'amount_mmk' => $this->amount_mmk,
            'status' => $this->status->value,
            'paid_at' => $this->paid_at,
            'created_at' => $this->created_at,
        ];
    }
}
