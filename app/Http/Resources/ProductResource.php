<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'title' => $this->title, 'slug' => $this->slug,
            'description' => $this->description, 'price_mmk' => $this->price_mmk,
            'status' => $this->status->value, 'blocked_at' => $this->blocked_at,
            'category' => CategoryResource::make($this->whenLoaded('category')),
            'seller' => $this->whenLoaded('sellerProfile', fn () => [
                'id' => $this->sellerProfile->id, 'shop_name' => $this->sellerProfile->shop_name,
                'slug' => $this->sellerProfile->slug,
            ]),
            'assets' => AssetResource::collection($this->whenLoaded('assets')),
        ];
    }
}
