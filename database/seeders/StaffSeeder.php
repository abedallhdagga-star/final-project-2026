<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\StaffService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Validator;

/**
 * Creates the first admin from ADMIN_EMAIL / ADMIN_PASSWORD in .env.
 * Nothing is created when they are not set, so no default password ever
 * ships with the app, or when they are invalid (the same email and
 * minimum length rules as staff:create). The password was kept in a plain
 * file, so the admin must choose a new one at first sign-in; remove
 * ADMIN_PASSWORD from .env once the account exists. Recommended for
 * production instead: php artisan staff:create <email> --role=admin.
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

        $validator = Validator::make(
            ['email' => $email, 'password' => $password],
            [
                'email' => ['required', 'email', 'max:255'],
                'password' => ['required', 'string', 'min:'.StaffService::MIN_PASSWORD_LENGTH],
            ],
            [
                'email.*' => 'ADMIN_EMAIL is not a valid email address.',
                'password.*' => 'ADMIN_PASSWORD must be at least '.StaffService::MIN_PASSWORD_LENGTH.' characters.',
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->command?->error($error);
            }
            $this->command?->error('No admin created.');

            return;
        }

        $user = new User([
            'name' => config('auth.initial_admin.name') ?: $email,
            'email' => $email,
            'password' => $password,
        ]);
        $user->role = User::ROLE_ADMIN;
        $user->must_change_password = true;
        $user->save();
    }
}
