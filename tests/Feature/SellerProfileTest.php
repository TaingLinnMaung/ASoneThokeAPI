<?php

use App\Enums\SellerStatus;
use App\Enums\UserRole;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('defaults to pending and links one seller profile to a regular user', function () {
    $profile = SellerProfile::factory()->create()->refresh();

    expect($profile->status)->toBe(SellerStatus::Pending)
        ->and($profile->user->role)->toBe(UserRole::User)
        ->and($profile->user->sellerProfile->is($profile))->toBeTrue();

    expect(fn () => DB::transaction(fn () => $profile->user->delete()))->toThrow(QueryException::class);

    $this->assertModelExists($profile);
});

it('rejects a second profile for the same user', function () {
    $profile = SellerProfile::factory()->create();

    expect(fn () => DB::transaction(fn () => SellerProfile::factory()->for($profile->user)->create()))
        ->toThrow(QueryException::class);
});

it('rejects an orphaned seller profile', function () {
    expect(fn () => DB::transaction(fn () => SellerProfile::factory()->create(['user_id' => 99999])))
        ->toThrow(QueryException::class);
});

it('rejects role and seller status values outside the allowed lists', function () {
    $profile = SellerProfile::factory()->create();

    expect(fn () => DB::transaction(fn () => DB::table('seller_profile')->where('id', $profile->id)->update(['status' => 'unknown'])))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('users')->where('id', $profile->user_id)->update(['role' => 'owner'])))
        ->toThrow(QueryException::class);
});

describe('seller profile API', function () {
    beforeEach(function () {
        configurePassportTestClient();
    });

    it('registers a pending seller profile for the authenticated account', function () {
        $user = User::factory()->create();
        $token = $user->createToken('Seller API test');
        $details = ['shop_name' => 'River Market', 'description' => 'Handmade goods'];

        $response = $this->postJson('/api/seller/register', $details, [
            'Authorization' => 'Bearer '.$token->accessToken,
        ])->assertCreated();

        $profile = $user->sellerProfile()->sole();
        $response->assertExactJson(['data' => [
            'id' => $profile->id,
            ...$details,
            'status' => 'pending',
        ]]);
        $this->assertDatabaseHas('seller_profile', [
            'user_id' => $user->id,
            ...$details,
            'status' => 'pending',
        ]);
        expect($user->refresh()->role)->toBe(UserRole::User);
    });

    it('returns 409 and preserves the original profile on a second registration', function (SellerStatus $status) {
        $profile = SellerProfile::factory()->create(['status' => $status]);
        $token = $profile->user->createToken('Seller API test');

        $this->postJson('/api/seller/register', [
            'shop_name' => 'Replacement Shop',
            'description' => 'Replacement description',
        ], ['Authorization' => 'Bearer '.$token->accessToken])->assertConflict()
            ->assertJsonPath('message', 'A seller profile already exists for this account.');

        $this->assertDatabaseCount('seller_profile', 1);
        $this->assertDatabaseHas('seller_profile', [
            'id' => $profile->id,
            'user_id' => $profile->user_id,
            'shop_name' => $profile->shop_name,
            'description' => $profile->description,
            'status' => $status->value,
        ]);
    })->with(SellerStatus::cases());

    it('allows two accounts to register independently with the same shop name', function () {
        $firstUser = User::factory()->create();
        $secondUser = User::factory()->create();
        $firstToken = $firstUser->createToken('Seller API test');
        $secondToken = $secondUser->createToken('Seller API test');
        $details = ['shop_name' => 'River Market', 'description' => 'Handmade goods'];

        $this->postJson('/api/seller/register', $details, [
            'Authorization' => 'Bearer '.$firstToken->accessToken,
        ])->assertCreated();

        Auth::forgetGuards();
        $this->postJson('/api/seller/register', $details, [
            'Authorization' => 'Bearer '.$secondToken->accessToken,
        ])->assertCreated();

        $this->assertDatabaseHas('seller_profile', ['user_id' => $firstUser->id, ...$details]);
        $this->assertDatabaseHas('seller_profile', ['user_id' => $secondUser->id, ...$details]);
    });

    it('returns 422 for invalid registration details', function (array $details, array $errors) {
        $token = User::factory()->create()->createToken('Seller API test');

        $this->postJson('/api/seller/register', $details, [
            'Authorization' => 'Bearer '.$token->accessToken,
        ])->assertUnprocessable()->assertJsonValidationErrors($errors);

        $this->assertDatabaseCount('seller_profile', 0);
    })->with([
        'missing fields' => [[], ['shop_name', 'description']],
        'invalid types' => [['shop_name' => 123, 'description' => ['text']], ['shop_name', 'description']],
        'shop name too long' => [['shop_name' => str_repeat('a', 256), 'description' => 'Handmade goods'], ['shop_name']],
        'blank description' => [['shop_name' => 'River Market', 'description' => '   '], ['description']],
    ]);

    it('returns 422 when registration supplies owner, status, or role', function () {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $token = $user->createToken('Seller API test');

        $this->postJson('/api/seller/register', [
            'shop_name' => 'River Market',
            'description' => 'Handmade goods',
            'user_id' => $otherUser->id,
            'status' => 'active',
            'role' => 'admin',
        ], ['Authorization' => 'Bearer '.$token->accessToken])->assertUnprocessable()
            ->assertJsonValidationErrors(['user_id', 'status', 'role']);

        $this->assertDatabaseCount('seller_profile', 0);
        expect($user->refresh()->role)->toBe(UserRole::User);
    });

    it('returns 401 on both endpoints without a valid Passport token', function (array $headers) {
        $this->postJson('/api/seller/register', [], $headers)->assertUnauthorized();
        $this->getJson('/api/seller/profile', $headers)->assertUnauthorized();
    })->with([
        'missing token' => [[]],
        'invalid token' => [['Authorization' => 'Bearer invalid-token']],
    ]);

    it('returns the authenticated account profile with its current status', function () {
        SellerProfile::factory()->create();
        $profile = SellerProfile::factory()->create(['status' => SellerStatus::Active]);
        $token = $profile->user->createToken('Seller API test');

        $this->getJson('/api/seller/profile', [
            'Authorization' => 'Bearer '.$token->accessToken,
        ])->assertOk()->assertExactJson(['data' => [
            'id' => $profile->id,
            'shop_name' => $profile->shop_name,
            'description' => $profile->description,
            'status' => 'active',
        ]]);
    });

    it('returns 404 when only another account has a seller profile', function () {
        SellerProfile::factory()->create();
        $token = User::factory()->create()->createToken('Seller API test');

        $this->getJson('/api/seller/profile', [
            'Authorization' => 'Bearer '.$token->accessToken,
        ])->assertNotFound();
    });
});
