<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index for the subscription alerts (phase 9A): the dashboard card and the
 * alerts page filter subscriptions by status and an ends_at range. Only
 * CREATE INDEX / DROP INDEX: no row, column, constraint or trigger is
 * changed (on SQLite, adding an index does not rebuild the table).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->index(['status', 'ends_at'], 'subscriptions_status_ends_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropIndex('subscriptions_status_ends_at_index');
        });
    }
};
