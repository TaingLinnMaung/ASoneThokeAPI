<?php

namespace Database\Seeders;

use App\Models\SellerProfile;
use Illuminate\Database\Seeder;

class SellerProfileSeeder extends Seeder
{
    public function run(): void
    {
        SellerProfile::factory()->create();
    }
}
