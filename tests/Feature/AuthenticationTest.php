<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('registers a regular account with a hashed password', function () {
    $response = $this->postJson('/api/auth/register', [
        'name' => 'New User',
        'email' => 'new@example.com',
        'password' => 'example-password',
        'password_confirmation' => 'example-password',
    ])->assertCreated();

    $user = User::where('email', 'new@example.com')->firstOrFail();
    $response->assertExactJson(['data' => [
        'id' => $user->id,
        'name' => 'New User',
        'email' => 'new@example.com',
        'role' => 'user',
    ]]);
    expect(Hash::check('example-password', $user->password))->toBeTrue();
});

it('rejects a registration role and a duplicate email', function () {
    $user = User::factory()->create();

    $this->postJson('/api/auth/register', [
        'name' => 'New User',
        'email' => $user->email,
        'password' => 'example-password',
        'password_confirmation' => 'example-password',
        'role' => 'super-admin',
    ])->assertUnprocessable()->assertJsonValidationErrors(['email', 'role']);

    $this->assertDatabaseCount('users', 1);
});

it('returns the same error for unknown accounts and wrong passwords', function () {
    $user = User::factory()->create();

    foreach ([$user->email, 'unknown@example.com'] as $email) {
        $this->postJson('/api/auth/login', ['email' => $email, 'password' => 'incorrect'])
            ->assertUnauthorized()->assertExactJson(['message' => 'Invalid credentials.']);
    }
});

it('throttles repeated login attempts', function () {
    $credentials = ['email' => 'unknown@example.com', 'password' => 'incorrect'];

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->postJson('/api/auth/login', $credentials)->assertUnauthorized();
    }

    $this->postJson('/api/auth/login', $credentials)->assertTooManyRequests();
});

it('requires a token to view the current account or log out', function () {
    configurePassportTestClient();

    $this->getJson('/api/auth/me')->assertUnauthorized();
    $this->postJson('/api/auth/logout')->assertUnauthorized();
});

it('issues a Passport token and revokes it and its linked refresh token on logout', function () {
    configurePassportTestClient();
    $user = User::factory()->create();
    $credentials = ['email' => $user->email, 'password' => 'password'];

    $firstToken = $this->postJson('/api/auth/login', $credentials)->assertOk()
        ->assertJson(['token_type' => 'Bearer', 'expires_in' => 86400])
        ->json('access_token');
    $refreshToken = $user->tokens()->sole()->refreshToken()->create([
        'id' => Str::random(80),
        'revoked' => false,
    ]);
    $secondToken = $this->postJson('/api/auth/login', $credentials)->assertOk()->json('access_token');

    $this->getJson('/api/auth/me', ['Authorization' => 'Bearer '.$firstToken])
        ->assertOk()->assertJsonPath('data.email', $user->email);

    Auth::forgetGuards();
    $this->postJson('/api/auth/logout', [], ['Authorization' => 'Bearer '.$firstToken])->assertNoContent();
    expect($refreshToken->refresh()->revoked)->toBeTrue();

    Auth::forgetGuards();
    $this->getJson('/api/auth/me', ['Authorization' => 'Bearer '.$firstToken])->assertUnauthorized();

    Auth::forgetGuards();
    $this->getJson('/api/auth/me', ['Authorization' => 'Bearer '.$secondToken])->assertOk();
});
