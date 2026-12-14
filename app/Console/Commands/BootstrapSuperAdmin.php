<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Command;

class BootstrapSuperAdmin extends Command
{
    protected $signature = 'users:bootstrap-super-admin {userId : The existing user ID}';

    protected $description = 'Grant super-admin access to an existing user for bootstrap or recovery';

    public function handle(): int
    {
        $userId = filter_var($this->argument('userId'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $user = $userId === false ? null : User::find($userId);

        if ($user === null) {
            $this->error('User not found.');

            return self::FAILURE;
        }

        $user->role = UserRole::SuperAdmin;
        $user->save();

        $this->info("User {$user->id} now has the super-admin role.");

        return self::SUCCESS;
    }
}
