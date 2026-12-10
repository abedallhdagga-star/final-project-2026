<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Members, subscriptions and payments are kept forever. This adds database
 * triggers that refuse every DELETE on those three tables, so rows can't be
 * removed even by SQL run outside Laravel. Soft deleting a member is an
 * UPDATE (it sets deleted_at), so it still works, and so do inserts and
 * updates (creating, renewing and paying).
 *
 * One trigger per table, named prevent_delete_<table>:
 *   SQLite      BEFORE DELETE ... SELECT RAISE(ABORT, message)
 *   PostgreSQL  BEFORE DELETE ... FOR EACH STATEMENT, calling the function
 *               prevent_permanent_delete(), which raises restrict_violation
 *               (SQLSTATE 23001). A second trigger, prevent_truncate_<table>,
 *               refuses TRUNCATE, which skips DELETE triggers.
 *   MySQL       BEFORE DELETE ... FOR EACH ROW SIGNAL SQLSTATE '45000'.
 *               MySQL has no TRUNCATE trigger; TRUNCATE on these tables is
 *               already refused by the foreign keys that point at members
 *               and subscriptions, but not on payments (see docs).
 *
 * The migration only creates triggers: no row is read, changed or deleted.
 * down() only drops the triggers (and the PostgreSQL function), which
 * removes the protection but touches no data.
 */
return new class extends Migration
{
    private const TABLES = ['members', 'subscriptions', 'payments'];

    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION prevent_permanent_delete() RETURNS trigger
                LANGUAGE plpgsql AS $$
                BEGIN
                    RAISE EXCEPTION 'Rows in % are kept permanently and cannot be deleted (use soft delete for members).', TG_TABLE_NAME
                        USING ERRCODE = 'restrict_violation';
                END
                $$
                SQL);
        }

        foreach (self::TABLES as $table) {
            $message = self::message($table);

            match ($driver) {
                'sqlite' => DB::unprepared(
                    "CREATE TRIGGER prevent_delete_{$table} BEFORE DELETE ON \"{$table}\" "
                    ."BEGIN SELECT RAISE(ABORT, '{$message}'); END"
                ),
                'pgsql' => DB::unprepared(
                    "CREATE TRIGGER prevent_delete_{$table} BEFORE DELETE ON \"{$table}\" "
                    .'FOR EACH STATEMENT EXECUTE FUNCTION prevent_permanent_delete(); '
                    ."CREATE TRIGGER prevent_truncate_{$table} BEFORE TRUNCATE ON \"{$table}\" "
                    .'FOR EACH STATEMENT EXECUTE FUNCTION prevent_permanent_delete();'
                ),
                'mysql', 'mariadb' => DB::unprepared(
                    "CREATE TRIGGER prevent_delete_{$table} BEFORE DELETE ON `{$table}` "
                    ."FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'"
                ),
                default => throw new RuntimeException("No delete-protection triggers for the {$driver} driver."),
            };
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        foreach (self::TABLES as $table) {
            match ($driver) {
                'pgsql' => DB::unprepared(
                    "DROP TRIGGER IF EXISTS prevent_delete_{$table} ON \"{$table}\"; "
                    ."DROP TRIGGER IF EXISTS prevent_truncate_{$table} ON \"{$table}\";"
                ),
                default => DB::unprepared("DROP TRIGGER IF EXISTS prevent_delete_{$table}"),
            };
        }

        if ($driver === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS prevent_permanent_delete()');
        }
    }

    /** At most 128 characters (MySQL's MESSAGE_TEXT limit), no quotes. */
    private static function message(string $table): string
    {
        return "Rows in {$table} are kept permanently and cannot be deleted (use soft delete for members).";
    }
};
