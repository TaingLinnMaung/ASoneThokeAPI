<?php

use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

it('allows both admin roles to view dashboard totals and directory records', function (string $role) {
    $admin = User::factory()->create(['role' => $role]);
    SellerProfile::factory()->create(['status' => 'pending']);
    SellerProfile::factory()->create(['status' => 'active']);
    User::factory()->create(['status' => 'suspended']);
    Passport::actingAs($admin);
    $this->getJson('/api/admin/overview')->assertOk()
        ->assertJsonPath('data.users_count', 4)
        ->assertJsonPath('data.pending_sellers_count', 1)
        ->assertJsonPath('data.active_sellers_count', 1)
        ->assertJsonPath('data.suspended_users_count', 1)
        ->assertJsonPath('data.user.role', $role)
        ->assertJsonMissingPath('data.user.password');
    $this->getJson('/api/admin/users')->assertOk()->assertJsonCount(4, 'data')->assertJsonMissingPath('data.0.password');
    $this->getJson('/api/admin/seller-profiles')->assertOk()->assertJsonCount(2, 'data')->assertJsonStructure(['data' => [['user' => ['id', 'name', 'email', 'status']]]]);
})->with(['admin', 'super-admin']);

it('denies guests ordinary users and suspended admins access to admin directories', function (string $path) {
    $this->getJson($path)->assertUnauthorized();
    Passport::actingAs(User::factory()->create());
    $this->getJson($path)->assertForbidden();
    Passport::actingAs(User::factory()->create(['role' => 'admin', 'status' => 'suspended']));
    $this->getJson($path)->assertForbidden();
})->with(['/api/admin/overview', '/api/admin/users', '/api/admin/seller-profiles']);

it('filters and paginates users without exposing private credentials', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $target = User::factory()->create(['name' => 'Mya Learning', 'email' => 'mya@example.test', 'status' => 'suspended']);
    User::factory()->count(22)->create();
    Passport::actingAs($admin);
    $this->getJson('/api/admin/users?q=MYA&status=suspended&role=user')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $target->id)
        ->assertJsonMissingPath('data.0.remember_token');
    $this->getJson('/api/admin/users?page=1')->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('meta.total', 24);
    $this->getJson('/api/admin/users?page=2')->assertOk()->assertJsonCount(4, 'data');
    $this->getJson('/api/admin/users?q=%25')->assertOk()->assertJsonCount(0, 'data');
});

it('filters seller requests by applicant and status with oldest requests first', function () {
    Passport::actingAs(User::factory()->create(['role' => 'admin']));
    $owner = User::factory()->create(['name' => 'Aye Applicant']);
    $first = SellerProfile::factory()->for($owner)->create(['status' => 'pending']);
    SellerProfile::factory()->create(['status' => 'pending']);
    SellerProfile::factory()->create(['status' => 'active']);
    $this->getJson('/api/admin/seller-profiles?status=pending')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $first->id);
    $this->getJson('/api/admin/seller-profiles?q=aye&status=pending')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.user.id', $owner->id);
});

it('rejects invalid directory filters', function (string $path) {
    Passport::actingAs(User::factory()->create(['role' => 'super-admin']));
    $this->getJson($path)->assertUnprocessable();
})->with(['/api/admin/users?role=owner', '/api/admin/users?status=unknown', '/api/admin/users?page=0', '/api/admin/seller-profiles?status=approved']);
