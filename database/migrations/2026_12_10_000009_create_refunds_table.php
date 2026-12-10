<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Refunds are recorded as their own rows; the original payment is never
 * changed. Each refund points at the paid payment it returns money from,
 * and at the staff user who recorded it. Both foreign keys are RESTRICT,
 * and a trigger refuses every DELETE on refunds (as for members,
 * subscriptions and payments), so the record is permanent.
 *
 * Creates a new, empty table only: no existing row is touched. down()
 * refuses once any refund exists, because dropping the table would erase
 * financial history (except in the `testing` environment, whose throwaway
 * databases are rolled back after each test).
 */
return new class extends Migration
{
    private const MESSAGE = 'Rows in refunds are kept permanently and cannot be deleted.';

    public function up(): void
    {
        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->restrictOnDelete();
            $table->decimal('amount', 10, 2);
            $table->string('reason', 500);
            $table->foreignId('refunded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('refunded_at');
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamps();

            $table->index(['payment_id', 'refunded_at']);
        });

        match (DB::connection()->getDriverName()) {
            'sqlite' => DB::unprepared(
                "CREATE TRIGGER prevent_delete_refunds BEFORE DELETE ON \"refunds\" BEGIN SELECT RAISE(ABORT, '".self::MESSAGE."'); END"
            ),
            // prevent_permanent_delete() comes from migration 2026_12_10_000005.
            'pgsql' => DB::unprepared(
                'CREATE TRIGGER prevent_delete_refunds BEFORE DELETE ON "refunds" FOR EACH STATEMENT EXECUTE FUNCTION prevent_permanent_delete(); '
                .'CREATE TRIGGER prevent_truncate_refunds BEFORE TRUNCATE ON "refunds" FOR EACH STATEMENT EXECUTE FUNCTION prevent_permanent_delete();'
            ),
            default => DB::unprepared(
                "CREATE TRIGGER prevent_delete_refunds BEFORE DELETE ON `refunds` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MESSAGE."'"
            ),
        };
    }

    public function down(): void
    {
        // The test suite rolls back throwaway databases after each test.
        if (! app()->environment('testing') && Schema::hasTable('refunds') && DB::table('refunds')->exists()) {
            throw new RuntimeException('Rollback refused, nothing was changed: refunds have been recorded, and dropping the table would erase them.');
        }

        Schema::dropIfExists('refunds');
    }
};
