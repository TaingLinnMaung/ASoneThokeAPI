<?php

namespace App\Providers;

use App\Enums\UserRole;
use App\Models\User;
use Carbon\CarbonInterval;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Passport::personalAccessTokensExpireIn(CarbonInterval::day());

        RateLimiter::for('asset-uploads', fn (Request $request) => Limit::perMinute(10)->by((string) $request->user()->id));
        RateLimiter::for('asset-operations', fn (Request $request) => Limit::perMinute(60)->by((string) $request->user()->id));

        RateLimiter::for('api-login', function (Request $request): array {
            $email = $request->input('email');
            $email = is_string($email) ? Str::lower(trim($email)) : '';
            $ip = $request->ip();

            return [
                Limit::perMinute(60)->by('ip:'.$ip),
                Limit::perMinute(5)->by('credentials:'.hash('sha256', $email.'|'.$ip)),
            ];
        });

        Gate::define('moderate-marketplace', fn (User $user): bool => $user->isActive() && in_array($user->role, [UserRole::Admin, UserRole::SuperAdmin], true));
        Gate::define('manage-user-roles', fn (User $user): bool => $user->isActive() && $user->role === UserRole::SuperAdmin);
    }
}
