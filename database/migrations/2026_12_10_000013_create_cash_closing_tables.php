<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Daily cash closing per staff member (CashClosingService).
 *
 *   cash_closings             one closing per staff member and business day
 *                             (unique user_id + business_date), with the
 *                             totals per method frozen when it was closed,
 *                             the counted cash and the difference.
 *   cash_closing_items        every payment and refund counted by a closing.
 *                             payment_id and refund_id are each UNIQUE, so the
 *                             database itself refuses to count an operation in
 *                             two closings. A CHECK constraint
 *                             (cash_closing_items_kind_link_check) makes every
 *                             row link exactly the operation its kind names: a
 *                             payment item has payment_id and no refund_id, a
 *                             refund item the reverse.
 *   cash_closing_adjustments  corrections added later by an admin with a
 *                             reason; a closing itself is never changed.
 *
 * All three are permanent financial history, like payments and refunds:
 * RESTRICT foreign keys, and a trigger refuses every DELETE (and TRUNCATE on
 * PostgreSQL). The models refuse deletes and updates (a closing only allows
 * submitted -> approved, once).
 *
 * Creates new, empty tables only: no existing row is touched. down() refuses
 * once any closing exists (except in the `testing` environment).
 */
return new class extends Migration
{
    private const TABLES = ['cash_closing_adjustments', 'cash_closing_items', 'cash_closings'];

    private const KIND_CHECK = 'cash_closing_items_kind_link_check';

    private const KIND_CHECK_SQL = "(kind = 'payment' AND payment_id IS NOT NULL AND refund_id IS NULL)"
        ." OR (kind = 'refund' AND refund_id IS NOT NULL AND payment_id IS NULL)";

    public function up(): void
    {
        Schema::create('cash_closings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->date('business_date');
            $table->timestamp('cutoff_at');
            $table->enum('status', ['submitted', 'approved'])->default('submitted');
            $table->foreignId('closed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at');
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            foreach (['cash', 'card', 'transfer', 'unspecified'] as $method) {
                $table->decimal("{$method}_paid", 12, 2)->default(0);
                $table->decimal("{$method}_refunded", 12, 2)->default(0);
            }
            $table->unsignedInteger('payments_count')->default(0);
            $table->unsignedInteger('refunds_count')->default(0);
            $table->unsignedInteger('late_count')->default(0);
            $table->decimal('expected_cash', 12, 2);
            $table->decimal('counted_cash', 12, 2);
            $table->decimal('cash_difference', 12, 2);
            $table->string('notes', 500)->nullable();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamps();

            $table->unique(['user_id', 'business_date']);
            $table->index(['status', 'business_date']);
        });

        Schema::create('cash_closing_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_closing_id')->constrained('cash_closings')->restrictOnDelete();
            $table->enum('kind', ['payment', 'refund']);
            $table->foreignId('payment_id')->nullable()->unique()->constrained('payments')->restrictOnDelete();
            $table->foreignId('refund_id')->nullable()->unique()->constrained('refunds')->restrictOnDelete();
            $table->enum('method', ['cash', 'card', 'transfer'])->nullable();
            $table->decimal('amount', 10, 2);
            $table->timestamp('occurred_at');
            $table->boolean('is_late')->default(false);
            $table->timestamps();
        });
        $this->addKindCheck();

        Schema::create('cash_closing_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_closing_id')->constrained('cash_closings')->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('reason', 500);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        foreach (self::TABLES as $table) {
            $message = "Rows in {$table} are kept permanently and cannot be deleted.";
            match (DB::connection()->getDriverName()) {
                'sqlite' => DB::unprepared(
                    "CREATE TRIGGER prevent_delete_{$table} BEFORE DELETE ON \"{$table}\" BEGIN SELECT RAISE(ABORT, '{$message}'); END"
                ),
                // prevent_permanent_delete() comes from migration 2026_12_10_000005.
                'pgsql' => DB::unprepared(
                    "CREATE TRIGGER prevent_delete_{$table} BEFORE DELETE ON \"{$table}\" FOR EACH STATEMENT EXECUTE FUNCTION prevent_permanent_delete(); "
                    ."CREATE TRIGGER prevent_truncate_{$table} BEFORE TRUNCATE ON \"{$table}\" FOR EACH STATEMENT EXECUTE FUNCTION prevent_permanent_delete();"
                ),
                default => DB::unprepared(
                    "CREATE TRIGGER prevent_delete_{$table} BEFORE DELETE ON `{$table}` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'"
                ),
            };
        }
    }

    /**
     * PostgreSQL and MySQL (8.0.16+ enforces CHECK) add the constraint with
     * ALTER TABLE. SQLite can only declare a CHECK in CREATE TABLE, so the
     * table, just created and still empty (no triggers yet, nothing refers
     * to it), is created again from its own CREATE text with the constraint
     * appended, and its indexes are recreated from their own SQL.
     */
    private function addKindCheck(): void
    {
        $check = 'CONSTRAINT '.self::KIND_CHECK.' CHECK ('.self::KIND_CHECK_SQL.')';

        if (DB::connection()->getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE cash_closing_items ADD '.$check);

            return;
        }

        $create = DB::scalar("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'cash_closing_items'");
        $indexes = DB::table('sqlite_master')->where('type', 'index')->where('tbl_name', 'cash_closing_items')
            ->whereNotNull('sql')->pluck('sql');

        Schema::drop('cash_closing_items');
        DB::statement(preg_replace('/\)\s*$/', ", {$check})", $create, 1));
        foreach ($indexes as $index) {
            DB::statement($index);
        }
    }

    public function down(): void
    {
        // The test suite rolls back throwaway databases after each test.
        if (! app()->environment('testing') && Schema::hasTable('cash_closings') && DB::table('cash_closings')->exists()) {
            throw new RuntimeException('Rollback refused, nothing was changed: cash closings have been recorded, and dropping the tables would erase them.');
        }

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }
};
