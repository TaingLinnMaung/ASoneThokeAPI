<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductAsset;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ProductAsset> */
class ProductAssetFactory extends Factory
{
    public function definition(): array
    {
        return ['product_id' => Product::factory(), 'title' => 'Chapter one', 'kind' => 'file',
            'storage_disk' => 'marketplace', 'storage_key' => 'assets/'.fake()->uuid().'.pdf',
            'mime_type' => 'application/pdf', 'size_bytes' => 32, 'sort_order' => 0, 'is_preview' => false,
            'status' => 'pending'];
    }

    public function ready(): static
    {
        return $this->state(fn () => ['status' => 'ready', 'uploaded_at' => now()]);
    }
}
