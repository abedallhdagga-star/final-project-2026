<?php

namespace Tests\Feature;

use App\Http\Controllers\DashboardController;
use App\Models\Member;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_renders_seeded_workspace_data(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->actingAs(User::factory()->cashier()->create())
            ->get('/')
            ->assertOk()
            ->assertSee('dir="rtl"', false)
            ->assertSee('أحمد محمود')
            ->assertSee('سارة حسن')
            ->assertSee('باقة شهرية')
            ->assertSee('30.00 (يوجد مستحق يمنع التجديد)', false);
    }

    public function test_unpaid_amount_is_shown_per_member(): void
    {
        $member = Member::factory()->create(['name' => 'مدين تجريبي']);
        Payment::factory()->for($member)->create(['amount' => 30, 'status' => 'unpaid']);
        Payment::factory()->for($member)->create(['amount' => 15, 'status' => 'unpaid']);
        Payment::factory()->for($member)->paid()->create(['amount' => 100]);

        $this->actingAs(User::factory()->create())
            ->get('/')
            ->assertOk()
            ->assertSee('45.00 (يوجد مستحق يمنع التجديد)', false);
    }

    public function test_tables_are_paginated(): void
    {
        Member::factory()->count(DashboardController::PER_PAGE + 5)->create();
        $oldest = Member::orderBy('id')->first();

        $user = User::factory()->create();

        $this->actingAs($user)->get('/')
            ->assertOk()
            ->assertViewHas('members', fn ($members) => $members->count() === DashboardController::PER_PAGE
                && $members->total() === DashboardController::PER_PAGE + 5)
            ->assertSee('صفحة 1 من 2');

        $this->actingAs($user)->get('/?members_page=2')
            ->assertOk()
            ->assertViewHas('members', fn ($members) => $members->count() === 5
                && $members->contains('id', $oldest->id));
    }

    public function test_query_count_does_not_grow_with_the_number_of_members(): void
    {
        $user = User::factory()->create();

        $count = function () use ($user): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($user)->get('/')->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        Member::factory()->count(2)->has(Payment::factory()->count(2))->create();
        $few = $count();

        Member::factory()->count(12)->has(Payment::factory()->count(2))->create();
        $many = $count();

        $this->assertSame($few, $many);
    }
}
