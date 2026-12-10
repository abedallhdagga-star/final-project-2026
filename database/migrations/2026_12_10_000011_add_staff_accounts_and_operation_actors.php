<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staff account management and who performed each financial operation.
 *
 *   users          + is_active (default true), must_change_password (default false),
 *                    deactivated_at, deactivated_by (users, RESTRICT)
 *   subscriptions  + created_by (users, RESTRICT)
 *   payments       + created_by (users, RESTRICT): who issued the invoice
 *                  + paid_by (users, RESTRICT): who recorded its payment
 *
 * Additive only: every existing account stays active and is not asked to
 * change its password (the column defaults), and existing subscriptions
 * and payments keep NULL in the new columns, because who performed them
 * was never recorded and is not guessed. No existing column, CHECK
 * constraint, foreign key, index or trigger changes.
 *
 * The foreign keys are ON DELETE RESTRICT, like cancelled_by and
 * refunded_by: a staff account named on a financial record can't be
 * deleted (accounts are deactivated instead, and are never deleted).
 *
 * SQLite: columns are added with ALTER TABLE ADD COLUMN (with REFERENCES
 * for the foreign keys), never with Laravel's table rebuild, which drops
 * CHECK constraints and triggers. SQLite can't DROP a column used by a
 * foreign key, so down() rebuilds the three tables from their own CREATE
 * TABLE text with exactly the added text removed, like migration 000008.
 *
 * down() refuses (and changes nothing) once any account was deactivated or
 * must change its password, or any operation has a recorded actor, since
 * rolling back would erase that record (except in the `testing`
 * environment, whose throwaway databases are rolled back after each test).
 */
