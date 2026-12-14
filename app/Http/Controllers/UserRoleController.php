<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserRoleController extends Controller
{
    public function update(Request $request, string $userId): UserResource
    {
        Gate::authorize('manage-user-roles');

        $validated = $request->validate(['role' => ['required', Rule::enum(UserRole::class)]]);
        $role = UserRole::from($validated['role']);
        $targetId = filter_var($userId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($targetId === false, 404);

        $actorId = $request->user()->getAuthIdentifier();

        if ($actorId === $targetId && $role !== UserRole::SuperAdmin) {
            throw ValidationException::withMessages(['role' => 'Super-admins cannot remove their own super-admin role.']);
        }

        $user = DB::transaction(function () use ($actorId, $targetId, $role): User {
            $users = User::whereKey([$actorId, $targetId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            Gate::forUser($users->get($actorId))->authorize('manage-user-roles');

            $target = $users->get($targetId);
            abort_if($target === null, 404);

            $target->role = $role;
            $target->save();

            return $target;
        });

        return UserResource::make($user);
    }
}
