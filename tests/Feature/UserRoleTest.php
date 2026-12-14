<?php

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

beforeEach(function () {
    configurePassportTestClient();
});

it('lets an operator bootstrap an existing super-admin', function () {
    $user = User::factory()->create();

    $this->artisan('users:bootstrap-super-admin', ['userId' => 'unknown'])->assertFailed();
    $this->artisan('users:bootstrap-super-admin', ['userId' => $user->id])->assertSuccessful();

    expect($user->refresh()->role)->toBe(UserRole::SuperAdmin);
});

it('requires a Passport token for role changes', function () {
    $target = User::factory()->create();

    $this->patchJson("/api/users/{$target->id}/role", ['role' => 'admin'])->assertUnauthorized();
});

it('forbids regular users and admins from changing roles', function (UserRole $role) {
    $actor = User::factory()->create(['role' => $role]);
    $target = User::factory()->create();
    $token = $actor->createToken('Role API test');

    $this->patchJson("/api/users/{$target->id}/role", ['role' => 'super-admin'], [
        'Authorization' => 'Bearer '.$token->accessToken,
    ])->assertForbidden();

    expect($target->refresh()->role)->toBe(UserRole::User);
})->with([UserRole::User, UserRole::Admin]);

it('lets a super-admin assign any supported role to another account', function (UserRole $role) {
    $actor = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $target = User::factory()->create(['role' => UserRole::Admin]);
    $token = $actor->createToken('Role API test');

    $this->patchJson("/api/users/{$target->id}/role", ['role' => $role->value], [
        'Authorization' => 'Bearer '.$token->accessToken,
    ])->assertOk()->assertJsonPath('data.role', $role->value);

    expect($target->refresh()->role)->toBe($role);
})->with(UserRole::cases());

it('rejects invalid roles, self-demotion, and missing accounts', function () {
    $actor = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $token = $actor->createToken('Role API test');
    $headers = ['Authorization' => 'Bearer '.$token->accessToken];

    $this->patchJson("/api/users/{$actor->id}/role", ['role' => 'owner'], $headers)
        ->assertUnprocessable()->assertJsonValidationErrors('role');

    Auth::forgetGuards();
    $this->patchJson("/api/users/{$actor->id}/role", ['role' => 'user'], $headers)
        ->assertUnprocessable()->assertJsonValidationErrors('role');

    Auth::forgetGuards();
    $this->patchJson('/api/users/999999/role', ['role' => 'admin'], $headers)
        ->assertNotFound();

    expect($actor->refresh()->role)->toBe(UserRole::SuperAdmin);
});

it('checks the current user role when an existing token is used', function () {
    $actor = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $target = User::factory()->create();
    $token = $actor->createToken('Role API test');
    $actor->role = UserRole::Admin;
    $actor->save();

    $this->patchJson("/api/users/{$target->id}/role", ['role' => 'admin'], [
        'Authorization' => 'Bearer '.$token->accessToken,
    ])->assertForbidden();
});
