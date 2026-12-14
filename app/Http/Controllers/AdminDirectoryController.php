<?php

namespace App\Http\Controllers;

use App\Enums\AccountStatus;
use App\Enums\SellerStatus;
use App\Enums\UserRole;
use App\Http\Resources\AdminSellerResource;
use App\Http\Resources\AdminUserResource;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class AdminDirectoryController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        Gate::authorize('moderate-marketplace');

        return response()->json(['data' => [
            'user' => AdminUserResource::make($request->user()),
            'users_count' => User::count(),
            'pending_sellers_count' => SellerProfile::where('status', SellerStatus::Pending)->count(),
            'active_sellers_count' => SellerProfile::where('status', SellerStatus::Active)->count(),
            'suspended_users_count' => User::where('status', AccountStatus::Suspended)->count(),
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function users(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('moderate-marketplace');
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::enum(UserRole::class)],
            'status' => ['nullable', Rule::enum(AccountStatus::class)],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);
        $users = User::query();
        if (! empty($filters['q'])) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($filters['q'])).'%';
            $users->where(fn (Builder $query) => $query->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$pattern]));
        }
        foreach (['role', 'status'] as $field) {
            if (! empty($filters[$field])) {
                $users->where($field, $filters[$field]);
            }
        }

        return AdminUserResource::collection($users->latest('id')->paginate(20)->withQueryString());
    }

    public function sellers(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('moderate-marketplace');
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(SellerStatus::class)],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);
        $sellers = SellerProfile::with('user');
        if (! empty($filters['q'])) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($filters['q'])).'%';
            $sellers->where(fn (Builder $query) => $query->whereRaw("LOWER(shop_name) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('user', fn (Builder $owner) => $owner->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$pattern])));
        }
        if (! empty($filters['status'])) {
            $sellers->where('status', $filters['status']);
        }

        return AdminSellerResource::collection($sellers->orderBy('id')->paginate(20)->withQueryString());
    }
}
