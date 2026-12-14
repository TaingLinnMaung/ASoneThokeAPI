<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Order> */
class OrderFactory extends Factory
{
    public function definition(): array
    {
        return ['buyer_id' => User::factory(), 'product_id' => Product::factory(), 'amount_mmk' => 0,
            'status' => 'paid', 'checkout_key' => fake()->uuid(), 'paid_at' => now()];
    }
}
