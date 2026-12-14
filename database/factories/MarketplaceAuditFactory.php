<?php

namespace Database\Factories;

use App\Models\MarketplaceAudit;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MarketplaceAudit> */
class MarketplaceAuditFactory extends Factory
{
    public function definition(): array
    {
        return ['actor_id' => User::factory(), 'action' => 'test.recorded', 'reason' => 'Test audit record.'];
    }
}
