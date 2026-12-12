<?php

namespace Tests\Feature\Database;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\StaffService;
use Database\Seeders\StaffSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Demo data (WorkspaceSeeder) is only written in the local and testing
 * environments, whatever the command (db:seed, --class, --force,
 * migrate --seed), and the first admin from ADMIN_* is validated and
 * must change their password. Everything runs on the tests' in-memory
 * database.
 */
class SeedersEnvironmentTest extends TestCase
{
    use RefreshDatabase;

    private function useEnvironment(string $environment): void
    {
        $this->app['env'] = $environment;
    }

    private function configureAdmin(string $email = 'admin@example.com', ?string $password = null): void
    {
        config(['auth.initial_admin' => [
            'name' => 'Admin',
            'email' => $email,
            'password' => $password ?? str_repeat('p', StaffService::MIN_PASSWORD_LENGTH),
        ]]);
    }

    private function assertNoDemoData(): void
    {
        $this->assertSame(0, Plan::count());
        $this->assertSame(0, Member::withTrashed()->count());
        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, Payment::count());
    }

    public function test_database_seeder_in_production_creates_only_the_admin(): void
    {
        $this->useEnvironment('production');
        $this->configureAdmin();

        $this->artisan('db:seed', ['--force' => true])
            ->expectsOutputToContain('Demo data (WorkspaceSeeder) skipped')
            ->assertSuccessful();

        $this->assertTrue(User::sole()->isAdmin());
        $this->assertNoDemoData();
    }

    public function test_workspace_seeder_run_directly_in_production_fails_and_writes_nothing(): void
    {
        $this->useEnvironment('production');

        try {
            $this->artisan('db:seed', ['--class' => WorkspaceSeeder::class, '--force' => true])->run();
            $this->fail('WorkspaceSeeder should refuse to run in production.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('WorkspaceSeeder refused in the "production" environment', $e->getMessage());
            $this->assertStringContainsString('Nothing was written', $e->getMessage());
        }

        $this->assertNoDemoData();
        $this->assertSame(0, User::count());
    }

    public function test_existing_plans_are_not_changed_by_db_seed_in_production(): void
    {
        $this->useEnvironment('production');
        $plan = Plan::factory()->create([
            'name' => 'Real monthly plan',
            'duration_days' => 30,
            'price' => 120,
            'max_freeze_days' => 3,
            'is_active' => false,
        ]);
        $before = $plan->fresh()->getAttributes();

        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

        $this->assertSame($before, $plan->fresh()->getAttributes());
        $this->assertSame(1, Plan::count());
    }

    public function test_migrate_with_seed_in_production_does_not_seed_demo_data(): void
    {
        // migrate --seed calls db:seed with --force, so Laravel's production
        // confirmation is skipped; the environment guard must still hold.
        // The tests' in-memory database is already migrated, so only the
        // seeding step does anything here.
        $this->useEnvironment('production');
        $this->configureAdmin();

        $this->artisan('migrate', ['--seed' => true, '--force' => true])->assertSuccessful();

        $this->assertTrue(User::sole()->isAdmin());
        $this->assertNoDemoData();
    }

    public function test_migrate_with_the_workspace_seeder_in_production_fails_and_writes_nothing(): void
    {
        $this->useEnvironment('production');

        try {
            $this->artisan('migrate', ['--seed' => true, '--seeder' => WorkspaceSeeder::class, '--force' => true])->run();
            $this->fail('WorkspaceSeeder should refuse to run in production.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('WorkspaceSeeder refused', $e->getMessage());
        }

        $this->assertNoDemoData();
    }

    public static function nonDemoEnvironments(): array
    {
        return ['staging' => ['staging'], 'production' => ['production'], 'other' => ['demo']];
    }

    #[DataProvider('nonDemoEnvironments')]
    public function test_no_demo_data_outside_local_and_testing(string $environment): void
    {
        $this->useEnvironment($environment);

        $this->artisan('db:seed', ['--force' => true])
            ->expectsOutputToContain('Demo data (WorkspaceSeeder) skipped')
            ->assertSuccessful();

        $this->assertNoDemoData();
    }

    public function test_local_still_seeds_the_demo_data(): void
    {
        $this->useEnvironment('local');

        $this->artisan('db:seed')->assertSuccessful();

        $this->assertSame(3, Plan::count());
        $this->assertSame(3, Member::count());
        $this->assertSame(2, Subscription::count());
        $this->assertSame(['paid', 'unpaid'], Payment::orderBy('id')->pluck('status')->all());
        $this->assertTrue(Member::where('name', 'أحمد محمود')->exists());
    }

    public function test_staff_seeder_refuses_an_invalid_email(): void
    {
        $this->configureAdmin(email: 'not-an-email');

        $this->artisan('db:seed', ['--class' => StaffSeeder::class])
            ->expectsOutputToContain('ADMIN_EMAIL is not a valid email address.')
            ->expectsOutputToContain('No admin created.');

        $this->assertSame(0, User::count());
    }

    public function test_staff_seeder_refuses_a_password_below_the_minimum(): void
    {
        $this->configureAdmin(password: str_repeat('p', StaffService::MIN_PASSWORD_LENGTH - 1));

        $this->artisan('db:seed', ['--class' => StaffSeeder::class])
            ->expectsOutputToContain('ADMIN_PASSWORD must be at least '.StaffService::MIN_PASSWORD_LENGTH.' characters.')
            ->expectsOutputToContain('No admin created.');

        $this->assertSame(0, User::count());
    }

    public function test_staff_seeder_accepts_the_minimum_length_and_forces_a_password_change(): void
    {
        $password = str_repeat('p', StaffService::MIN_PASSWORD_LENGTH);
        $this->configureAdmin(password: $password);

        $this->artisan('db:seed', ['--class' => StaffSeeder::class])->assertSuccessful();
        $this->artisan('db:seed', ['--class' => StaffSeeder::class])->assertSuccessful(); // re-runnable

        $admin = User::sole();
        $this->assertTrue($admin->isAdmin());
        $this->assertTrue($admin->isActive());
        $this->assertTrue($admin->must_change_password);
        $this->assertTrue(Hash::check($password, $admin->password));
    }

    public function test_staff_seeder_still_creates_nothing_without_admin_settings(): void
    {
        config(['auth.initial_admin' => ['name' => null, 'email' => null, 'password' => null]]);

        $this->artisan('db:seed', ['--class' => StaffSeeder::class])
            ->expectsOutputToContain('ADMIN_EMAIL/ADMIN_PASSWORD not set')
            ->assertSuccessful();

        $this->assertSame(0, User::count());
    }
}
