<?php

namespace Tests\Feature\Reports;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The report indexes migration only adds and drops three indexes.
 */
class ReportIndexesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_10_000010_add_report_indexes.php');
    }

    /** @return list<string> */
    private function indexes(string $table): array
    {
        return collect(Schema::getIndexes($table))->pluck('name')->map(fn ($n) => strtolower($n))->sort()->values()->all();
    }

    public function test_the_indexes_exist(): void
    {
        $payments = collect(Schema::getIndexes('payments'))->keyBy(fn ($i) => strtolower($i['name']));
        $this->assertSame(['status', 'paid_at'], $payments['payments_status_paid_at_index']['columns']);
        $this->assertSame(['status', 'cancelled_at'], $payments['payments_status_cancelled_at_index']['columns']);
        $refunds = collect(Schema::getIndexes('refunds'))->keyBy(fn ($i) => strtolower($i['name']));
        $this->assertSame(['refunded_at'], $refunds['refunds_refunded_at_index']['columns']);
    }

    public function test_down_and_up_change_only_these_indexes(): void
    {
        DB::table('users')->insert(['name' => 'x', 'email' => 'x@example.test', 'password' => 'x', 'role' => 'admin', 'created_at' => now(), 'updated_at' => now()]);
        $snapshot = fn () => [
            'payments' => $this->indexes('payments'),
            'refunds' => $this->indexes('refunds'),
            'payment_columns' => Schema::getColumnListing('payments'),
            'users' => DB::table('users')->get()->toArray(),
            'schema' => DB::getDriverName() === 'sqlite'
                ? DB::table('sqlite_master')->whereNot('type', 'index')->orderBy('name')->pluck('sql', 'name')->all()
                : null,
        ];

        $with = $snapshot();
        $this->migration()->down();
        $without = $snapshot();
        $this->migration()->up();

        $this->assertSame(array_values(array_diff($with['payments'], ['payments_status_cancelled_at_index', 'payments_status_paid_at_index'])), $without['payments']);
        $this->assertSame(array_values(array_diff($with['refunds'], ['refunds_refunded_at_index'])), $without['refunds']);
        $this->assertSame($with['payment_columns'], $without['payment_columns']);
        $this->assertEquals($with['users'], $without['users']);
        $this->assertSame($with['schema'], $without['schema']); // tables and triggers untouched
        $this->assertEquals($with, $snapshot());
    }
}