return new class extends Migration
{
    /** SQLite ignores PRAGMA foreign_keys inside a transaction. */
    public $withinTransaction = false;

    /** Column definitions added on SQLite, in this exact text (down() removes it again). */
    private const SQLITE_COLUMNS = [
        'users' => [
            '"is_active" tinyint(1) not null default \'1\'',
            '"must_change_password" tinyint(1) not null default \'0\'',
            '"deactivated_at" datetime',
            '"deactivated_by" integer references "users"("id") on delete restrict',
        ],
        'subscriptions' => [
            '"created_by" integer references "users"("id") on delete restrict',
        ],
        'payments' => [
            '"created_by" integer references "users"("id") on delete restrict',
            '"paid_by" integer references "users"("id") on delete restrict',
        ],
    ];

    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->onSqliteWithoutForeignKeys(function () {
                foreach (self::SQLITE_COLUMNS as $table => $columns) {
                    foreach ($columns as $column) {
                        DB::statement("alter table \"{$table}\" add column {$column}");
                    }
                }
            });

            return;
        }

        $add = function () {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_active')->default(true);
                $table->boolean('must_change_password')->default(false);
                $table->timestamp('deactivated_at')->nullable();
                $table->foreignId('deactivated_by')->nullable()->constrained('users')->restrictOnDelete();
            });
            Schema::table('subscriptions', function (Blueprint $table) {
                $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            });
            Schema::table('payments', function (Blueprint $table) {
                $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->foreignId('paid_by')->nullable()->constrained('users')->restrictOnDelete();
            });
        };

        // PostgreSQL DDL is transactional: all or nothing. MySQL commits
        // each statement, so it runs as is.
        DB::connection()->getDriverName() === 'pgsql' ? DB::transaction($add) : $add();
    }

    public function down(): void
    {
        $this->ensureNothingRecorded();

        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->onSqliteWithoutForeignKeys(function () {
                foreach (self::SQLITE_COLUMNS as $table => $columns) {
                    $this->rebuildSqliteTable($table, [', '.implode(', ', $columns) => '']);
                }
            });

            return;
        }

        $drop = function () {
            Schema::table('payments', function (Blueprint $table) {
                $table->dropForeign(['created_by']);
                $table->dropForeign(['paid_by']);
                $table->dropColumn(['created_by', 'paid_by']);
            });
            Schema::table('subscriptions', function (Blueprint $table) {
                $table->dropForeign(['created_by']);
                $table->dropColumn('created_by');
            });
            Schema::table('users', function (Blueprint $table) {
                $table->dropForeign(['deactivated_by']);
                $table->dropColumn(['is_active', 'must_change_password', 'deactivated_at', 'deactivated_by']);
            });
        };

        DB::connection()->getDriverName() === 'pgsql' ? DB::transaction($drop) : $drop();
    }

    private function ensureNothingRecorded(): void
    {
        // The test suite rolls back throwaway databases after each test.
        if (app()->environment('testing')) {
            return;
        }

        $used = DB::table('users')->where(fn ($q) => $q->where('is_active', false)->orWhere('must_change_password', true)
            ->orWhereNotNull('deactivated_at')->orWhereNotNull('deactivated_by'))->exists()
            || DB::table('subscriptions')->whereNotNull('created_by')->exists()
            || DB::table('payments')->where(fn ($q) => $q->whereNotNull('created_by')->orWhereNotNull('paid_by'))->exists();

        if ($used) {
            throw new RuntimeException('Rollback refused, nothing was changed: staff accounts were deactivated or operations already record who performed them, and rolling back would erase that record.');
        }
    }

    private function onSqliteWithoutForeignKeys(callable $callback): void
    {
        Schema::withoutForeignKeyConstraints(function () use ($callback) {
            if ((int) DB::scalar('PRAGMA foreign_keys') !== 0) {
                throw new RuntimeException('Could not switch off SQLite foreign keys; nothing was changed.');
            }

            DB::transaction(function () use ($callback) {
                $callback();

                if (DB::select('PRAGMA foreign_key_check') !== []) {
                    throw new RuntimeException('Foreign key check failed; nothing was changed.');
                }
            });
        });
    }

    /**
     * Rebuild a SQLite table from its own CREATE TABLE text with exact
     * replacements (each must match exactly once), copying the columns the
     * new table keeps and restoring indexes, triggers and the sequence.
     *
     * @param  array<string, string>  $replacements
     */
    private function rebuildSqliteTable(string $table, array $replacements): void
    {
        $createSql = DB::scalar("select sql from sqlite_master where type = 'table' and name = ?", [$table]);

        foreach ($replacements as $search => $replace) {
            if (substr_count($createSql, $search) !== 1) {
                throw new RuntimeException("Unexpected definition of {$table}: '{$search}' not found exactly once; nothing was changed.");
            }
            $createSql = str_replace($search, $replace, $createSql);
        }

        $temp = '__new_'.$table;
        $createSql = preg_replace('/^CREATE TABLE "'.preg_quote($table, '/').'"/i', 'CREATE TABLE "'.$temp.'"', $createSql, 1, $renamed);
        if ($renamed !== 1) {
            throw new RuntimeException("Unexpected CREATE TABLE statement for {$table}; nothing was changed.");
        }

        $dependents = DB::table('sqlite_master')
            ->whereIn('type', ['index', 'trigger'])->where('tbl_name', $table)->whereNotNull('sql')
            ->orderByRaw("type = 'trigger'")->orderBy('name')
            ->pluck('sql')->all();
        $sequence = DB::table('sqlite_sequence')->where('name', $table)->value('seq');
        $rowCount = DB::table($table)->count();

        DB::statement($createSql);

        $columns = collect(DB::select("select name from pragma_table_info('{$temp}')"))->pluck('name')
            ->map(fn (string $name) => '"'.$name.'"')->implode(', ');
        DB::statement("insert into \"{$temp}\" ({$columns}) select {$columns} from \"{$table}\"");
        DB::statement("drop table \"{$table}\"");
        DB::statement("alter table \"{$temp}\" rename to \"{$table}\"");

        foreach ($dependents as $dependentSql) {
            DB::unprepared($dependentSql);
        }

        if ($sequence !== null) {
            DB::table('sqlite_sequence')->where('name', $table)->update(['seq' => $sequence]);
        }

        if (DB::table($table)->count() !== $rowCount) {
            throw new RuntimeException("Row count of {$table} changed during rebuild; nothing was changed.");
        }
    }
};
