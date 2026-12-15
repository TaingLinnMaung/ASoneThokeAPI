<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CategorySeeder extends Seeder
{
    public function run(): void
    {
        foreach (['video' => 'Video', 'collection' => 'Collection', 'manga' => 'Manga'] as $code => $name) {
            DB::table('categories')->upsert([
                'code' => $code, 'name' => $name, 'is_enabled' => true,
                'created_at' => now(), 'updated_at' => now(),
            ], ['code'], ['name', 'is_enabled', 'updated_at']);
        }
    }
}
