<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the financial reports, which filter payments by status and
 * a date range (paid_at, cancelled_at) and refunds by refunded_at. Only
 * CREATE INDEX / DROP INDEX: no row, column, constraint or trigger is
 * changed (on SQLite, adding an index does not rebuild the table).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->index(['status', 'paid_at'], 'payments_status_paid_at_index');
            $table->index(['status', 'cancelled_at'], 'payments_status_cancelled_at_index');
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->index('refunded_at', 'refunds_refunded_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropIndex('refunds_refunded_at_index');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_status_cancelled_at_index');
            $table->dropIndex('payments_status_paid_at_index');
        });
    }
};
