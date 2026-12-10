<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Financial history must never disappear because a related row is deleted.
 * This changes the delete rule of every foreign key from financial records
 * to members or subscriptions:
 *
 *   subscriptions.member_id     CASCADE  -> RESTRICT
 *   payments.member_id          CASCADE  -> RESTRICT
 *   payments.subscription_id    SET NULL -> RESTRICT
 *
 * (subscriptions.plan_id is already RESTRICT.) Only these constraints
 * change: no row is inserted, updated or deleted, and every column, CHECK
 * constraint and index stays exactly as it is. down() puts the old rules
 * back the same way and doesn't touch rows either.
 *
 * PostgreSQL / MySQL: the constraints are dropped and re-added in place.
 *
 * SQLite can't alter a foreign key, so the table is rebuilt with SQLite's
 * documented procedure (https://www.sqlite.org/lang_altertable.html#otheralter),
 * not with Laravel's Schema::table(), because Laravel's rebuild drops the
 * enum CHECK constraints. The steps:
 *   1. Foreign keys are switched off, outside any transaction (SQLite
 *      ignores the switch inside one, which is why this migration sets
 *      $withinTransaction = false). This matters: dropping a referenced
 *      table runs an implicit DELETE, and with foreign keys on, the old
 *      SET NULL rule would clear every payments.subscription_id.
 *   2. In one transaction, for each table: copy its CREATE TABLE text from
 *      sqlite_master with only the ON DELETE words replaced (each must
 *      match exactly once, or nothing is changed), create the copy, copy
 *      every row, drop the old table, rename the copy, recreate the same
 *      indexes and triggers from their saved SQL and keep the
 *      AUTOINCREMENT counter.
 *   3. Row counts must match and PRAGMA foreign_key_check must be empty,
 *      or the whole transaction is rolled back.
 */
return new class extends Migration
{
    /** SQLite ignores PRAGMA foreign_keys inside a transaction (see above). */
    public $withinTransaction = false;

    /** @var array<string, list<array{0: string, 1: string}>> */
    private const RULES = [
        'payments' => [
            ['member_id', 'members'],
            ['subscription_id', 'subscriptions'],
        ],
        'subscriptions' => [
            ['member_id', 'members'],
        ],
    ];

    public function up(): void
    {
        $this->apply([
            'members' => ['cascade', 'restrict'],
            'subscriptions' => ['set null', 'restrict'],
        ]);
    }

    public function down(): void
    {
        $this->apply([
            'members' => ['restrict', 'cascade'],
            'subscriptions' => ['restrict', 'set null'],
        ]);
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  $changes  referenced table => [old rule, new rule]
     */
    private function apply(array $changes): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->applyOnSqlite($changes);

            return;
        }

        foreach (self::RULES as $table => $keys) {
            Schema::table($table, function (Blueprint $blueprint) use ($keys, $changes) {
                foreach ($keys as [$column, $references]) {
                    $blueprint->dropForeign([$column]);
                    $blueprint->foreign($column)->references('id')->on($references)->onDelete($changes[$references][1]);
                }
            });
        }
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  $changes
     */
    private function applyOnSqlite(array $changes): void
    {
        Schema::withoutForeignKeyConstraints(function () use ($changes) {
            if ((int) DB::scalar('PRAGMA foreign_keys') !== 0) {
                throw new RuntimeException('Could not switch off SQLite foreign keys; nothing was changed.');
            }

            DB::transaction(function () use ($changes) {
                foreach (self::RULES as $table => $keys) {
                    $replacements = [];
                    foreach ($keys as [$column, $references]) {
                        [$old, $new] = $changes[$references];
                        $clause = sprintf('foreign key("%s") references "%s"("id") on delete ', $column, $references);
                        $replacements[$clause.$old] = $clause.$new;
                    }

                    $this->rebuildSqliteTable($table, $replacements);
                }

                if (DB::select('PRAGMA foreign_key_check') !== []) {
                    throw new RuntimeException('Foreign key check failed after rebuilding; nothing was changed.');
                }
            });
        });
    }

    /**
     * @param  array<string, string>  $replacements  exact text => new text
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

        // Indexes and triggers are dropped with the table, so save their SQL
        // and recreate them on the rebuilt table (triggers are added by a
        // later migration, which matters when this one is rolled back and
        // run again).
        $dependents = DB::table('sqlite_master')
            ->whereIn('type', ['index', 'trigger'])->where('tbl_name', $table)->whereNotNull('sql')
            ->orderByRaw("type = 'trigger'")->orderBy('name')
            ->pluck('sql')->all();
        $sequence = DB::table('sqlite_sequence')->where('name', $table)->value('seq');
        $rowCount = DB::table($table)->count();

        DB::statement($createSql);
        DB::statement("insert into \"{$temp}\" select * from \"{$table}\"");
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
