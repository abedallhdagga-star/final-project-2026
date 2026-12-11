<?php

namespace Tests\Feature\SubscriptionAlerts;

use App\Models\Subscription;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The subscription alerts migration only adds and drops one index.
 */
class SubscriptionAlertIndexMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_11_000014_add_subscriptions_status_ends_at_index.php');
    }

    /** @return list<string> */
    private function indexes(): array
    {
        return collect(Schema::getIndexes('subscriptions'))->pluck('name')->map(fn ($n) => strtolower($n))->sort()->values()->all();
    }

    public function test_the_index_exists(): void
    {
        $indexes = collect(Schema::getIndexes('subscriptions'))->keyBy(fn ($i) => strtolower($i['name']));

        $this->assertSame(['status', 'ends_at'], $indexes['subscriptions_status_ends_at_index']['columns']);
        $this->assertFalse($indexes['subscriptions_status_ends_at_index']['unique']);
    }

    public function test_down_and_up_change_only_this_index(): void
    {
        Subscription::factory()->count(3)->create();
        $snapshot = fn () => [
            'indexes' => $this->indexes(),
            'columns' => Schema::getColumnListing('subscriptions'),
            'rows' => DB::table('subscriptions')->orderBy('id')->get()->toArray(),
            'schema' => DB::getDriverName() === 'sqlite'
                ? DB::table('sqlite_master')->whereNot('type', 'index')->orderBy('name')->pluck('sql', 'name')->all()
                : null,
        ];

        $with = $snapshot();
        $this->migration()->down();
        $without = $snapshot();
        $this->migration()->up();

        $this->assertSame(array_values(array_diff($with['indexes'], ['subscriptions_status_ends_at_index'])), $without['indexes']);
        $this->assertSame($with['columns'], $without['columns']);
        $this->assertEquals($with['rows'], $without['rows']);
        $this->assertSame($with['schema'], $without['schema']); // tables, CHECKs and triggers untouched
        $this->assertEquals($with, $snapshot());
    }
}
