<?php

namespace Tests\Feature\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * Migration 000018 (phase E-3) on a database with accounts: users.locale is
 * added as NULL for everyone, nothing else about the users table changes
 * (the role CHECK and is_active default stay), only ar/en are accepted, and
 * rollback is refused outside testing once a language was saved.
 */
class UserLocaleMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_12_000018_add_locale_to_users_table.php');
    }

    private function seedAccounts(): void
    {
        $now = '2026-12-01 09:00:00';
        DB::table('users')->insert([
            ['id' => 1, 'name' => 'مدير', 'email' => 'a@example.com', 'password' => 'hash-a', 'remember_token' => 'tok-a', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'كاشير', 'email' => 'c@example.com', 'password' => 'hash-c', 'remember_token' => null, 'role' => 'cashier', 'is_active' => false, 'must_change_password' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function accounts(): array
    {
        return DB::table('users')->orderBy('id')->get()
            ->map(fn ($row) => collect((array) $row)->except('locale')->all())->all();
    }

    private function assertRefused(callable $statement): void
    {
        $accepted = false;
        try {
            DB::transaction(function () use ($statement, &$accepted) {
                $statement();
                $accepted = true;
                throw new LogicException('rollback');
            });
        } catch (Throwable) {
        }

        $this->assertFalse($accepted, 'The database accepted the statement.');
    }

    public function test_existing_accounts_keep_their_data_and_get_no_language(): void
    {
        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn('users', 'locale'));
        $this->seedAccounts();
        $before = $this->accounts();

        $this->migration()->up();

        $this->assertTrue(Schema::hasColumn('users', 'locale'));
        $this->assertSame($before, $this->accounts());
        $this->assertSame([null, null], DB::table('users')->orderBy('id')->pluck('locale')->all());
    }

    public function test_only_ar_en_or_null_are_stored_and_the_role_check_stays(): void
    {
        $this->seedAccounts();

        DB::table('users')->where('id', 1)->update(['locale' => 'en']);
        DB::table('users')->where('id', 2)->update(['locale' => 'ar']);
        DB::table('users')->where('id', 2)->update(['locale' => null]);
        $this->assertSame(['en', null], DB::table('users')->orderBy('id')->pluck('locale')->all());

        foreach (['fr', 'EN', 'ar-SA', ''] as $value) {
            $this->assertRefused(fn () => DB::table('users')->where('id', 1)->update(['locale' => $value]));
        }
        $this->assertRefused(fn () => DB::table('users')->where('id', 1)->update(['role' => 'owner']));

        if (DB::getDriverName() === 'sqlite') {
            $sql = DB::table('sqlite_master')->where('name', 'users')->value('sql');
            $this->assertStringContainsString("'admin'", $sql);
            $this->assertStringContainsString('users_locale_check', $sql);
        }
    }

    public function test_rollback_and_again_up_in_testing(): void
    {
        $this->seedAccounts();
        DB::table('users')->where('id', 1)->update(['locale' => 'en']);
        $before = $this->accounts();

        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn('users', 'locale'));
        $this->assertSame($before, DB::table('users')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());

        $this->migration()->up();
        $this->assertSame($before, $this->accounts());
    }

    public function test_rollback_is_refused_outside_testing_once_a_language_was_saved(): void
    {
        $this->seedAccounts();
        DB::table('users')->where('id', 2)->update(['locale' => 'en']);
        $this->app['env'] = 'production';

        try {
            $this->migration()->down();
            $this->fail('down() should refuse.');
        } catch (RuntimeException) {
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertTrue(Schema::hasColumn('users', 'locale'));
        $this->assertSame('en', DB::table('users')->where('id', 2)->value('locale'));
    }
}
