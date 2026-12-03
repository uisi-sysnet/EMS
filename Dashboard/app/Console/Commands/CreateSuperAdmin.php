<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/**
 * Creates (or resets the password of) a superAdmin account. Replaces the old
 * hardcoded superAdmin/admin/user logins; run once per gateway after upgrade:
 *
 *   php artisan user:superadmin superadmin
 */
class CreateSuperAdmin extends Command
{
    protected $signature = 'user:superadmin {username} {--email=}';

    protected $description = 'Create a superAdmin account, or reset its password if it exists.';

    public function handle(): int
    {
        $username = $this->argument('username');
        $password = $this->secret('Password (min 8 characters)');

        if (strlen((string) $password) < 8 || $password !== $this->secret('Confirm password')) {
            $this->error('Passwords must match and be at least 8 characters.');
            return self::FAILURE;
        }

        $user = User::firstOrNew(['username' => $username]);
        $user->fill([
            'name'              => $user->name ?: 'Super Admin',
            'first_name'        => $user->first_name ?: 'Super',
            'last_name'         => $user->last_name ?: 'Admin',
            'email'             => $user->email ?: ($this->option('email') ?: "{$username}@localhost"),
            'contact_number'    => $user->contact_number ?? '',
            'password'          => Hash::make($password),
            'role'              => 'superAdmin',
            'email_verified_at' => $user->email_verified_at ?? now(),
        ])->save();

        $this->info(($user->wasRecentlyCreated ? 'Created' : 'Updated') . " superAdmin '{$username}'.");
        return self::SUCCESS;
    }
}
