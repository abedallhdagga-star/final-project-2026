<?php

namespace Tests\Feature\Receipts;

use App\Models\Payment;

/**
 * What a payment and a refund receipt show: every field, local times in
 * Palestine, exact cents, refunds up to each receipt, and old records
 * shown as "غير مسجّل" instead of guessed values.
 */
class ReceiptContentTest extends ReceiptTestCase
{
    public function test_a_payment_receipt_shows_every_field(): void
    {
        $payment = $this->paidPayment();

        $this->actingAs($this->cashier)->get(route('receipts.payment', $payment))
            ->assertOk()
            ->assertSee('<html lang="ar" dir="rtl">', false)
            ->assertSee('الشركة العقارية')
            ->assertSee('إيصال دفع')
            ->assertSee(sprintf('P-%06d', $payment->id))
            ->assertSee('ليلى حسن')
            ->assertSee(sprintf('#%06d', $this->member->id))
            ->assertSee('رسوم اشتراك: الباقة الشهرية')
            ->assertSee('30 يوم')
            ->assertSee('150.00')
            ->assertSee('₪ شيكل')
            ->assertSee('نقداً')
            // 12:05 UTC on 1 December is 14:05 in Palestine (winter, +02:00).
            ->assertSee('2026-12-01 14:05')
            ->assertSee('بتوقيت فلسطين')
            ->assertSee('الكاشير رامي')
            ->assertDontSee('layla@example.test')
            ->assertDontSee('0597654321')
            ->assertDontSee('سجل قديم ناقص');
    }

    public function test_summer_time_and_a_local_date_after_utc_midnight(): void
    {
        // 22:30 UTC on 1 July is 01:30 on 2 July in Palestine (summer, +03:00).
        $payment = $this->paidPayment(['paid_at' => '2026-07-01 22:30:00']);

        $this->actingAs($this->admin)->get(route('receipts.payment', $payment))
            ->assertOk()
            ->assertSee('2026-07-02 01:30')
            ->assertDontSee('2026-07-01 22:30');
    }

    public function test_the_description_is_the_one_saved_on_the_invoice_even_after_the_plan_is_renamed(): void
    {
        $payment = $this->paidPayment();
        $this->plan->update(['name' => 'اسم جديد للباقة']);

        $this->actingAs($this->admin)->get(route('receipts.payment', $payment))
            ->assertOk()
            ->assertSee('رسوم اشتراك: الباقة الشهرية')
            ->assertDontSee('اسم جديد للباقة');
    }

    public function test_an_invoice_without_a_description_or_duration_shows_a_dash(): void
    {
        $payment = Payment::factory()->for($this->member)->create([
            'status' => 'paid', 'amount' => '10.00', 'payment_method' => 'card', 'paid_at' => '2026-12-01 10:00:00', 'notes' => null,
        ]);

        $this->actingAs($this->admin)->get(route('receipts.payment', $payment))
            ->assertOk()
            ->assertSee('بطاقة')
            ->assertSeeInOrder(['البيان', '-', 'المدة', '-']);
    }

    public function test_an_old_paid_invoice_without_time_actor_or_method_is_shown_as_not_recorded(): void
    {
        $payment = $this->paidPayment(['paid_at' => null, 'paid_by' => null, 'created_by' => null, 'payment_method' => null]);

        $this->actingAs($this->admin)->get(route('receipts.payment', $payment))
            ->assertOk()
            ->assertSee('سجل قديم ناقص')
            ->assertSeeInOrder(['طريقة الدفع', 'غير مسجّل', 'وقت السداد', 'غير مسجّل', 'سجّل السداد', 'غير مسجّل']);
    }

