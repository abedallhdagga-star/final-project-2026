<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The discount catalogue (phase 11-1). Admins define discounts here; they
 * are not applied to any invoice yet (phase 11-2 adds that, with a
 * permanent per-invoice snapshot), so no amount, invoice or report
 * changes.
 *
 *   type          percent | fixed
 *   percent_bp    the percentage in basis points (1 = 0.01%, 1000 = 10%),
 *                 1..9999 (a discount is always below 100%), percent only
 *   fixed_amount  decimal(10,2) > 0 in APP_CURRENCY, fixed only
 *   plan_id       one plan, or NULL for every plan (RESTRICT: a plan a
 *                 discount points at can't be deleted)
 *   valid_from / valid_until
 *                 optional local business dates (BusinessDay, Asia/Hebron),
 *                 both inclusive
 *   created_by / updated_by
 *                 the signed-in admin (RESTRICT)
 *
 * Two CHECK constraints (discounts_value_check, discounts_dates_check)
 * keep the value columns consistent with the type and the dates in order.
 * PostgreSQL and MySQL (8.0.16+ enforces CHECK) add them with ALTER TABLE.
 * SQLite can only declare a CHECK in CREATE TABLE, so the table, just
 * created and still empty (nothing refers to it, no trigger), is created
 * again from its own CREATE text with the constraints appended, and its
 * indexes are recreated from their own SQL (like migration 000013).
 *
 * Creates a new, empty table only: no existing row is read or changed.
 * Unused discounts may be deleted (owner's decision), so there is no
 * delete trigger. down() refuses once any discount exists, because
 * dropping the table would erase what admins entered (except in the
 * `testing` environment, whose throwaway databases are rolled back).
 */
return new class extends Migration
{
    private const CHECKS = [
        'discounts_value_check' => "(type = 'percent' AND percent_bp IS NOT NULL AND percent_bp BETWEEN 1 AND 9999 AND fixed_amount IS NULL)"
            ." OR (type = 'fixed' AND fixed_amount IS NOT NULL AND fixed_amount > 0 AND percent_bp IS NULL)",
        'discounts_dates_check' => 'valid_from IS NULL OR valid_until IS NULL OR valid_from <= valid_until',
    ];

    public function up(): void
    {
        Schema::create('discounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->enum('type', ['percent', 'fixed']);
            $table->unsignedInteger('percent_bp')->nullable();
            $table->decimal('fixed_amount', 10, 2)->nullable();
            $table->foreignId('plan_id')->nullable()->constrained('plans')->restrictOnDelete();
            $table->date('valid_from')->nullable();
            $table->date('valid_until')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'plan_id']);
        });

        $this->addChecks();
    }

    public function down(): void
    {
        if (! app()->environment('testing') && Schema::hasTable('discounts') && DB::table('discounts')->exists()) {
            throw new RuntimeException('Rollback refused, nothing was changed: discounts have been recorded, and dropping the table would erase them.');
        }

        Schema::dropIfExists('discounts');
    }

    private function addChecks(): void
    {
        $checks = collect(self::CHECKS)->map(fn (string $sql, string $name) => "CONSTRAINT {$name} CHECK ({$sql})");

        if (DB::connection()->getDriverName() !== 'sqlite') {
            foreach ($checks as $check) {
                DB::statement('ALTER TABLE discounts ADD '.$check);
            }

            return;
        }

        $create = DB::scalar("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'discounts'");
        $indexes = DB::table('sqlite_master')->where('type', 'index')->where('tbl_name', 'discounts')
            ->whereNotNull('sql')->pluck('sql');

        Schema::drop('discounts');
        DB::statement(preg_replace('/\)\s*$/', ', '.$checks->implode(', ').')', $create, 1));
        foreach ($indexes as $index) {
            DB::statement($index);
        }
    }
};
