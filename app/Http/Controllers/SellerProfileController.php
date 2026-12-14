<?php

namespace App\Http\Controllers;

use App\Http\Requests\RegisterSellerRequest;
use App\Http\Resources\SellerProfileResource;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class SellerProfileController extends Controller
{
    public function register(RegisterSellerRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $profile = DB::transaction(fn () => $user->sellerProfile()->create($request->validated()));
        } catch (UniqueConstraintViolationException) {
            abort(Response::HTTP_CONFLICT, 'A seller profile already exists for this account.');
        }

        return SellerProfileResource::make($profile->refresh())->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(Request $request): SellerProfileResource
    {
        /** @var User $user */
        $user = $request->user();

        return SellerProfileResource::make($user->sellerProfile()->firstOrFail());
    }
}
