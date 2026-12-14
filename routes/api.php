<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\SellerProfileController;
use App\Http\Controllers\UserRoleController;
use Illuminate\Support\Facades\Route;

Route::patch('users/{userId}/role', [UserRoleController::class, 'update'])
    ->whereNumber('userId')
    ->middleware('auth:api');

Route::prefix('seller')->middleware('auth:api')->group(function (): void {
    Route::post('register', [SellerProfileController::class, 'register']);
    Route::get('profile', [SellerProfileController::class, 'show']);
});

Route::prefix('auth')->group(function (): void {
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:10,1');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:api-login');

    Route::middleware('auth:api')->group(function (): void {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
    });
});
