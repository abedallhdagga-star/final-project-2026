<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class CreateStaffUser extends Command
{
    protected $signature = 'staff:create
                            {email : Login email}
                            {--name= : Display name (defaults to the email)}
                            {--role=cashier : admin or cashier}';

    protected $description = 'Create a staff account (admin or cashier). The password is asked interactively.';

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $role = (string) $this->option('role');
        $name = (string) ($this->option('name') ?: $email);

        $password = (string) $this->secret('Password (min 8 characters)');
        $confirmation = (string) $this->secret('Confirm password');

        $validator = Validator::make(
            compact('email', 'role', 'name', 'password') + ['password_confirmation' => $confirmation],
            [
                'email' => ['required', 'email', 'max:255', 'unique:users,email'],
                'name' => ['required', 'string', 'max:255'],
                'role' => ['required', 'in:'.implode(',', User::ROLES)],
                'password' => ['required', 'string', 'min:8', 'confirmed'],
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
        $user->role = $role;
        $user->save();

        $this->info("Created {$role} account for {$email}.");

        return self::SUCCESS;
    }
}
