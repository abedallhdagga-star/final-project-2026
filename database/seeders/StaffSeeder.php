<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Creates the first admin from ADMIN_EMAIL / ADMIN_PASSWORD in .env.
 * Nothing is created when they are not set, so no default password ever
 * ships with the app. More accounts: php artisan staff:create.
 */
class StaffSeeder extends Seeder
{
    public function run(): void
    {
        $email = config('auth.initial_admin.email');
        $password = config('auth.initial_admin.password');

        if (! $email || ! $password) {
            $this->command?->warn('ADMIN_EMAIL/ADMIN_PASSWORD not set: no admin created. Use "php artisan staff:create <email> --role=admin".');

            return;
        }

        if (User::where('email', $email)->exists()) {
            return;
        }

        $user = new User([
            'name' => config('auth.initial_admin.name') ?: $email,
            'email' => $email,
            'password' => $password,
        ]);
        $user->role = User::ROLE_ADMIN;
        $user->save();
    }
}
