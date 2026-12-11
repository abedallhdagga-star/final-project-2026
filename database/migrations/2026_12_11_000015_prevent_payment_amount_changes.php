<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An invoice's amount is fixed when the invoice is created. Paying,
 * cancelling and refunding never change it (refunds are their own rows in
 * `refunds`), and the Payment model refuses to change it. This adds a
 * database trigger that refuses it too, so SQL run outside Laravel can't
 * rewrite an invoice either. Inserting a new invoice, and updating any
 * other column (status, paid_at, payment_method, cancellation, actors,
 * ...), still works.
 *
 * One trigger, prevent_update_payments_amount, that fires only when the
 * new amount differs from the stored one (writing the same value back is
 * not a change):
 *   SQLite      BEFORE UPDATE OF amount ... WHEN NEW.amount IS NOT OLD.amount
 *               SELECT RAISE(ABORT, message)
 *   PostgreSQL  BEFORE UPDATE OF amount ... FOR EACH ROW WHEN (NEW.amount
 *               IS DISTINCT FROM OLD.amount), calling the function
 *               prevent_payment_amount_change(), which raises
 *               restrict_violation (SQLSTATE 23001), like
 *               prevent_permanent_delete().
 *   MySQL       BEFORE UPDATE ... FOR EACH ROW, IF NOT (NEW.amount <=>
 *               OLD.amount) SIGNAL SQLSTATE '45000' (MySQL has no
 *               UPDATE OF column triggers). Creating it needs the same
 *               log_bin_trust_function_creators setting (or a privileged
 *               user) as the delete-protection triggers.
 *
 * On SQLite the earlier table rebuilds (migrations 000004, 000008, 000011)
 * save and recreate every trigger of the rebuilt table, so their down()
 * keeps this one too.
 *
 * The migration only creates the trigger: no row is read, changed or
 * deleted. down() only drops the trigger (and the PostgreSQL function),
 * which removes the database-level protection but touches no data.
 */
return new class extends Migration
{
    private const TRIGGER = 'prevent_update_payments_amount';

    private const FUNCTION = 'prevent_payment_amount_change';

    /** At most 128 characters (MySQL's MESSAGE_TEXT limit), no quotes. */
    private const MESSAGE = 'The amount of an invoice in payments is fixed when it is created and cannot be changed.';

    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        $trigger = self::TRIGGER;
        $function = self::FUNCTION;
        $message = self::MESSAGE;

        match ($driver) {
            'sqlite' => DB::unprepared(
                "CREATE TRIGGER {$trigger} BEFORE UPDATE OF amount ON \"payments\" "
                .'WHEN NEW.amount IS NOT OLD.amount '
                ."BEGIN SELECT RAISE(ABORT, '{$message}'); END"
            ),
            'pgsql' => DB::unprepared(
                "CREATE OR REPLACE FUNCTION {$function}() RETURNS trigger LANGUAGE plpgsql AS \$\$ "
                ."BEGIN RAISE EXCEPTION '{$message}' USING ERRCODE = 'restrict_violation'; END \$\$; "
                ."CREATE TRIGGER {$trigger} BEFORE UPDATE OF amount ON \"payments\" "
                .'FOR EACH ROW WHEN (NEW.amount IS DISTINCT FROM OLD.amount) '
                ."EXECUTE FUNCTION {$function}();"
            ),
            'mysql', 'mariadb' => DB::unprepared(
                "CREATE TRIGGER {$trigger} BEFORE UPDATE ON `payments` FOR EACH ROW "
                .'BEGIN IF NOT (NEW.amount <=> OLD.amount) THEN '
                ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'; "
                .'END IF; END'
            ),
            default => throw new RuntimeException("No amount-protection trigger for the {$driver} driver."),
        };
    }

    public function down(): void
    {
        $trigger = self::TRIGGER;

        match (DB::connection()->getDriverName()) {
            'pgsql' => DB::unprepared(
                "DROP TRIGGER IF EXISTS {$trigger} ON \"payments\"; "
                .'DROP FUNCTION IF EXISTS '.self::FUNCTION.'();'
            ),
            default => DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}"),
        };
    }
};
