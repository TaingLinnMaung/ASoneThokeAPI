<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class AssetFactory extends Factory
{
    public function definition(): array
    {
        $id = (string) Str::uuid();

        return [
            'id' => $id, 'user_id' => User::factory(), 'disk' => 'r2',
            'object_key' => 'assets/testing/'.$id.'/'.Str::uuid(),
            'staging_key' => 'staging/testing/'.$id.'/'.Str::uuid(),
            'original_name' => 'notes.txt', 'mime_type' => 'text/plain',
            'expected_size_bytes' => 12, 'type' => 'text', 'status' => 'pending',
            'upload_expires_at' => now()->addMinutes(15),
        ];
    }

    public function validating(): static
    {
        return $this->state(fn (): array => ['status' => 'validating']);
    }

    public function ready(): static
    {
        return $this->state(fn (): array => ['status' => 'ready', 'size_bytes' => 12]);
    }
}