    public function test_a_refunded_payment_receipt_lists_the_refunds_and_totals_only_for_admins(): void
    {
        $payment = $this->paidPayment();
        $first = $this->refundOf($payment, ['amount' => '0.10']);
        $second = $this->refundOf($payment, ['amount' => '0.20', 'refunded_at' => '2026-12-06 10:00:00']);

        $this->actingAs($this->admin)->get(route('receipts.payment', $payment))
            ->assertOk()
            ->assertSee('أُجري على هذه الدفعة استرداد')
            ->assertSee(sprintf('R-%06d', $first->id))
            ->assertSee(sprintf('R-%06d', $second->id))
            ->assertSee('إجمالي المسترد')
            ->assertSee('0.30')
            ->assertSee('149.70');

        // Cashiers see that refunds exist and their numbers, not the totals.
        $this->actingAs($this->cashier)->get(route('receipts.payment', $payment))
            ->assertOk()
            ->assertSee('أُجري على هذه الدفعة استرداد')
            ->assertSee(sprintf('R-%06d', $first->id))
            ->assertDontSee('إجمالي المسترد')
            ->assertDontSee('149.70')
            ->assertDontSee('خدمة لم تقدم');
    }

    public function test_a_refund_receipt_shows_every_field(): void
    {
        $payment = $this->paidPayment();
        $refund = $this->refundOf($payment, ['refund_method' => 'transfer']);

        $this->actingAs($this->admin)->get(route('receipts.refund', $refund))
            ->assertOk()
            ->assertSee('الشركة العقارية')
            ->assertSee('إيصال استرداد')
            ->assertSee(sprintf('R-%06d', $refund->id))
            ->assertSee(sprintf('P-%06d', $payment->id))
            ->assertSee('ليلى حسن')
            ->assertSee(sprintf('#%06d', $this->member->id))
            ->assertSee('رسوم اشتراك: الباقة الشهرية')
            ->assertSeeInOrder(['مبلغ الدفعة الأصلية', '150.00', '₪ شيكل'])
            ->assertSeeInOrder(['طريقة الدفع الأصلية', 'نقداً'])
            ->assertSeeInOrder(['مبلغ هذا الاسترداد', '50.00', '₪ شيكل'])
            ->assertSeeInOrder(['نوع الاسترداد', 'جزئي'])
            ->assertSeeInOrder(['المتبقي من الدفعة بعده', '100.00'])
            ->assertSeeInOrder(['وسيلة الاسترداد', 'تحويل بنكي'])
            ->assertSeeInOrder(['من صندوق', 'الكاشير رامي'])
            ->assertSeeInOrder(['سجّل الاسترداد', 'المدير سامي'])
            // 16:20 UTC on 5 December is 18:20 in Palestine.
            ->assertSeeInOrder(['وقت الاسترداد', '2026-12-05 18:20'])
            ->assertSeeInOrder(['سبب الاسترداد', 'خدمة لم تقدم']);
    }

    public function test_each_refund_receipt_shows_the_totals_up_to_itself_and_reprints_the_same(): void
    {
        $payment = $this->paidPayment(['amount' => '0.30']);
        $first = $this->refundOf($payment, ['amount' => '0.10', 'refunded_at' => '2026-12-05 10:00:00']);
        // Same time as the first: the id breaks the tie.
        $second = $this->refundOf($payment, ['amount' => '0.10', 'refunded_at' => '2026-12-05 10:00:00']);

        $this->actingAs($this->admin)->get(route('receipts.refund', $first))->assertOk()
            ->assertSeeInOrder(['نوع الاسترداد', 'جزئي', 'إجمالي المسترد حتى هذا الاسترداد', '0.10', 'المتبقي من الدفعة بعده', '0.20']);

        $this->actingAs($this->admin)->get(route('receipts.refund', $second))->assertOk()
            ->assertSeeInOrder(['نوع الاسترداد', 'جزئي', 'إجمالي المسترد حتى هذا الاسترداد', '0.20', 'المتبقي من الدفعة بعده', '0.10']);

        $third = $this->refundOf($payment, ['amount' => '0.10', 'refunded_at' => '2026-12-06 10:00:00']);
        $this->actingAs($this->admin)->get(route('receipts.refund', $third))->assertOk()
            ->assertSeeInOrder(['نوع الاسترداد', 'كامل', 'إجمالي المسترد حتى هذا الاسترداد', '0.30', 'المتبقي من الدفعة بعده', '0.00']);

        // A later refund does not change an earlier receipt.
        $this->actingAs($this->admin)->get(route('receipts.refund', $first))->assertOk()
            ->assertSeeInOrder(['نوع الاسترداد', 'جزئي', 'إجمالي المسترد حتى هذا الاسترداد', '0.10', 'المتبقي من الدفعة بعده', '0.20']);
    }

