<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'product_id' => $this->product_id, 'amount_mmk' => $this->amount_mmk,
            'status' => $this->status->value, 'checkout_key' => $this->checkout_key,
            'paid_at' => $this->paid_at, 'created_at' => $this->created_at];
    }
}
