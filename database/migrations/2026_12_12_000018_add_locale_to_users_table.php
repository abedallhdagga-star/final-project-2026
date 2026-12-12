<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase E-3: each staff account can keep its interface language.
 *
 *   users + locale varchar(5) NULL, CHECK users_locale_check (ar | en, exact
 *           case: utf8mb4_bin on MySQL)
 *
 * Additive only: every existing account keeps NULL, which means "follow
 * the default" (Arabic), so nothing changes for anyone until they pick a
 * language. No other column, CHECK constraint, foreign key, index or
 * trigger changes. The column is not fillable: only LocaleController writes
 * it, for the signed-in account itself.
 *
 * SQLite: ALTER TABLE ADD COLUMN (with its own column CHECK), never
 * Laravel's table rebuild, which drops the role CHECK constraint. down()
 * uses DROP COLUMN, which SQLite (3.35+) does in place for a column that
 * has only its own CHECK and no index or foreign key.
 *
 * down() refuses (and changes nothing) once any account saved a language,
 * since rolling back would erase it (except in the `testing` environment,
 * whose throwaway databases are rolled back after each test).
 */
return new class extends Migration
{
    /** Kept in step with config('app.supported_locales'). */
    private const CHECK = "CONSTRAINT users_locale_check CHECK (locale IN ('ar', 'en'))";

    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE users ADD COLUMN locale varchar(5) '.self::CHECK);

            return;
        }

        // MySQL compares with the column's collation, and the default
        // utf8mb4 collations ignore case, so 'EN' would pass the CHECK: the
        // column gets a binary collation. PostgreSQL and SQLite compare
        // case-sensitively already.
        $type = DB::connection()->getDriverName() === 'mysql'
            ? 'varchar(5) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL'
            : 'varchar(5) NULL';

        $add = function () use ($type) {
            DB::statement('ALTER TABLE users ADD COLUMN locale '.$type);
            DB::statement('ALTER TABLE users ADD '.self::CHECK);
        };

        // PostgreSQL DDL is transactional: all or nothing. MySQL commits
        // each statement, so it runs as is.
        DB::connection()->getDriverName() === 'pgsql' ? DB::transaction($add) : $add();
    }

    public function down(): void
    {
        if (! app()->environment('testing') && DB::table('users')->whereNotNull('locale')->exists()) {
            throw new RuntimeException('Refusing to drop users.locale: some accounts saved a language.');
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE users DROP COLUMN locale');

            return;
        }

        $drop = function () {
            DB::statement(DB::connection()->getDriverName() === 'mysql'
                ? 'ALTER TABLE users DROP CHECK users_locale_check'
                : 'ALTER TABLE users DROP CONSTRAINT users_locale_check');
            DB::statement('ALTER TABLE users DROP COLUMN locale');
        };

        DB::connection()->getDriverName() === 'pgsql' ? DB::transaction($drop) : $drop();
    }
};
