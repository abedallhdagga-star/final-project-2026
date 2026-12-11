<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The permanent discount snapshot of an invoice (phase 11-2). When an
 * invoice is issued with a catalogue discount, SubscriptionService writes
 * the net amount to payments.amount and, in the same transaction, one row
 * here with the discount as it was then (name, type, value) and the
 * amounts (list = discount + net). Editing or disabling the discount later
 * never changes an invoice or its snapshot.
 *
 *   payment_id    UNIQUE: at most one discount per invoice
 *   discount_id   NOT NULL, RESTRICT: a used discount can't be deleted
 *   applied_by    the signed-in staff member (RESTRICT)
 *   created_at    only (the row never changes)
 *
 * CHECK constraints (added like migrations 000013/000016; SQLite gets
 * them by re-creating the new, empty table):
 *   payment_discounts_value_check    only the value column of the type
 *   payment_discounts_amounts_check  discount > 0, net > 0 and
 *                                    list = discount + net, in cents
 *
 * Triggers:
 *   prevent_delete_payment_discounts (+ prevent_truncate_ on PostgreSQL)
 *                         every DELETE is refused, like refunds
 *   prevent_update_payment_discounts
 *                         every UPDATE is refused: a snapshot never changes
 *   check_payment_discounts_net
 *                         an inserted snapshot's net_amount must equal its
 *                         invoice's payments.amount (in cents)
 *   prevent_change_used_discounts (on discounts)
 *                         a discount that has a snapshot can't change its
 *                         type, value or plan (name, dates, notes and the
 *                         status still can)
 *
 * SQLite: check_payment_discounts_net refers to "payments", and SQLite
 * refuses to rename a table into "payments" while a trigger refers to
 * it. A migration that rebuilds payments on SQLite (drop + rename, like
 * 000004/000008/000011) must drop that trigger first and create it again
 * afterwards. Rolling back runs this migration's down() first, which
 * drops it.
 *
 * Creates a new, empty table and triggers only: no existing row is read
 * or changed. down() refuses once any snapshot exists (except in the
 * `testing` environment), because dropping the table would erase how
 * invoices were discounted.
 */
