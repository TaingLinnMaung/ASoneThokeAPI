<?php

namespace App\Http\Resources;

use App\Models\SellerProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SellerProfile */
class AdminSellerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'shop_name' => $this->shop_name,
            'description' => $this->description,
            'status' => $this->status->value,
            'created_at' => $this->created_at,
            'user' => AdminUserResource::make($this->whenLoaded('user')),
        ];
    }
}
