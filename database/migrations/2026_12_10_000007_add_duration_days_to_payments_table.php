<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stores, on each invoice, the plan duration that was in force when the
 * invoice was created. Paying the invoice grants exactly that many days,
 * even if an admin edits the plan's duration later.
 *
 * Existing unpaid invoices get their plan's current duration (owner's
 * decision). That is their original duration: plans could not be edited
 * before this release, so the duration they had when each invoice was
 * created is the one they still have. Paid invoices, subscriptions and
 * plans are not touched, and neither is any timestamp.
 *
 * Before changing anything, the migration checks that evidence: a pending
 * subscription's dates were set from the plan duration when its invoice
 * was created. If any of them disagrees with the plan's current duration
 * (the plan was changed directly in the database), the migration stops
 * before adding the column, so no data is changed and nothing is guessed.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->ensurePlanDurationsUnchanged();

        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedInteger('duration_days')->nullable();
        });

        DB::table('payments')
            ->where('status', 'unpaid')
            ->whereNotNull('subscription_id')
            ->whereNull('duration_days')
            ->update([
                'duration_days' => DB::table('subscriptions')
                    ->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
                    ->whereColumn('subscriptions.id', 'payments.subscription_id')
                    ->select('plans.duration_days'),
            ]);
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('duration_days');
        });
    }

    private function ensurePlanDurationsUnchanged(): void
    {
        $mismatches = [];

        DB::table('payments')
            ->join('subscriptions', 'subscriptions.id', '=', 'payments.subscription_id')
            ->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
            ->where('payments.status', 'unpaid')
            ->where('subscriptions.status', 'pending')
            ->select([
                'payments.id as payment_id',
                'subscriptions.starts_at',
                'subscriptions.ends_at',
                'plans.duration_days',
            ])
            ->orderBy('payments.id')
            ->lazy()
            ->each(function ($row) use (&$mismatches) {
                $days = (int) Carbon::parse($row->starts_at)->startOfDay()
                    ->diffInDays(Carbon::parse($row->ends_at)->startOfDay());

                if ($days !== (int) $row->duration_days) {
                    $mismatches[] = $row->payment_id;
                }
            });

        if ($mismatches !== []) {
            throw new RuntimeException(
                'Migration stopped, nothing was changed: the plan duration no longer matches the dates of the '
                .'pending subscription for unpaid invoice id(s) '.implode(', ', $mismatches).'. '
                .'Their original duration cannot be confirmed; decide it manually before running this migration.'
            );
        }
    }
};