    public function test_a_single_full_refund_is_marked_full(): void
    {
        $refund = $this->refundOf($this->paidPayment(), ['amount' => '150.00']);

        $this->actingAs($this->admin)->get(route('receipts.refund', $refund))->assertOk()
            ->assertSeeInOrder(['نوع الاسترداد', 'كامل']);
    }

    public function test_an_old_refund_without_drawer_or_method_is_not_given_the_payments_method(): void
    {
        $payment = $this->paidPayment(['payment_method' => 'card']);
        $refund = $this->refundOf($payment, ['refunded_from_user_id' => null, 'refund_method' => null]);

        $content = $this->actingAs($this->admin)->get(route('receipts.refund', $refund))->assertOk()
            ->assertSeeInOrder(['وسيلة الاسترداد', 'غير مسجّل (استرداد قديم)'])
            ->assertSeeInOrder(['من صندوق', 'غير مسجّل (استرداد قديم)'])
            ->getContent();

        // "بطاقة" appears once, for the original payment's method only.
        $this->assertSame(1, substr_count($content, 'بطاقة'));
    }

    public function test_names_and_reasons_are_escaped(): void
    {
        $this->member->update(['name' => '<script>alert(1)</script>']);
        $refund = $this->refundOf($this->paidPayment(), ['reason' => '<img src=x onerror=alert(2)>']);

        $content = $this->actingAs($this->admin)->get(route('receipts.refund', $refund))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $content);
        $this->assertStringNotContainsString('<img src=x', $content);
        $this->assertStringContainsString('&lt;script&gt;', $content);
    }

    public function test_a4_is_the_default_and_thermal_is_offered(): void
    {
        $payment = $this->paidPayment();

        $this->actingAs($this->admin)->get(route('receipts.payment', $payment))->assertOk()
            ->assertSee('class="format-a4"', false)
            ->assertSee('size: A4', false);

        $this->actingAs($this->admin)->get(route('receipts.payment', [$payment, 'format' => 'thermal']))->assertOk()
            ->assertSee('class="format-thermal"', false)
            ->assertDontSee('size: A4', false);

        // Anything else means A4.
        $this->actingAs($this->admin)->get(route('receipts.payment', [$payment, 'format' => '<x>']))->assertOk()
            ->assertSee('class="format-a4"', false);
    }

    public function test_the_controls_are_hidden_when_printing_and_nothing_prints_by_itself(): void
    {
        $content = $this->actingAs($this->admin)->get(route('receipts.payment', $this->paidPayment()))->assertOk()->getContent();

        $this->assertStringContainsString('class="toolbar no-print"', $content);
        $this->assertStringContainsString('@media print', $content);
        $this->assertStringContainsString('.no-print { display: none !important; }', $content);
        $this->assertStringContainsString('onclick="window.print()"', $content);
        // window.print() appears only on the button: no automatic printing.
        $this->assertSame(1, substr_count($content, 'window.print()'));
        // No site menu.
        $this->assertStringNotContainsString('class="topbar"', $content);
    }

    public function test_the_business_name_and_currency_come_from_the_settings(): void
    {
        config(['app.receipt_business_name' => 'اسم آخر', 'app.currency' => 'USD']);

        $this->actingAs($this->admin)->get(route('receipts.payment', $this->paidPayment()))->assertOk()
            ->assertSee('اسم آخر')
            ->assertDontSee('الشركة العقارية')
            // An unknown currency is shown by its code, never as shekels.
            ->assertSee('USD')
            ->assertDontSee('₪');
    }
}
