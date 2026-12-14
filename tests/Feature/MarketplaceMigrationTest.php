<?php

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(DatabaseMigrations::class);

it('upgrades populated accounts without replacing users seller profiles or Passport tables', function () {
    $marketplace = require glob(database_path('migrations/*create_marketplace_tables.php'))[0];
    $accounts = require glob(database_path('migrations/*add_marketplace_account_fields.php'))[0];
    $marketplace->down();
    $accounts->down();
    $userId = DB::table('users')->insertGetId(['name' => 'Existing seller', 'email' => 'existing@example.test', 'password' => 'existing-hash',
        'role' => 'super-admin', 'created_at' => now(), 'updated_at' => now()]);
    $profileId = DB::table('seller_profile')->insertGetId(['user_id' => $userId, 'shop_name' => 'Existing shop', 'description' => 'Licensed',
        'status' => 'reject', 'created_at' => now(), 'updated_at' => now()]);
    $accounts->up();
    $marketplace->up();
    $this->assertDatabaseHas('users', ['id' => $userId, 'role' => 'super-admin', 'status' => 'active', 'password' => 'existing-hash']);
    $this->assertDatabaseHas('seller_profile', ['id' => $profileId, 'status' => 'reject', 'slug' => 'seller-'.$profileId, 'shop_name' => 'Existing shop']);
    expect(Schema::hasTable('oauth_access_tokens'))->toBeTrue();
    $marketplace->down();
    $accounts->down();
    $this->assertDatabaseHas('users', ['id' => $userId, 'role' => 'super-admin']);
    $this->assertDatabaseHas('seller_profile', ['id' => $profileId, 'status' => 'reject']);
    $accounts->up();
    $marketplace->up();
});
