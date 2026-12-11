<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where a refund's money came from, and how it was given back:
 *
 *   refunds + refunded_from_user_id (users, RESTRICT): the staff member whose
 *             cash drawer the money left. refunded_by stays the user who
 *             recorded the refund; the two can differ (an admin refunds
 *             from a cashier's drawer).
 *           + refund_method (cash | card | transfer): how the money was
 *             actually returned, which can differ from the payment's method.
 *
 * Additive only. Refunds recorded before this migration keep NULL in both
 * columns: they are never edited (the Refund model refuses updates). The
 * daily cash closing reads a NULL source as refunded_by and a NULL method as
 * the original payment's method. New refunds must set both
 * (RefundService::refund). The financial reports are unchanged: they keep
 * attributing refunds to the original payment's method.
 *
 * SQLite: columns are added with ALTER TABLE ADD COLUMN, never with Laravel's
 * table rebuild (which drops CHECK constraints and the delete trigger).
 * SQLite can't DROP a column used by a foreign key, so down() rebuilds the
 * table from its own CREATE TABLE text with exactly the added text removed,
 * like migration 000011.
 *
 * down() refuses (and changes nothing) once any refund records a source or a
 * method, since rolling back would erase that record (except in the
 * `testing` environment, whose throwaway databases are rolled back after
 * each test).
 */
return new class extends Migration
{
    /** SQLite ignores PRAGMA foreign_keys inside a transaction. */
    public $withinTransaction = false;

    /** Column definitions added on SQLite, in this exact text (down() removes it again). */
    private const SQLITE_COLUMNS = [
        'refunds' => [
            '"refunded_from_user_id" integer references "users"("id") on delete restrict',
            '"refund_method" varchar check ("refund_method" in (\'cash\', \'card\', \'transfer\'))',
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
            Schema::table('refunds', function (Blueprint $table) {
                $table->foreignId('refunded_from_user_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->enum('refund_method', ['cash', 'card', 'transfer'])->nullable();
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
            Schema::table('refunds', function (Blueprint $table) {
                $table->dropForeign(['refunded_from_user_id']);
                $table->dropColumn(['refunded_from_user_id', 'refund_method']);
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

        if (DB::table('refunds')->where(fn ($q) => $q->whereNotNull('refunded_from_user_id')->orWhereNotNull('refund_method'))->exists()) {
            throw new RuntimeException('Rollback refused, nothing was changed: refunds already record their cash drawer or method, and rolling back would erase that record.');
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
