<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\Product;
use App\Models\SellerProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Product> */
class ProductFactory extends Factory
{
    public function definition(): array
    {
        return ['seller_profile_id' => SellerProfile::factory()->state(['status' => 'active']),
            'category_id' => Category::factory(), 'title' => 'Learning collection', 'slug' => fake()->unique()->slug(3),
            'description' => 'Authorized learning content', 'price_mmk' => 0, 'status' => 'draft'];
    }

    public function published(): static
    {
        return $this->state(fn () => ['status' => 'published', 'first_published_at' => now()]);
    }
}
