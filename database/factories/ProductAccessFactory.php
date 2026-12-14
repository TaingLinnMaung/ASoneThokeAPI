<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\ProductAccess;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ProductAccess> */
class ProductAccessFactory extends Factory
{
    public function definition(): array
    {
        return ['order_id' => Order::factory(),
            'user_id' => fn (array $attributes) => Order::findOrFail($attributes['order_id'])->buyer_id,
            'product_id' => fn (array $attributes) => Order::findOrFail($attributes['order_id'])->product_id,
            'granted_at' => now()];
    }
}
