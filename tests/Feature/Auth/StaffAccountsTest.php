<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\StaffSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StaffAccountsTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_create_command_creates_an_account_with_a_hashed_password(): void
    {
        $this->artisan('staff:create', ['email' => 'boss@example.com', '--role' => 'admin', '--name' => 'المدير'])
            ->expectsQuestion('Password (min 10 characters)', 'secret-pass-1')
            ->expectsQuestion('Confirm password', 'secret-pass-1')
            ->assertSuccessful();

        $user = User::where('email', 'boss@example.com')->sole();
        $this->assertTrue($user->isAdmin());
        $this->assertNotSame('secret-pass-1', $user->password);
        $this->assertTrue(Hash::check('secret-pass-1', $user->password));
    }

    public function test_staff_create_command_rejects_bad_input(): void
    {
        $this->artisan('staff:create', ['email' => 'x@example.com', '--role' => 'owner'])
            ->expectsQuestion('Password (min 10 characters)', 'short')
            ->expectsQuestion('Confirm password', 'different')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_role_defaults_to_cashier_and_is_not_mass_assignable(): void
    {
        $user = User::create(['name' => 'x', 'email' => 'x@example.com', 'password' => 'password', 'role' => 'admin']);

        $this->assertSame('cashier', $user->fresh()->role);
    }

    public function test_seeder_creates_admin_only_when_configured(): void
    {
        $this->seed(StaffSeeder::class);
        $this->assertDatabaseCount('users', 0);

        config(['auth.initial_admin' => ['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'configured-pass']]);
        $this->seed(StaffSeeder::class);
        $this->seed(StaffSeeder::class); // re-runnable

        $admin = User::sole();
        $this->assertTrue($admin->isAdmin());
        $this->assertTrue(Hash::check('configured-pass', $admin->password));
    }
}
