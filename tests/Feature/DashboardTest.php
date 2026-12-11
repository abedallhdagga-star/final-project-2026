<?php

namespace Tests\Feature;

use App\Http\Controllers\DashboardController;
use App\Models\Discount;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Refund;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Events\QueryExecuted;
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

    public function test_query_count_does_not_grow_with_the_number_of_rows(): void
    {
        $user = User::factory()->admin()->create();
        $plan = Plan::factory()->create();

        $staff = User::factory()->cashier()->create();

        $seed = function (int $members) use ($plan, $staff, $user): void {
            // The discount selects (phase 11-2) come from one query with the
            // plan name joined in.
            Discount::factory()->count(2)->forPlan($plan)->create(['created_by' => $user->id]);
            Discount::factory()->create(['created_by' => $user->id]);
            Member::factory()->count($members)->create()->each(function (Member $member) use ($plan, $staff) {
                $subscription = Subscription::factory()->for($member)->for($plan)->create(['status' => 'active', 'created_by' => $staff->id]);
                // Who issued and who collected each invoice is eager loaded too.
                $paid = Payment::factory()->for($member)->for($subscription)->paid()->create(['created_by' => $staff->id, 'paid_by' => $staff->id]);
                Payment::factory()->for($member)->for($subscription)->create(['status' => 'unpaid', 'created_by' => $staff->id]);
                // Refunds and cancellations are eager loaded with their users.
                Refund::factory()->count(2)->for($paid)->create(['refunded_by' => $staff->id, 'refunded_from_user_id' => $staff->id, 'refund_method' => 'cash', 'amount' => 1]);
                $cancelled = Subscription::factory()->for($member)->for($plan)->create([
                    'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $staff->id, 'cancellation_reason' => 'سبب',
                ]);
                Payment::factory()->for($member)->for($cancelled)->create([
                    'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $staff->id, 'cancellation_reason' => 'سبب',
                ]);
            });
        };

        $count = function () use ($user): int {
            $queries = 0;
            DB::listen(function () use (&$queries) {
                $queries++;
            });
            $this->actingAs($user)->get('/')->assertOk();

            return $queries;
        };

        $seed(3);
        $few = $count();

        // 40 more members, each with subscriptions, payments and refunds: every
        // table now has several pages, and the query count must not change.
        $seed(40);
        $many = $this->withoutListeners($count);

        $this->assertSame($few, $many, "Dashboard ran $few queries with 3 members and $many with 43.");
        // 25: the available discounts for the create and renew forms (phase 11-2).
        $this->assertLessThanOrEqual(25, $many, "Dashboard ran $many queries.");
    }

    public function test_subscriptions_and_payments_tables_are_paginated_in_the_database(): void
    {
        $plan = Plan::factory()->create();
        $member = Member::factory()->create();
        Subscription::factory()->count(DashboardController::PER_PAGE + 3)->for($member)->for($plan)->create();
        Payment::factory()->count(DashboardController::PER_PAGE * 2 + 1)->for($member)->paid()->create();

        $user = User::factory()->cashier()->create();

        $this->actingAs($user)->get('/?subscriptions_page=2&payments_page=3')
            ->assertOk()
            ->assertViewHas('subscriptions', fn ($p) => $p->count() === 3 && $p->currentPage() === 2 && $p->total() === DashboardController::PER_PAGE + 3)
            ->assertViewHas('payments', fn ($p) => $p->count() === 1 && $p->currentPage() === 3 && $p->lastPage() === 3);
    }

    public function test_page_links_are_numbered_and_keep_the_other_tables_pages(): void
    {
        Member::factory()->count(DashboardController::PER_PAGE * 3)->create();
        Payment::factory()->count(DashboardController::PER_PAGE + 1)->paid()->create();

        $response = $this->actingAs(User::factory()->admin()->create())
            ->get('/?members_page=2&payments_page=2')
            ->assertOk()
            ->assertSee('<span class="current" aria-current="page">2</span>', false)
            ->assertSee('السابق')
            ->assertSee('التالي');

        // The members "page 3" link keeps payments on page 2, and vice versa.
        $html = $response->getContent();
        $this->assertMatchesRegularExpression('/href="[^"]*members_page=3[^"]*payments_page=2|href="[^"]*payments_page=2[^"]*members_page=3/', html_entity_decode($html));
        $this->assertMatchesRegularExpression('/href="[^"]*members_page=2[^"]*payments_page=1|href="[^"]*payments_page=1[^"]*members_page=2/', html_entity_decode($html));
    }

    public function test_statistics_are_correct(): void
    {
        $plan = Plan::factory()->create();
        $members = Member::factory()->count(4)->create();
        Subscription::factory()->count(3)->for($members[0])->for($plan)->create(['status' => 'active']);
        Subscription::factory()->for($members[1])->for($plan)->frozen()->create();
        Subscription::factory()->for($members[2])->for($plan)->pending()->create();
        Payment::factory()->for($members[0])->paid()->create(['amount' => 45.50]);
        Payment::factory()->for($members[1])->paid()->create(['amount' => 30.25]);
        Payment::factory()->for($members[1])->create(['status' => 'unpaid', 'amount' => 15.10]);
        Payment::factory()->for($members[2])->create(['status' => 'unpaid', 'amount' => 0.20]);
        Payment::factory()->for($members[3])->create(['status' => 'refunded', 'amount' => 99]);

        $this->actingAs(User::factory()->cashier()->create())->get('/')
            ->assertOk()
            ->assertViewHas('stats', [
                'members' => 4,
                'subscriptions' => 5,
                'subscriptions_by_status' => ['active' => 3, 'frozen' => 1, 'pending' => 1],
                'unpaid_count' => 2,
                'unpaid_amount' => 15.30,
                'paid_count' => 2,
                'paid_amount' => 75.75,
                'paid_cents' => 7575,
                'refunded_cents' => null,
                'net_cents' => null,
            ])
            ->assertSee('15.30')
            ->assertSee('75.75')
            ->assertSee('عدد المشتركين')
            ->assertSee('إجمالي الدفعات المسددة قبل الاستردادات')
            // Net revenue and the reports link are for admins only.
            ->assertDontSee('صافي الإيراد')
            ->assertDontSee('التقارير المالية')
            ->assertDontSee(route('reports.index'));
    }

    public function test_admins_see_net_revenue_after_refunds_and_the_reports_link(): void
    {
        $member = Member::factory()->create();
        $admin = User::factory()->admin()->create();
        $first = Payment::factory()->for($member)->paid()->create(['amount' => 100.10]);
        $second = Payment::factory()->for($member)->paid()->create(['amount' => 0.20]);
        Refund::factory()->for($first)->create(['amount' => 40.05, 'refunded_by' => $admin->id]);
        Refund::factory()->for($first)->create(['amount' => 0.10, 'refunded_by' => $admin->id]);
        Refund::factory()->for($second)->create(['amount' => 0.20, 'refunded_by' => $admin->id]);

        $this->actingAs($admin)->get('/')
            ->assertOk()
            // The paid card keeps its calculation (paid payments, before refunds).
            ->assertViewHas('stats', fn ($stats) => $stats['paid_amount'] === 100.30 && $stats['paid_cents'] === 10030
                && $stats['refunded_cents'] === 4035 && $stats['net_cents'] === 5995)
            ->assertSee('إجمالي الدفعات المسددة قبل الاستردادات')
            ->assertSee('صافي الإيراد')
            ->assertSee('59.95')
            ->assertSee(route('reports.index'));
    }

    public function test_net_revenue_can_be_negative(): void
    {
        // A refund of a payment that is not counted as paid (legacy data)
        // still counts in the refunds total; the card shows a negative net.
        $admin = User::factory()->admin()->create();
        $payment = Payment::factory()->paid()->create(['amount' => 10]);
        Refund::factory()->for($payment)->create(['amount' => 10, 'refunded_by' => $admin->id]);
        DB::table('payments')->where('id', $payment->id)->update(['status' => 'refunded']);

        $this->actingAs($admin)->get('/')
            ->assertOk()
            ->assertViewHas('stats', fn ($stats) => $stats['net_cents'] === -1000)
            ->assertSee('-10.00');
    }

    public function test_statistics_are_zero_on_an_empty_database(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get('/')
            ->assertOk()
            ->assertViewHas('stats', fn ($stats) => $stats['members'] === 0 && $stats['subscriptions'] === 0
                && $stats['unpaid_amount'] === 0.0 && $stats['paid_amount'] === 0.0);
    }

    public function test_unpaid_amounts_match_the_member_model_rules(): void
    {
        $members = Member::factory()->count(5)->create();
        foreach ($members as $i => $member) {
            Payment::factory()->count($i)->for($member)->create(['status' => 'unpaid', 'amount' => 10.5]);
            Payment::factory()->for($member)->paid()->create(['amount' => 99]);
        }

        $this->actingAs(User::factory()->admin()->create())->get('/')
            ->assertOk()
            ->assertViewHas('members', function ($page) {
                foreach ($page as $member) {
                    $fresh = Member::find($member->id);
                    if ((float) $member->unpaid_amount !== $fresh->unpaidAmount()
                        || ((float) $member->unpaid_amount > 0) !== $fresh->hasUnpaidDues()) {
                        return false;
                    }
                }

                return true;
            });
    }

    public function test_cashier_sees_the_dashboard_without_the_add_member_form(): void
    {
        Member::factory()->create(['name' => 'مشترك موجود']);

        $this->actingAs(User::factory()->cashier()->create())->get('/')
            ->assertOk()
            ->assertSee('dir="rtl"', false)
            ->assertDontSee('إضافة مشترك جديد')
            ->assertSee('إنشاء اشتراك جديد')
            ->assertSee('مشترك موجود')
            ->assertSee('عدد المشتركين');
    }

    /**
     * Runs the callback with a fresh event dispatcher state for DB::listen.
     */
    private function withoutListeners(callable $callback): int
    {
        $this->app['events']->forget(QueryExecuted::class);

        return $callback();
    }
}
