<?php

namespace Tests\Feature\Http;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Refund;
use App\Models\Subscription;
use App\Models\User;
use App\Services\MemberProfileService;
use App\Services\MemberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The member details page /members/{member}: read only, for every staff
 * member; email and refund totals for admins only; deleted members for
 * admins only (404 for anyone else).
 */
class MemberDetailsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $cashier;

    private Member $member;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->admin = User::factory()->admin()->create(['name' => 'المدير سامي']);
        $this->cashier = User::factory()->cashier()->create(['name' => 'الكاشير رامي']);
        $this->member = Member::factory()->create(['name' => 'ليلى حسن', 'phone' => '0597654321', 'email' => 'layla@example.test']);
        $this->plan = Plan::factory()->create(['name' => 'الباقة الشهرية', 'duration_days' => 30, 'max_freeze_days' => 7]);
    }

    private function show(?User $user = null, ?Member $member = null, array $query = []): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->get(route('members.show', [$member ?? $this->member] + $query));
    }

    /** A realistic history: an expired, a cancelled and an active subscription, with invoices and a refund. */
    private function seedHistory(): array
    {
        $old = Subscription::factory()->for($this->member)->for($this->plan)->create([
            'status' => 'expired', 'starts_at' => '2026-10-01', 'ends_at' => '2026-10-30', 'created_by' => $this->cashier->id,
        ]);
        $oldInvoice = Payment::factory()->for($this->member)->for($old)->create([
            'status' => 'paid', 'amount' => '100.00', 'payment_method' => 'card', 'paid_at' => '2026-10-01 09:00:00',
            'created_by' => $this->cashier->id, 'paid_by' => $this->cashier->id, 'duration_days' => 30,
        ]);
        $refund = Refund::factory()->for($oldInvoice)->create([
            'amount' => '25.50', 'reason' => 'خدمة لم تقدم', 'refunded_by' => $this->admin->id, 'refunded_at' => '2026-10-05 12:00:00',
            'refunded_from_user_id' => $this->cashier->id, 'refund_method' => 'cash',
        ]);

        $cancelled = Subscription::factory()->for($this->member)->for($this->plan)->create([
            'status' => 'cancelled', 'starts_at' => '2026-11-01', 'ends_at' => '2026-11-30', 'created_by' => $this->admin->id,
            'cancelled_at' => '2026-11-02 08:00:00', 'cancelled_by' => $this->admin->id, 'cancellation_reason' => 'طلب المشترك',
        ]);
        $cancelledInvoice = Payment::factory()->for($this->member)->for($cancelled)->create([
            'status' => 'cancelled', 'amount' => '100.00', 'duration_days' => 30, 'created_by' => $this->admin->id,
            'cancelled_at' => '2026-11-02 08:00:00', 'cancelled_by' => $this->admin->id, 'cancellation_reason' => 'إلغاء الاشتراك',
        ]);

        $current = Subscription::factory()->for($this->member)->for($this->plan)->create([
            'status' => 'active', 'starts_at' => '2026-12-01', 'ends_at' => '2026-12-30', 'frozen_days_used' => 3, 'created_by' => $this->cashier->id,
        ]);
        $paid = Payment::factory()->for($this->member)->for($current)->create([
            'status' => 'paid', 'amount' => '100.00', 'payment_method' => 'cash', 'paid_at' => '2026-12-01 10:00:00',
            'created_by' => $this->cashier->id, 'paid_by' => $this->cashier->id, 'duration_days' => 30,
        ]);
        $unpaid = Payment::factory()->for($this->member)->for($current)->create([
            'status' => 'unpaid', 'amount' => '45.10', 'duration_days' => 30, 'created_by' => $this->cashier->id,
        ]);

        return compact('old', 'oldInvoice', 'refund', 'cancelled', 'cancelledInvoice', 'current', 'paid', 'unpaid');
    }

    public function test_admins_and_cashiers_see_the_member_details(): void
    {
        $this->seedHistory();

        foreach ([$this->admin, $this->cashier] as $user) {
            $this->show($user)->assertOk()
                ->assertSee('ليلى حسن')
                ->assertSee(sprintf('#%06d', $this->member->id))
                ->assertSee('0597654321')
                ->assertSee('نشط')
                ->assertSee('تاريخ الإضافة')
                ->assertSee('الباقة الشهرية')
                ->assertSee('خدمة لم تقدم')
                ->assertSee('الكاشير رامي')
                ->assertSee('المدير سامي');
        }
    }

    public function test_guests_cannot_open_the_page(): void
    {
        $this->get(route('members.show', $this->member))->assertRedirect(route('login'));
    }

    public function test_deactivated_and_must_change_password_accounts_cannot_open_the_page(): void
    {
        $this->show(User::factory()->cashier()->inactive()->create())->assertRedirect(route('login'));

        $user = User::factory()->cashier()->create();
        $user->forceFill(['must_change_password' => true])->save();
        $this->show($user)->assertRedirect(route('account.password.edit'));
    }

    public function test_the_email_is_shown_to_admins_only(): void
    {
        $this->show($this->admin)->assertOk()->assertSee('layla@example.test')->assertSee('البريد الإلكتروني');
        $this->show($this->cashier)->assertOk()->assertDontSee('layla@example.test')->assertDontSee('البريد الإلكتروني');
    }

    public function test_the_refunded_total_is_shown_to_admins_only(): void
    {
        $this->seedHistory();

        $admin = $this->show($this->admin)->assertOk()->assertSee('إجمالي المسترد');
        $this->assertSame(2550, $admin->viewData('summary')['refunded_cents']);

        $cashier = $this->show($this->cashier)->assertOk()->assertDontSee('إجمالي المسترد');
        $this->assertNull($cashier->viewData('summary')['refunded_cents']);
        // Each refund on its invoice stays visible, as on the dashboard.
        $cashier->assertSee('استرداد 25.50');
    }

    public function test_a_deleted_member_is_a_404_for_cashiers_even_with_a_direct_link(): void
    {
        app(MemberService::class)->deleteMember($this->member);

        $this->show($this->cashier)->assertNotFound()->assertDontSee('ليلى حسن');
    }

    public function test_admins_see_a_deleted_member_read_only_with_the_deletion_date(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        app(MemberService::class)->deleteMember($this->member);

        $this->show($this->admin)->assertOk()
            ->assertSee('ليلى حسن')
            ->assertSee('محذوف')
            ->assertSee('تاريخ الحذف')
            ->assertSee('2026-12-10 12:00') // 10:00 UTC in Palestine (+2)
            ->assertDontSee('name="_method"', false)
            ->assertDontSee(route('members.update', $this->member).'"', false);

        // No change can be made to it: the write routes don't bind deleted members.
        $this->actingAs($this->admin)->put(route('members.update', $this->member), ['name' => 'جديد', 'phone' => '0590000000'])->assertNotFound();
        $this->actingAs($this->admin)->post(route('members.status', $this->member), ['status' => 'inactive'])->assertNotFound();
        $this->actingAs($this->admin)->delete(route('members.destroy', $this->member))->assertNotFound();
        $this->assertSame('ليلى حسن', Member::withTrashed()->find($this->member->id)->name);
        $this->assertSame('active', Member::withTrashed()->find($this->member->id)->status);
    }

    public function test_a_missing_member_is_a_404(): void
    {
        $this->actingAs($this->admin)->get('/members/999999')->assertNotFound();
    }

    public function test_current_and_past_subscriptions_are_shown_with_arabic_statuses(): void
    {
        $h = $this->seedHistory();

        $response = $this->show()->assertOk()
            ->assertSee('نشط')
            ->assertSee('منتهي')
            ->assertSee('ملغى')
            ->assertSee('2026-12-01')
            ->assertSee('2026-12-30')
            ->assertSee('3 من 7')
            ->assertSee('طلب المشترك')
            ->assertDontSee('>expired<', false)
            ->assertDontSee('>cancelled<', false);

        // Current subscriptions first, then the rest newest first.
        $this->assertSame([$h['current']->id, $h['cancelled']->id, $h['old']->id], $response->viewData('subscriptions')->pluck('id')->all());

        $summary = $response->viewData('summary');
        $this->assertSame($h['current']->id, $summary['current']->id);
        $this->assertSame(21, $summary['remaining_days'], 'From 2026-12-10 to 2026-12-30, both days included.');
    }

    public function test_the_invoice_duration_comes_from_the_invoice_even_after_the_plan_changes(): void
    {
        $subscription = Subscription::factory()->for($this->member)->for($this->plan)->pending()->create();
        Payment::factory()->for($this->member)->for($subscription)->create(['duration_days' => 30]);
        $this->plan->update(['duration_days' => 90]);

        $this->show()->assertOk()
            ->assertSee('30 يوم')
            ->assertDontSee('90 يوم');
    }

    public function test_paid_unpaid_and_cancelled_invoices_with_their_actors(): void
    {
        $h = $this->seedHistory();

        $response = $this->show($this->cashier)->assertOk()
            ->assertSee('مدفوعة')
            ->assertSee('غير مدفوعة')
            ->assertSee('ملغاة')
            ->assertSee('بطاقة')
            ->assertSee('نقداً')
            ->assertSeeText('أصدرها: الكاشير رامي')
            ->assertSeeText('سجّل السداد: الكاشير رامي')
            ->assertSee('إلغاء الاشتراك')
            ->assertSee('45.10');

        $this->assertSame(
            [$h['unpaid']->id, $h['paid']->id, $h['cancelledInvoice']->id, $h['oldInvoice']->id],
            $response->viewData('payments')->pluck('id')->all()
        );
    }

    public function test_new_and_old_refunds_are_shown_without_guessing_missing_values(): void
    {
        $this->seedHistory();
        $legacy = Payment::factory()->for($this->member)->paid('transfer')->create(['amount' => '60.00']);
        Refund::factory()->for($legacy)->create([
            'amount' => '10.00', 'reason' => 'استرداد قديم', 'refunded_by' => $this->admin->id,
            'refunded_from_user_id' => null, 'refund_method' => null,
        ]);

        $response = $this->show()->assertOk()
            ->assertSeeText('من صندوق: الكاشير رامي')
            ->assertSee('الوسيلة: نقداً')
            ->assertSee('استرداد قديم');

        // The old refund's drawer and method are not filled from the payment (transfer).
        $html = $response->getContent();
        $this->assertMatchesRegularExpression('/استرداد 10\.00.*?من صندوق: غير مسجّل\s*· الوسيلة: غير مسجّل/su', $html);
        $this->assertSame(3550, $response->viewData('summary')['refunded_cents']);
    }

    public function test_unpaid_totals_are_exact_and_match_the_member_model(): void
    {
        foreach (['10.10', '20.20', '0.70'] as $amount) {
            Payment::factory()->for($this->member)->create(['amount' => $amount]);
        }
        Payment::factory()->for($this->member)->paid()->create(['amount' => '0.10']);
        Payment::factory()->for($this->member)->paid()->create(['amount' => '0.20']);

        $summary = $this->show()->assertOk()
            ->assertSee('31.00')
            ->assertSee('3 فاتورة غير مسددة')
            ->assertSee('تمنع إنشاء اشتراك جديد أو تجديد')
            ->viewData('summary');

        $this->assertSame(3100, $summary['unpaid_cents']);
        $this->assertSame(3, $summary['unpaid_count']);
        $this->assertSame(30, $summary['paid_cents']);
        $this->assertSame(round($this->member->unpaidAmount() * 100), (float) $summary['unpaid_cents']);
    }

    public function test_records_without_an_actor_show_not_recorded(): void
    {
        $subscription = Subscription::factory()->for($this->member)->for($this->plan)->create(['created_by' => null]);
        Payment::factory()->for($this->member)->for($subscription)->paid()->create(['created_by' => null, 'paid_by' => null]);

        $response = $this->show()->assertOk();

        $response->assertSee('أصدرها: غير مسجّل')
            ->assertSee('سجّل السداد: غير مسجّل');
        $timeline = $response->viewData('timeline');
        $this->assertCount(3, $timeline);
        $this->assertTrue(collect($timeline->items())->every(fn ($event) => $event->actor_id === null));
        // The subscription's creator and the three timeline actors.
        $this->assertSame(4, substr_count($response->getContent(), '<td>غير مسجّل</td>'));
    }

    public function test_the_timeline_holds_only_recorded_events_in_order(): void
    {
        $h = $this->seedHistory();

        $events = collect($this->show()->assertOk()->viewData('timeline')->items())
            ->map(fn ($e) => [$e->event, (int) $e->record_id])
            ->all();

        $this->assertSame([
            // All rows created "now" (2026-12-10 10:00) by the factories:
            // ties broken by event kind then record id, newest first.
            ['invoice_issued', $h['unpaid']->id],
            ['invoice_issued', $h['paid']->id],
            ['invoice_issued', $h['cancelledInvoice']->id],
            ['invoice_issued', $h['oldInvoice']->id],
            ['subscription_created', $h['current']->id],
            ['subscription_created', $h['cancelled']->id],
            ['subscription_created', $h['old']->id],
            ['invoice_paid', $h['paid']->id],
            ['subscription_cancelled', $h['cancelled']->id],
            ['invoice_cancelled', $h['cancelledInvoice']->id],
            ['refund', $h['refund']->id],
            ['invoice_paid', $h['oldInvoice']->id],
        ], $events);

        // No freeze, deactivation or edit events are made up.
        $this->assertEmpty(array_diff(array_column($events, 0), array_keys(MemberProfileService::EVENT_LABELS)));
    }

    public function test_viewing_the_page_changes_nothing(): void
    {
        $this->seedHistory();
        $tables = ['members', 'subscriptions', 'payments', 'refunds', 'plans', 'users'];
        $snapshot = fn () => collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->toJson()])->all();

        $before = $snapshot();
        $this->show($this->admin)->assertOk();
        $this->show($this->cashier)->assertOk();
        $this->show($this->admin, null, ['payments_page' => 2, 'events_page' => 2])->assertOk();

        $this->assertSame($before, $snapshot());
    }

    public function test_the_page_offers_no_actions_and_the_server_still_refuses_unauthorised_ones(): void
    {
        $h = $this->seedHistory();

        $content = $this->show($this->admin)->assertOk()->getContent();
        foreach ([
            route('payments.pay', $h['unpaid']), route('payments.cancel', $h['unpaid']), route('payments.refunds.store', $h['paid']),
            route('subscriptions.renew', $h['current']), route('subscriptions.freeze', $h['current']), route('subscriptions.cancel', $h['current']),
            route('members.update', $this->member), route('members.status', $this->member), route('members.destroy', $this->member),
        ] as $action) {
            $this->assertStringNotContainsString('action="'.$action.'"', $content);
        }
        // The only forms are the sign-out and language switch buttons in the top bar.
        $this->assertSame(2, substr_count($content, '<form'));
        $this->assertSame(1, substr_count($content, 'action="'.route('logout').'"'));
        $this->assertSame(1, substr_count($content, 'action="'.route('locale.update').'"'));

        // A cashier still cannot refund or cancel a subscription directly.
        $this->actingAs($this->cashier)->post(route('payments.refunds.store', $h['paid']), ['amount' => '1.00', 'reason' => 'x'])->assertForbidden();
        $this->actingAs($this->cashier)->post(route('subscriptions.cancel', $h['current']), ['reason' => 'x'])->assertForbidden();
        $this->assertSame(1, Refund::count());
    }

    public function test_query_count_does_not_grow_with_the_number_of_invoices(): void
    {
        $count = function (User $user): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->show($user)->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $this->seedHistory();
        $few = [$count($this->admin), $count($this->cashier)];

        for ($i = 0; $i < 20; $i++) {
            $this->seedHistory();
        }
        $many = [$count($this->admin), $count($this->cashier)];

        // Never more (an eager load is skipped when a page has no ids for it,
        // e.g. no cancelled subscription on the first page, so it can be one less).
        $this->assertLessThanOrEqual($few[0], $many[0]);
        $this->assertLessThanOrEqual($few[1], $many[1]);
        $this->assertLessThanOrEqual(24, max($few));
    }

    public function test_long_histories_are_paginated(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->seedHistory();
        }

        $response = $this->show()->assertOk();
        $this->assertSame(MemberProfileService::PAYMENTS_PER_PAGE, $response->viewData('payments')->count());
        $this->assertSame(32, $response->viewData('payments')->total());
        $this->assertSame(MemberProfileService::SUBSCRIPTIONS_PER_PAGE, $response->viewData('subscriptions')->count());
        $this->assertSame(MemberProfileService::EVENTS_PER_PAGE, $response->viewData('timeline')->count());
        $this->assertSame(8 * 12, $response->viewData('timeline')->total());

        // Each list keeps the other lists' pages.
        $next = $this->show(null, null, ['subscriptions_page' => 2])->viewData('payments')->nextPageUrl();
        $this->assertStringContainsString('subscriptions_page=2', $next);
    }
}
