<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CategorySeeder extends Seeder
{
    public function run(): void
    {
        foreach ([['video', 'Video', true], ['file', 'File', true], ['game_item', 'Game item', false]] as [$code, $name, $enabled]) {
            DB::table('categories')->insertOrIgnore([
                'code' => $code, 'name' => $name, 'is_enabled' => $enabled,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
