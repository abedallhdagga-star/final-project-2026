<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cancellation of invoices and subscriptions, with an audit trail.
 *
 *   payments       + status value 'cancelled'
 *                  + cancelled_at, cancelled_by (users, RESTRICT), cancellation_reason
 *   subscriptions  + cancelled_at, cancelled_by (users, RESTRICT), cancellation_reason
 *                    (subscriptions already allow the status 'cancelled')
 *
 * Additive only: no existing row is changed, deleted or given a value.
 * Every existing column, CHECK constraint, foreign key, index and trigger
 * stays as it is.
 *
 * PostgreSQL / MySQL: columns are added in place; the payments status CHECK
 * (PostgreSQL) or ENUM (MySQL) gets the extra value 'cancelled'.
 *
 * SQLite: columns are added with ALTER TABLE ADD COLUMN (SQLite supports a
 * REFERENCES clause there). A CHECK constraint can't be altered, so the
 * payments table is rebuilt with SQLite's documented procedure, the same
 * way as migration 2026_12_10_000004: foreign keys off outside a
 * transaction, the original CREATE TABLE text with only the status list
 * changed, rows copied, indexes, triggers and the AUTOINCREMENT counter
 * restored, row count and PRAGMA foreign_key_check verified. Laravel's own
 * rebuild is not used because it drops CHECK constraints and triggers.
 *
 * down() refuses (and changes nothing) once any invoice or subscription
 * has been cancelled, because rolling back would erase that audit data or
 * leave invoices with a status the old schema doesn't allow (except in
 * the `testing` environment, whose throwaway databases are rolled back
 * after each test).
 */
return new class extends Migration
{
    /** SQLite ignores PRAGMA foreign_keys inside a transaction. */
    public $withinTransaction = false;

    private const TABLES = ['payments', 'subscriptions'];

    private const OLD_STATUSES = "'unpaid', 'paid', 'refunded'";

    private const NEW_STATUSES = "'unpaid', 'paid', 'refunded', 'cancelled'";

    /** Column definitions added on SQLite, in this exact text (down() removes it again). */
    private const SQLITE_COLUMNS = [
        '"cancelled_at" datetime',
        '"cancelled_by" integer references "users"("id") on delete restrict',
        '"cancellation_reason" varchar',
    ];

    public function up(): void
    {
        match (DB::connection()->getDriverName()) {
            'sqlite' => $this->upSqlite(),
            'pgsql' => DB::transaction(function () {
                $this->addColumns();
                $this->replacePgsqlStatusCheck(self::NEW_STATUSES);
            }),
            default => $this->upMysql(),
        };
    }

    public function down(): void
    {
        $this->ensureNothingCancelled();

        // Only reachable with cancelled invoices in the testing environment:
        // then the wider status list stays, so no row breaks the constraint.
        $narrow = ! DB::table('payments')->where('status', 'cancelled')->exists();

        match (DB::connection()->getDriverName()) {
            'sqlite' => $this->downSqlite($narrow),
            'pgsql' => DB::transaction(function () use ($narrow) {
                if ($narrow) {
                    $this->replacePgsqlStatusCheck(self::OLD_STATUSES);
                }
                $this->dropColumns();
            }),
            default => $this->downMysql($narrow),
        };
    }

    private function addColumns(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->timestamp('cancelled_at')->nullable();
                $blueprint->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
                $blueprint->string('cancellation_reason', 500)->nullable();
            });
        }
    }

    private function dropColumns(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropForeign(['cancelled_by']);
                $blueprint->dropColumn(['cancelled_at', 'cancelled_by', 'cancellation_reason']);
            });
        }
    }

    private function ensureNothingCancelled(): void
    {
        // The test suite rolls back throwaway databases after each test.
        if (app()->environment('testing')) {
            return;
        }

        $used = DB::table('payments')->where('status', 'cancelled')->exists();
        foreach (self::TABLES as $table) {
            $used = $used || DB::table($table)->where(fn ($q) => $q
                ->whereNotNull('cancelled_at')->orWhereNotNull('cancelled_by')->orWhereNotNull('cancellation_reason'))->exists();
        }

        if ($used) {
            throw new RuntimeException('Rollback refused, nothing was changed: invoices or subscriptions have already been cancelled, and rolling back would erase that record.');
        }
    }

    private function replacePgsqlStatusCheck(string $statuses): void
    {
        $names = collect(DB::select(
            "select conname from pg_constraint where conrelid = 'payments'::regclass and contype = 'c' and pg_get_constraintdef(oid) like '%status%'"
        ))->pluck('conname');

        if ($names->count() !== 1) {
            throw new RuntimeException('Expected exactly one status CHECK constraint on payments; nothing was changed.');
        }

        DB::statement("alter table payments drop constraint \"{$names->first()}\"");
        DB::statement("alter table payments add constraint payments_status_check check (status in ({$statuses}))");
    }

    private function upMysql(): void
    {
        // MySQL commits DDL immediately, so change the enum first (it only
        // widens the allowed values) and add the columns after.
        DB::statement('alter table payments modify status enum('.self::NEW_STATUSES.") not null default 'unpaid'");
        $this->addColumns();
    }

    private function downMysql(bool $narrow): void
    {
        $this->dropColumns();
        if ($narrow) {
            DB::statement('alter table payments modify status enum('.self::OLD_STATUSES.") not null default 'unpaid'");
        }
    }

    private function upSqlite(): void
    {
        $this->onSqliteWithoutForeignKeys(function () {
            foreach (self::TABLES as $table) {
                foreach (self::SQLITE_COLUMNS as $column) {
                    DB::statement("alter table \"{$table}\" add column {$column}");
                }
            }

            $this->rebuildSqliteTable('payments', [
                'check ("status" in ('.self::OLD_STATUSES.'))' => 'check ("status" in ('.self::NEW_STATUSES.'))',
            ]);
        });
    }

    private function downSqlite(bool $narrow): void
    {
        $added = ', '.implode(', ', self::SQLITE_COLUMNS);

        $this->onSqliteWithoutForeignKeys(function () use ($added, $narrow) {
            $this->rebuildSqliteTable('payments', array_filter([
                'check ("status" in ('.self::NEW_STATUSES.'))' => $narrow ? 'check ("status" in ('.self::OLD_STATUSES.'))' : null,
                $added => '',
            ], fn ($value) => $value !== null));
            $this->rebuildSqliteTable('subscriptions', [$added => '']);
        });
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
