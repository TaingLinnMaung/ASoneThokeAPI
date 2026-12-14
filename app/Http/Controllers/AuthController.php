<?php

namespace App\Http\Controllers;

use App\Http\Requests\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;

class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        try {
            $user = DB::transaction(fn () => User::create($request->validated()));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => 'email'])]);
        }

        return UserResource::make($user->refresh())->response()->setStatusCode(201);
    }

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:72'],
        ]);

        $guard = Auth::guard('web');
        $password = $credentials['password'];

        if (strlen($password) > 72 || str_contains($password, "\0") || ! $guard->validate($credentials)) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        /** @var User $user */
        $user = $guard->getLastAttempted();
        abort_unless($user->isActive(), 403, 'Account is suspended.');
        $token = $user->createToken('First-party API');

        return response()->json([
            'access_token' => $token->accessToken,
            'token_type' => $token->tokenType,
            'expires_in' => $token->expiresIn,
        ])->header('Cache-Control', 'no-store');
    }

    public function me(Request $request): UserResource
    {
        return UserResource::make($request->user());
    }

    public function logout(Request $request): Response
    {
        $accessToken = $request->user()->currentAccessToken();
        abort_unless($accessToken instanceof AccessToken, 401);

        $tokens = Passport::token();
        $tokens->getConnection()->transaction(function () use ($tokens, $accessToken): void {
            $token = $tokens->newQuery()->find($accessToken->oauth_access_token_id);
            $token?->revoke();
            $token?->refreshToken?->revoke();
        });

        return response()->noContent();
    }
}