return new class extends Migration
{
    private const CHECKS = [
        'payment_discounts_value_check' => "(type = 'percent' AND percent_bp IS NOT NULL AND percent_bp BETWEEN 1 AND 9999 AND fixed_amount IS NULL)"
            ." OR (type = 'fixed' AND fixed_amount IS NOT NULL AND fixed_amount > 0 AND percent_bp IS NULL)",
        'payment_discounts_amounts_check' => 'discount_amount > 0 AND net_amount > 0'
            .' AND ROUND(list_amount * 100) = ROUND(discount_amount * 100) + ROUND(net_amount * 100)',
    ];

    /** Messages: at most 128 characters (MySQL's MESSAGE_TEXT limit), no quotes. */
    private const UPDATE_MESSAGE = 'Rows in payment_discounts are kept permanently and cannot be changed.';

    private const NET_MESSAGE = 'The net_amount of a discount snapshot must equal the amount of its invoice in payments.';

    private const USED_MESSAGE = 'The type, value and plan of a discount used on invoices cannot be changed.';

    private const DELETE_MESSAGE = 'Rows in payment_discounts are kept permanently and cannot be deleted.';

    public function up(): void
    {
        Schema::create('payment_discounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->unique()->constrained('payments')->restrictOnDelete();
            $table->foreignId('discount_id')->constrained('discounts')->restrictOnDelete();
            $table->foreignId('applied_by')->constrained('users')->restrictOnDelete();
            $table->string('name', 100);
            $table->enum('type', ['percent', 'fixed']);
            $table->unsignedInteger('percent_bp')->nullable();
            $table->decimal('fixed_amount', 10, 2)->nullable();
            $table->decimal('list_amount', 10, 2);
            $table->decimal('discount_amount', 10, 2);
            $table->decimal('net_amount', 10, 2);
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at');

            $table->index('discount_id');
        });

        $this->addChecks();

        match (DB::connection()->getDriverName()) {
            'sqlite' => $this->sqliteTriggers(),
            'pgsql' => $this->pgsqlTriggers(),
            'mysql', 'mariadb' => $this->mysqlTriggers(),
            default => throw new RuntimeException('No triggers for the '.DB::connection()->getDriverName().' driver.'),
        };
    }

    public function down(): void
    {
        if (! app()->environment('testing') && Schema::hasTable('payment_discounts') && DB::table('payment_discounts')->exists()) {
            throw new RuntimeException('Rollback refused, nothing was changed: invoices have discount snapshots, and dropping the table would erase them.');
        }

        match (DB::connection()->getDriverName()) {
            'pgsql' => DB::unprepared(
                'DROP TRIGGER IF EXISTS prevent_change_used_discounts ON "discounts"; '
                .'DROP TABLE IF EXISTS "payment_discounts"; '
                .'DROP FUNCTION IF EXISTS prevent_used_discount_change(); '
                .'DROP FUNCTION IF EXISTS check_payment_discount_net(); '
                .'DROP FUNCTION IF EXISTS prevent_payment_discount_update();'
            ),
            default => (function () {
                DB::unprepared('DROP TRIGGER IF EXISTS prevent_change_used_discounts');
                Schema::dropIfExists('payment_discounts');
            })(),
        };
    }

    private function addChecks(): void
    {
        $checks = collect(self::CHECKS)->map(fn (string $sql, string $name) => "CONSTRAINT {$name} CHECK ({$sql})");

        if (DB::connection()->getDriverName() !== 'sqlite') {
            foreach ($checks as $check) {
                DB::statement('ALTER TABLE payment_discounts ADD '.$check);
            }

            return;
        }

        $create = DB::scalar("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'payment_discounts'");
        $indexes = DB::table('sqlite_master')->where('type', 'index')->where('tbl_name', 'payment_discounts')
            ->whereNotNull('sql')->pluck('sql');

        Schema::drop('payment_discounts');
        DB::statement(preg_replace('/\)\s*$/', ', '.$checks->implode(', ').')', $create, 1));
        foreach ($indexes as $index) {
            DB::statement($index);
        }
    }

    /** SQL that is true when the snapshot's net_amount matches its invoice. */
    private static function netMatches(): string
    {
        return 'EXISTS (SELECT 1 FROM payments WHERE payments.id = NEW.payment_id'
            .' AND ROUND(payments.amount * 100) = ROUND(NEW.net_amount * 100))';
    }

    /** SQL that is true when the discount's type, value or plan changes ($same: the null-safe equality operator). */
    private static function valueChanges(string $same): string
    {
        return collect(['type', 'percent_bp', 'fixed_amount', 'plan_id'])
            ->map(fn (string $column) => "NOT (NEW.{$column} {$same} OLD.{$column})")
            ->implode(' OR ');
    }

    private static function used(): string
    {
        return 'EXISTS (SELECT 1 FROM payment_discounts WHERE payment_discounts.discount_id = OLD.id)';
    }

    private function sqliteTriggers(): void
    {
        DB::unprepared('CREATE TRIGGER prevent_delete_payment_discounts BEFORE DELETE ON "payment_discounts" '
            ."BEGIN SELECT RAISE(ABORT, '".self::DELETE_MESSAGE."'); END");
        DB::unprepared('CREATE TRIGGER prevent_update_payment_discounts BEFORE UPDATE ON "payment_discounts" '
            ."BEGIN SELECT RAISE(ABORT, '".self::UPDATE_MESSAGE."'); END");
        DB::unprepared('CREATE TRIGGER check_payment_discounts_net BEFORE INSERT ON "payment_discounts" '
            .'WHEN NOT '.self::netMatches().' '
            ."BEGIN SELECT RAISE(ABORT, '".self::NET_MESSAGE."'); END");
        DB::unprepared('CREATE TRIGGER prevent_change_used_discounts BEFORE UPDATE OF type, percent_bp, fixed_amount, plan_id ON "discounts" '
            .'WHEN ('.self::valueChanges('IS').') AND '.self::used().' '
            ."BEGIN SELECT RAISE(ABORT, '".self::USED_MESSAGE."'); END");
    }

    private function pgsqlTriggers(): void
    {
        // prevent_permanent_delete() comes from migration 2026_12_10_000005.
        DB::unprepared(
            'CREATE TRIGGER prevent_delete_payment_discounts BEFORE DELETE ON "payment_discounts" FOR EACH STATEMENT EXECUTE FUNCTION prevent_permanent_delete(); '
            .'CREATE TRIGGER prevent_truncate_payment_discounts BEFORE TRUNCATE ON "payment_discounts" FOR EACH STATEMENT EXECUTE FUNCTION prevent_permanent_delete();'
        );
        DB::unprepared(
            'CREATE OR REPLACE FUNCTION prevent_payment_discount_update() RETURNS trigger LANGUAGE plpgsql AS $$ '
            ."BEGIN RAISE EXCEPTION '".self::UPDATE_MESSAGE."' USING ERRCODE = 'restrict_violation'; END \$\$; "
            .'CREATE TRIGGER prevent_update_payment_discounts BEFORE UPDATE ON "payment_discounts" FOR EACH ROW EXECUTE FUNCTION prevent_payment_discount_update();'
        );
        DB::unprepared(
            'CREATE OR REPLACE FUNCTION check_payment_discount_net() RETURNS trigger LANGUAGE plpgsql AS $$ '
            .'BEGIN IF NOT '.self::netMatches()." THEN RAISE EXCEPTION '".self::NET_MESSAGE."' USING ERRCODE = 'check_violation'; END IF; RETURN NEW; END \$\$; "
            .'CREATE TRIGGER check_payment_discounts_net BEFORE INSERT ON "payment_discounts" FOR EACH ROW EXECUTE FUNCTION check_payment_discount_net();'
        );
        DB::unprepared(
            'CREATE OR REPLACE FUNCTION prevent_used_discount_change() RETURNS trigger LANGUAGE plpgsql AS $$ '
            .'BEGIN IF '.self::used()." THEN RAISE EXCEPTION '".self::USED_MESSAGE."' USING ERRCODE = 'restrict_violation'; END IF; RETURN NEW; END \$\$; "
            .'CREATE TRIGGER prevent_change_used_discounts BEFORE UPDATE OF type, percent_bp, fixed_amount, plan_id ON "discounts" '
            .'FOR EACH ROW WHEN ('.self::valueChanges('IS NOT DISTINCT FROM').') EXECUTE FUNCTION prevent_used_discount_change();'
        );
    }

    private function mysqlTriggers(): void
    {
        DB::unprepared('CREATE TRIGGER prevent_delete_payment_discounts BEFORE DELETE ON `payment_discounts` FOR EACH ROW '
            ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::DELETE_MESSAGE."'");
        DB::unprepared('CREATE TRIGGER prevent_update_payment_discounts BEFORE UPDATE ON `payment_discounts` FOR EACH ROW '
            ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::UPDATE_MESSAGE."'");
        DB::unprepared('CREATE TRIGGER check_payment_discounts_net BEFORE INSERT ON `payment_discounts` FOR EACH ROW '
            .'BEGIN IF NOT '.self::netMatches()." THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::NET_MESSAGE."'; END IF; END");
        DB::unprepared('CREATE TRIGGER prevent_change_used_discounts BEFORE UPDATE ON `discounts` FOR EACH ROW '
            .'BEGIN IF ('.self::valueChanges('<=>').') AND '.self::used()." THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::USED_MESSAGE."'; END IF; END");
    }
};
