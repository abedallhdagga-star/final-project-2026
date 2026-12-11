<?php

namespace Tests\Feature\CashClosing;

use App\Exceptions\BusinessRuleException;
use App\Models\CashClosing;
use App\Models\CashClosingAdjustment;
use App\Models\CashClosingItem;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Services\CashClosingService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * Daily cash closing: what each drawer holds, how days are closed, and that
 * closings are permanent. Times are stored in UTC; business days are
 * Palestine days (Asia/Hebron, UTC+2 in December).
 */
class CashClosingServiceTest extends TestCase
{
    use RefreshDatabase;

    private CashClosingService $service;

    private User $admin;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.business_timezone' => 'Asia/Hebron', 'app.cash_closing_start_date' => '2026-12-01']);
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00')); // 12:00 in Palestine
        $this->service = app(CashClosingService::class);
        $this->admin = User::factory()->admin()->create(['name' => 'المدير']);
        $this->cashier = User::factory()->cashier()->create(['name' => 'الكاشير']);
    }

    private function paid(User $by, string $amount, string $method = 'cash', string $paidAtUtc = '2026-12-10 08:00:00', array $extra = []): Payment
    {
        return Payment::factory()->create(array_merge([
            'status' => 'paid', 'payment_method' => $method, 'amount' => $amount, 'paid_at' => $paidAtUtc, 'paid_by' => $by->id,
        ], $extra));
    }

    private function refund(Payment $payment, User $from, string $amount, ?string $method = 'cash', string $atUtc = '2026-12-10 09:00:00', ?User $by = null): Refund
    {
        return Refund::factory()->for($payment)->create([
            'amount' => $amount, 'refunded_at' => $atUtc, 'refunded_by' => ($by ?? $this->admin)->id,
            'refunded_from_user_id' => $from->id, 'refund_method' => $method,
        ]);
    }

    private function close(User $owner, string $date = '2026-12-10', string $counted = '0', ?User $by = null, ?string $key = null): CashClosing
    {
        return $this->service->close($owner, $by ?? $owner, $date, $counted, null, $key);
    }

    private function assertRefused(string $message, callable $action): void
    {
        try {
            $action();
            $this->fail("Expected: {$message}");
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    // ---- What a drawer holds ------------------------------------------

    public function test_payments_count_for_who_received_them_not_who_issued_the_invoice(): void
    {
        $this->paid($this->cashier, '40.00', extra: ['created_by' => $this->admin->id]);
        $this->paid($this->admin, '15.00', extra: ['created_by' => $this->cashier->id]);

        $cashier = $this->close($this->cashier, counted: '40');
        $admin = $this->close($this->admin, counted: '15');

        $this->assertSame(['40.00', 1, '40.00', '0.00'], [$cashier->cash_paid, $cashier->payments_count, $cashier->expected_cash, $cashier->cash_difference]);
        $this->assertSame(['15.00', 1], [$admin->cash_paid, $admin->payments_count]);
    }

    public function test_unpaid_cancelled_legacy_and_unattributed_payments_are_never_counted(): void
    {
        Payment::factory()->create(['status' => 'unpaid', 'amount' => '11.00', 'paid_by' => null]);
        Payment::factory()->create(['status' => 'cancelled', 'amount' => '12.00', 'cancelled_at' => now(), 'cancelled_by' => $this->cashier->id, 'cancellation_reason' => 'سبب']);
        $this->paid($this->cashier, '13.00', extra: ['status' => 'refunded']); // legacy status
        $this->paid($this->cashier, '14.00', extra: ['paid_at' => null]); // paid without a date
        $this->paid($this->cashier, '15.00', extra: ['paid_by' => null]); // before actors were recorded
        $this->paid($this->cashier, '16.00', paidAtUtc: '2026-11-30 21:00:00'); // 30 Nov 23:00 Cairo, before the start date
        $counted = $this->paid($this->cashier, '17.00');

        $closing = $this->close($this->cashier, counted: '17');

        $this->assertSame([$counted->id], $closing->items()->pluck('payment_id')->all());
        $this->assertSame('17.00', $closing->cash_paid);
    }

    public function test_totals_are_split_by_method_and_summed_exactly_in_cents(): void
    {
        $this->paid($this->cashier, '0.10');
        $this->paid($this->cashier, '0.20');
        $this->paid($this->cashier, '100.00', 'card');
        $this->paid($this->cashier, '55.55', 'transfer');

        $closing = $this->close($this->cashier, counted: '0.25');

        $this->assertSame(['0.30', '100.00', '55.55', '0.00'], [$closing->cash_paid, $closing->card_paid, $closing->transfer_paid, $closing->unspecified_paid]);
        $this->assertSame(['0.30', '0.25', '-0.05'], [$closing->expected_cash, $closing->counted_cash, $closing->cash_difference]);
        $this->assertSame(4, $closing->payments_count);
    }

    public function test_a_refund_is_deducted_from_the_drawer_it_left_not_from_who_recorded_it(): void
    {
        $payment = $this->paid($this->cashier, '100.00');
        $this->refund($payment, from: $this->cashier, amount: '30.00', by: $this->admin);

        $cashier = $this->close($this->cashier, counted: '70');
        $admin = $this->close($this->admin);

        $this->assertSame(['100.00', '30.00', '70.00', 1], [$cashier->cash_paid, $cashier->cash_refunded, $cashier->expected_cash, $cashier->refunds_count]);
        $this->assertSame(['0.00', 0], [$admin->cash_refunded, $admin->refunds_count]);
    }

    public function test_the_refund_method_decides_where_it_is_deducted(): void
    {
        $card = $this->paid($this->cashier, '80.00', 'card');
        $this->refund($card, from: $this->cashier, amount: '20.00', method: 'cash'); // card payment, returned in cash

        $closing = $this->close($this->cashier, counted: '0');

        $this->assertSame(['80.00', '0.00', '20.00', '-20.00'], [$closing->card_paid, $closing->card_refunded, $closing->cash_refunded, $closing->expected_cash]);
        $this->assertSame('cash', $closing->items()->whereNotNull('refund_id')->value('method'));
    }

    public function test_old_refunds_are_read_as_their_recorders_drawer_and_the_payment_method_and_never_changed(): void
    {
        $payment = $this->paid($this->cashier, '60.00', 'transfer');
        $legacy = Refund::factory()->for($payment)->create([
            'amount' => '10.00', 'refunded_at' => '2026-12-10 09:00:00', 'refunded_by' => $this->admin->id,
            'refunded_from_user_id' => null, 'refund_method' => null,
        ]);
        $before = $legacy->fresh()->toArray();

        $admin = $this->close($this->admin);
        $cashier = $this->close($this->cashier);

        $this->assertSame(['10.00', 1], [$admin->transfer_refunded, $admin->refunds_count]);
        $this->assertSame(['0.00', 0], [$cashier->transfer_refunded, $cashier->refunds_count]);
        $this->assertSame($before, $legacy->fresh()->toArray());
    }

    // ---- Business days and time zones -----------------------------------

    public function test_a_business_day_is_a_palestine_day_not_a_utc_day(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 23:00:00')); // 11 Dec 01:00 in Palestine
        $before = $this->paid($this->cashier, '1.00', paidAtUtc: '2026-12-09 21:59:59'); // 9 Dec 23:59:59 local
        $nineth = $this->paid($this->cashier, '2.00', paidAtUtc: '2026-12-09 22:00:00'); // 10 Dec 00:00 local
        $tenth = $this->paid($this->cashier, '4.00', paidAtUtc: '2026-12-10 21:59:59'); // 10 Dec 23:59:59 local
        $eleventh = $this->paid($this->cashier, '8.00', paidAtUtc: '2026-12-10 22:00:00'); // 11 Dec 00:00 local

        $ninth = $this->close($this->cashier, '2026-12-09');
        $tenthClosing = $this->close($this->cashier, '2026-12-10');

        $this->assertSame([$before->id], $ninth->items()->pluck('payment_id')->all());
        $this->assertSame([$nineth->id, $tenth->id], $tenthClosing->items()->orderBy('payment_id')->pluck('payment_id')->all());
        $this->assertSame('2026-12-10 22:00:00', $tenthClosing->cutoff_at->toDateTimeString()); // end of the local day, in UTC
        $this->assertSame(1, Payment::whereKey($eleventh->id)->whereDoesntHave('cashClosingItem')->count());
    }

    public function test_a_daylight_saving_day_is_23_hours_long_in_another_time_zone(): void
    {
        // Any named zone works. Cairo moves to summer time on Friday 24 April
        // 2026: that day starts at 01:00 (+3), i.e. 2026-04-23 22:00 UTC.
        config(['app.business_timezone' => 'Africa/Cairo', 'app.cash_closing_start_date' => '2026-04-01']);
        $this->travelTo(Carbon::parse('2026-04-25 09:00:00'));
        $lateEvening = $this->paid($this->cashier, '1.00', paidAtUtc: '2026-04-23 21:30:00'); // 23 Apr 23:30 (+2)
        $firstMinute = $this->paid($this->cashier, '2.00', paidAtUtc: '2026-04-23 22:00:00'); // 24 Apr 01:00 (+3)
        $lastMinute = $this->paid($this->cashier, '4.00', paidAtUtc: '2026-04-24 20:59:59'); // 24 Apr 23:59:59 (+3)

        $this->assertSame([$lateEvening->id], $this->close($this->cashier, '2026-04-23')->items()->pluck('payment_id')->all());
        $closing = $this->close($this->cashier, '2026-04-24');

        $this->assertSame([$firstMinute->id, $lastMinute->id], $closing->items()->orderBy('payment_id')->pluck('payment_id')->all());
        $this->assertSame('2026-04-24 21:00:00', $closing->cutoff_at->toDateTimeString());
    }

    public function test_the_palestine_spring_daylight_saving_day_is_23_hours_long(): void
    {
        // Palestine moves to summer time at 2026-03-28 00:00 UTC (02:00 local
        // becomes 03:00): local 28 March is UTC [03-27 22:00, 03-28 21:00).
        config(['app.cash_closing_start_date' => '2026-03-20']);
        $this->travelTo(Carbon::parse('2026-03-29 09:00:00'));
        $lateEvening = $this->paid($this->cashier, '1.00', paidAtUtc: '2026-03-27 21:59:59'); // 27 Mar 23:59:59 (+2)
        $midnight = $this->paid($this->cashier, '2.00', paidAtUtc: '2026-03-27 22:00:00'); // 28 Mar 00:00 (+2)
        $afterJump = $this->paid($this->cashier, '4.00', paidAtUtc: '2026-03-28 00:00:00'); // 28 Mar 03:00 (+3)
        $lastSecond = $this->paid($this->cashier, '8.00', paidAtUtc: '2026-03-28 20:59:59'); // 28 Mar 23:59:59 (+3)
        $nextDay = $this->paid($this->cashier, '16.00', paidAtUtc: '2026-03-28 21:00:00'); // 29 Mar 00:00 (+3)

        $this->assertSame([$lateEvening->id], $this->close($this->cashier, '2026-03-27')->items()->pluck('payment_id')->all());
        $closing = $this->close($this->cashier, '2026-03-28', '14');

        $this->assertSame([$midnight->id, $afterJump->id, $lastSecond->id], $closing->items()->orderBy('payment_id')->pluck('payment_id')->all());
        $this->assertSame('2026-03-28 21:00:00', $closing->cutoff_at->toDateTimeString());
        $this->assertSame(['14.00', '0.00'], [$closing->expected_cash, $closing->cash_difference]);
        $this->assertSame([$nextDay->id], $this->close($this->cashier, '2026-03-29')->items()->pluck('payment_id')->all());
    }

    public function test_the_palestine_autumn_daylight_saving_day_is_25_hours_long(): void
    {
        // Palestine moves back at 2026-10-23 23:00 UTC (02:00 local becomes
        // 01:00): local 24 October is UTC [10-23 21:00, 10-24 22:00).
        config(['app.cash_closing_start_date' => '2026-10-20']);
        $this->travelTo(Carbon::parse('2026-10-25 09:00:00'));
        $before = $this->paid($this->cashier, '1.00', paidAtUtc: '2026-10-23 20:59:59'); // 23 Oct 23:59:59 (+3)
        $first = $this->paid($this->cashier, '2.00', paidAtUtc: '2026-10-23 21:00:00'); // 24 Oct 00:00 (+3)
        $repeated = $this->paid($this->cashier, '4.00', paidAtUtc: '2026-10-23 23:30:00'); // 24 Oct 01:30 (+2), the repeated hour
        $last = $this->paid($this->cashier, '8.00', paidAtUtc: '2026-10-24 21:59:59'); // 24 Oct 23:59:59 (+2)
        $after = $this->paid($this->cashier, '16.00', paidAtUtc: '2026-10-24 22:00:00'); // 25 Oct 00:00 (+2)

        $this->assertSame([$before->id], $this->close($this->cashier, '2026-10-23')->items()->pluck('payment_id')->all());
        $closing = $this->close($this->cashier, '2026-10-24');

        $this->assertSame([$first->id, $repeated->id, $last->id], $closing->items()->orderBy('payment_id')->pluck('payment_id')->all());
        $this->assertSame('2026-10-24 22:00:00', $closing->cutoff_at->toDateTimeString());
        $this->assertSame([$after->id], $this->close($this->cashier, '2026-10-25')->items()->pluck('payment_id')->all());
    }

    public function test_switching_from_cairo_to_palestine_keeps_old_closings_and_counts_every_operation_once(): void
    {
        // The worst case: the switch happens while the two zones differ by
        // an hour (28 March - 24 April 2026: Cairo +2, Palestine +3).
        config(['app.business_timezone' => 'Africa/Cairo', 'app.cash_closing_start_date' => '2026-03-25']);
        $this->travelTo(Carbon::parse('2026-03-29 09:00:00'));
        $a = $this->paid($this->cashier, '1.00', paidAtUtc: '2026-03-28 21:30:00'); // Cairo 28 Mar 23:30, Palestine 29 Mar 00:30
        $b = $this->paid($this->cashier, '2.00', paidAtUtc: '2026-03-28 22:30:00'); // Cairo 29 Mar 00:30, Palestine 29 Mar 01:30
        $c = $this->paid($this->cashier, '4.00', paidAtUtc: '2026-03-29 21:30:00'); // Cairo 29 Mar 23:30, Palestine 30 Mar 00:30

        $cairoClosing = $this->close($this->cashier, '2026-03-28', '1');
        $before = $cairoClosing->fresh()->toArray();
        $this->assertSame([$a->id], $cairoClosing->items()->pluck('payment_id')->all());
        $this->assertSame('2026-03-28 22:00:00', $cairoClosing->cutoff_at->toDateTimeString()); // Cairo midnight

        config(['app.business_timezone' => 'Asia/Hebron']);
        $this->travelTo(Carbon::parse('2026-03-30 09:00:00'));

        $march29 = $this->close($this->cashier, '2026-03-29', '2');
        $march30 = $this->close($this->cashier, '2026-03-30', '4');

        $this->assertSame([$b->id], $march29->items()->pluck('payment_id')->all());
        $this->assertSame('2026-03-29 21:00:00', $march29->cutoff_at->toDateTimeString()); // Palestine midnight
        $this->assertSame([$c->id], $march30->items()->pluck('payment_id')->all());
        // Every operation in exactly one closing, the old closing unchanged.
        $this->assertSame(3, CashClosingItem::count());
        $this->assertSame([$a->id, $b->id, $c->id], CashClosingItem::orderBy('payment_id')->pluck('payment_id')->all());
        $this->assertEquals($before, $cairoClosing->fresh()->toArray());
        $this->assertSame([0, 0, 0], [$cairoClosing->fresh()->late_count, $march29->late_count, $march30->late_count]);
    }

    public function test_the_start_date_must_be_set_and_earlier_or_future_days_cannot_be_closed(): void
    {
        config(['app.cash_closing_start_date' => null]);
        $this->assertRefused('لم يُحدَّد تاريخ بدء نظام إغلاق الصندوق', fn () => $this->close($this->cashier));

        config(['app.cash_closing_start_date' => '2026-12-01']);
        $this->assertRefused('لا يمكن إغلاق يوم قبل تاريخ بدء نظام إغلاق الصندوق (2026-12-01)', fn () => $this->close($this->cashier, '2026-11-30'));
        $this->assertRefused('لا يمكن إغلاق يوم لم يأتِ بعد.', fn () => $this->close($this->cashier, '2026-12-11'));
        $this->assertRefused('تاريخ يوم العمل غير صالح.', fn () => $this->close($this->cashier, '2026-02-30'));
        $this->assertSame(0, CashClosing::count());
    }

    // ---- Order, repeats and late operations -----------------------------

    public function test_days_are_closed_in_order_and_a_day_without_operations_may_be_closed_or_skipped(): void
    {
        $this->paid($this->cashier, '5.00', paidAtUtc: '2026-12-02 08:00:00');
        $this->paid($this->cashier, '6.00', paidAtUtc: '2026-12-04 08:00:00');

        $this->assertRefused('يجب إغلاق يوم 2026-12-02 أولاً', fn () => $this->close($this->cashier, '2026-12-04'));

        $this->close($this->cashier, '2026-12-02', '5');
        // 3 December had nothing: it can be skipped...
        $this->close($this->cashier, '2026-12-04', '6');
        // ...but not closed afterwards, once a later day is closed.
        $this->assertRefused('لا يمكن إغلاق يوم أقدم من آخر يوم أُغلق لهذا الصندوق (2026-12-04)', fn () => $this->close($this->cashier, '2026-12-03'));

        // A day without operations can be closed, to record the count.
        $empty = $this->close($this->cashier, '2026-12-05', '0');
        $this->assertSame([0, 0, '0.00'], [$empty->payments_count, $empty->refunds_count, $empty->expected_cash]);
    }

    public function test_a_day_is_closed_once_and_a_double_submit_is_recorded_once(): void
    {
        $this->paid($this->cashier, '9.00');
        $this->close($this->cashier, counted: '9', key: 'form-1');

        $this->assertRefused('تمت معالجة هذا الطلب مسبقاً.', fn () => $this->close($this->cashier, counted: '9', key: 'form-1'));
        $this->assertRefused('تم إغلاق صندوق هذا اليوم بالفعل', fn () => $this->close($this->cashier, counted: '9', key: 'form-2'));
        $this->assertRefused('تم إغلاق صندوق هذا اليوم بالفعل', fn () => $this->close($this->cashier, counted: '9', by: $this->admin));
        $this->assertSame([1, 1], [CashClosing::count(), CashClosingItem::count()]);
    }

    public function test_a_payment_recorded_after_closing_moves_to_the_next_closing_flagged_as_late(): void
    {
        $this->paid($this->cashier, '10.00', paidAtUtc: '2026-12-10 07:00:00');
        $first = $this->close($this->cashier, counted: '10'); // at 12:00 local

        $this->travelTo(Carbon::parse('2026-12-10 15:00:00')); // 17:00 local, same day
        $after = $this->paid($this->cashier, '25.00', paidAtUtc: '2026-12-10 15:00:00');

        $this->travelTo(Carbon::parse('2026-12-11 08:00:00'));
        $today = $this->paid($this->cashier, '5.00', paidAtUtc: '2026-12-11 07:00:00');
        $next = $this->close($this->cashier, '2026-12-11', '30');

        $this->assertSame(['10.00', 1], [$first->fresh()->cash_paid, $first->fresh()->payments_count]);
        $this->assertSame(['30.00', 2, 1, '0.00'], [$next->cash_paid, $next->payments_count, $next->late_count, $next->cash_difference]);
        $this->assertTrue((bool) CashClosingItem::where('payment_id', $after->id)->value('is_late'));
        $this->assertFalse((bool) CashClosingItem::where('payment_id', $today->id)->value('is_late'));
    }

    public function test_a_refund_after_closing_goes_to_the_drawers_next_closing_and_the_old_closing_is_unchanged(): void
    {
        $payment = $this->paid($this->cashier, '50.00');
        $first = $this->close($this->cashier, counted: '50');
        $before = $first->fresh()->toArray();

        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));
        $refund = $this->refund($payment, from: $this->cashier, amount: '20.00', atUtc: '2026-12-11 09:00:00');
        $next = $this->close($this->cashier, '2026-12-11', '0');

        $this->assertSame($before, $first->fresh()->toArray());
        $this->assertSame(['20.00', '-20.00', '20.00'], [$next->cash_refunded, $next->expected_cash, $next->cash_difference]);
        $this->assertSame($next->id, CashClosingItem::where('refund_id', $refund->id)->value('cash_closing_id'));
    }

    // ---- Who closes ------------------------------------------------------

    public function test_an_admin_closes_on_behalf_and_a_cashier_cannot_close_another_drawer(): void
    {
        $this->paid($this->cashier, '12.00');

        $this->assertRefused('لا تملك صلاحية إغلاق صندوق موظف آخر.', fn () => $this->close($this->admin, by: $this->cashier));

        $closing = $this->close($this->cashier, counted: '12', by: $this->admin);
        $this->assertSame([$this->cashier->id, $this->admin->id], [$closing->user_id, $closing->closed_by]);

        // A deactivated cashier's drawer can still be closed by an admin.
        $other = User::factory()->cashier()->inactive()->create();
        $this->paid($other, '3.00');
        $this->assertSame('3.00', $this->close($other, counted: '3', by: $this->admin)->cash_paid);
    }

    /**
     * The acting account as the request loaded it, then changed in the
     * database (by another admin) before the service runs: the service must
     * re-read it on the locked row and refuse.
     */
    private function staleAfter(User $user, array $change): User
    {
        $stale = User::findOrFail($user->id);
        DB::table('users')->where('id', $user->id)->update($change);

        return $stale;
    }

    public function test_the_closer_is_rechecked_inside_the_transaction(): void
    {
        $this->paid($this->cashier, '12.00');
        $otherAdmin = User::factory()->admin()->create();

        // The owner closing their own drawer, deactivated meanwhile.
        $this->assertRefused('لم تعد تملك صلاحية إغلاق الصندوق، فحسابك معطّل.', fn () => $this->close($this->cashier, by: $this->staleAfter($this->cashier, ['is_active' => false])));
        DB::table('users')->where('id', $this->cashier->id)->update(['is_active' => true]);

        // An admin closing for someone else, demoted or deactivated meanwhile.
        $this->assertRefused('لم تعد تملك صلاحية إغلاق صندوق موظف آخر.', fn () => $this->close($this->cashier, by: $this->staleAfter($otherAdmin, ['role' => 'cashier'])));
        DB::table('users')->where('id', $otherAdmin->id)->update(['role' => 'admin']);
        $this->assertRefused('لم تعد تملك صلاحية إغلاق الصندوق، فحسابك معطّل.', fn () => $this->close($this->cashier, by: $this->staleAfter($otherAdmin, ['is_active' => false])));

        $this->assertSame(0, CashClosing::count());

        // A demoted admin may still close their own drawer (cashiers can).
        $this->assertSame($this->admin->id, $this->close($this->admin, by: $this->staleAfter($this->admin, ['role' => 'cashier']))->closed_by);
        DB::table('users')->where('id', $this->admin->id)->update(['role' => 'admin']);

        // And an active admin still closes a drawer whose owner was deactivated meanwhile.
        $owner = $this->staleAfter($this->cashier, ['is_active' => false]);
        $this->assertSame('12.00', $this->close($owner, counted: '12', by: $this->admin)->cash_paid);
    }

    public function test_the_approver_and_the_corrector_are_rechecked_inside_the_transaction(): void
    {
        $closing = $this->close($this->cashier);
        $otherAdmin = User::factory()->admin()->create();

        foreach ([['is_active' => false], ['role' => 'cashier']] as $change) {
            $this->assertRefused('لم تعد تملك صلاحية اعتماد الإغلاق.', fn () => $this->service->approve($closing, $this->staleAfter($otherAdmin, $change)));
            DB::table('users')->where('id', $otherAdmin->id)->update(['is_active' => true, 'role' => 'admin']);

            $this->assertRefused('لم تعد تملك صلاحية إضافة قيد تصحيح.', fn () => $this->service->addAdjustment($closing, $this->staleAfter($otherAdmin, $change), '1.00', 'سبب'));
            DB::table('users')->where('id', $otherAdmin->id)->update(['is_active' => true, 'role' => 'admin']);
        }

        $this->assertSame([CashClosing::STATUS_SUBMITTED, null, 0], [$closing->fresh()->status, $closing->fresh()->approved_by, CashClosingAdjustment::count()]);
    }

    // ---- Approval, corrections and protection ----------------------------

    // Owner's rule for approving an admin's own closing.

    public function test_an_admin_cannot_approve_their_own_closing_while_another_active_admin_exists(): void
    {
        $other = User::factory()->admin()->create();
        $closing = $this->close($this->admin);

        $this->assertRefused(CashClosingService::SELF_APPROVAL_REFUSED, fn () => $this->service->approve($closing, $this->admin));
        $this->assertSame([CashClosing::STATUS_SUBMITTED, null, null], [$closing->fresh()->status, $closing->fresh()->approved_by, $closing->fresh()->approved_at]);

        // The other active admin approves it, once.
        $approved = $this->service->approve($closing, $other);
        $this->assertSame([CashClosing::STATUS_APPROVED, $other->id], [$approved->status, $approved->approved_by]);
        $this->assertRefused('هذا الإغلاق معتمد بالفعل.', fn () => $this->service->approve($closing, $other));
        $this->assertRefused('هذا الإغلاق معتمد بالفعل.', fn () => $this->service->approve($closing, $this->admin));
    }

    public function test_the_only_active_admin_approves_their_own_closing(): void
    {
        // Other admins that are deactivated, or admins demoted to cashier, don't count.
        User::factory()->admin()->inactive()->create();
        $demoted = User::factory()->admin()->create();
        DB::table('users')->where('id', $demoted->id)->update(['role' => 'cashier']);
        $closing = $this->close($this->admin);

        $approved = $this->service->approve($closing, $this->admin);

        $this->assertSame([CashClosing::STATUS_APPROVED, $this->admin->id], [$approved->status, $approved->approved_by]);
    }

    public function test_the_rule_reads_the_admins_as_they_are_now_not_as_loaded(): void
    {
        $other = User::factory()->admin()->create();
        $closing = $this->close($this->admin);

        // The other admin was deactivated after this request loaded its data:
        // the owner is now the only active admin and may approve.
        DB::table('users')->where('id', $other->id)->update(['is_active' => false]);
        $this->assertSame(CashClosing::STATUS_APPROVED, $this->service->approve($closing, $this->admin)->status);

        // And the reverse: reactivated meanwhile, so self-approval is refused.
        $this->travel(1)->days();
        $next = $this->close($this->admin, '2026-12-11');
        DB::table('users')->where('id', $other->id)->update(['is_active' => true]);
        $this->assertRefused(CashClosingService::SELF_APPROVAL_REFUSED, fn () => $this->service->approve($next, $this->admin));
    }

    public function test_any_active_admin_approves_a_cashiers_closing_and_inactive_or_demoted_admins_cannot(): void
    {
        $other = User::factory()->admin()->create();
        $first = $this->close($this->cashier);
        $this->assertSame($this->admin->id, $this->service->approve($first, $this->admin)->approved_by);

        $this->travel(1)->days();
        $second = $this->close($this->cashier, '2026-12-11');
        $this->assertSame($other->id, $this->service->approve($second, $other)->approved_by);

        $this->travel(1)->days();
        $third = $this->close($this->cashier, '2026-12-12');
        $inactive = User::factory()->admin()->inactive()->create();
        $demoted = User::factory()->admin()->create();
        DB::table('users')->where('id', $demoted->id)->update(['role' => 'cashier']);
        $this->assertRefused('اعتماد الإغلاق للمدير فقط.', fn () => $this->service->approve($third, $inactive));
        $this->assertRefused('اعتماد الإغلاق للمدير فقط.', fn () => $this->service->approve($third, $demoted->fresh()));
        $this->assertSame(CashClosing::STATUS_SUBMITTED, $third->fresh()->status);
    }

    public function test_approval_happens_once_and_corrections_are_separate_rows(): void
    {
        $this->paid($this->cashier, '100.00');
        $closing = $this->close($this->cashier, counted: '90');

        $this->assertRefused('اعتماد الإغلاق للمدير فقط.', fn () => $this->service->approve($closing, $this->cashier));
        $approved = $this->service->approve($closing, $this->admin);
        $this->assertSame(['approved', $this->admin->id], [$approved->status, $approved->approved_by]);
        $this->assertRefused('هذا الإغلاق معتمد بالفعل.', fn () => $this->service->approve($closing, $this->admin));

        $this->assertRefused('يجب ألا يكون مبلغ التصحيح صفراً.', fn () => $this->service->addAdjustment($closing, $this->admin, '0', 'سبب'));
        $this->assertRefused('إضافة قيد تصحيح للمدير فقط.', fn () => $this->service->addAdjustment($closing, $this->cashier, '10', 'سبب'));
        $this->service->addAdjustment($closing, $this->admin, '10.00', 'وُجد المبلغ في الخزنة');

        $this->assertSame('-10.00', $closing->fresh()->cash_difference); // unchanged
        $this->assertSame(0, CashClosingService::adjustedDifferenceCents($closing->fresh(), 1000));
    }

    public function test_closings_items_and_corrections_cannot_be_changed_or_deleted(): void
    {
        $payment = $this->paid($this->cashier, '20.00');
        $closing = $this->close($this->cashier, counted: '20');
        $adjustment = $this->service->addAdjustment($closing, $this->admin, '-1.00', 'سبب');
        $item = CashClosingItem::sole();

        foreach ([
            fn () => $closing->fresh()->forceFill(['counted_cash' => '25.00'])->save(),
            fn () => $closing->fresh()->forceFill(['status' => 'approved', 'cash_paid' => '0'])->save(),
            fn () => $closing->fresh()->delete(),
            fn () => $item->forceFill(['amount' => '1.00'])->save(),
            fn () => $item->delete(),
            fn () => $adjustment->forceFill(['amount' => '5.00'])->save(),
            fn () => $adjustment->delete(),
        ] as $change) {
            try {
                $change();
                $this->fail('A cash closing record was changed.');
            } catch (LogicException) {
            }
        }

        foreach (['cash_closings' => $closing->id, 'cash_closing_items' => $item->id, 'cash_closing_adjustments' => $adjustment->id] as $table => $id) {
            try {
                DB::transaction(fn () => DB::table($table)->where('id', $id)->delete());
                $this->fail("The database deleted a row of {$table}.");
            } catch (QueryException $e) {
                $this->assertStringContainsString('kept permanently', $e->getMessage());
            }
        }

        // The database itself refuses to count a payment in a second closing.
        try {
            DB::transaction(fn () => DB::table('cash_closing_items')->insert([
                'cash_closing_id' => $closing->id, 'kind' => 'payment', 'payment_id' => $payment->id,
                'amount' => '20.00', 'occurred_at' => now(), 'is_late' => false,
            ]));
            $this->fail('A payment was counted twice.');
        } catch (QueryException) {
        }

        $this->assertSame([1, 1, 1], [CashClosing::count(), CashClosingItem::count(), CashClosingAdjustment::count()]);
        $this->assertSame('20.00', $closing->fresh()->counted_cash);
    }

    public function test_closing_changes_no_payment_or_refund(): void
    {
        $payment = $this->paid($this->cashier, '40.00');
        $refund = $this->refund($payment, from: $this->cashier, amount: '5.00');
        $before = [$payment->fresh()->toArray(), $refund->fresh()->toArray()];

        $this->close($this->cashier, counted: '35');

        $this->assertSame($before, [$payment->fresh()->toArray(), $refund->fresh()->toArray()]);
    }
}
