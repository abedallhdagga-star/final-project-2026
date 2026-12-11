<?php

namespace Tests\Feature\Receipts;

use App\Models\Discount;
use App\Models\Payment;
use App\Models\PaymentDiscount;
use App\Services\DiscountService;
use App\Services\ReceiptService;
use Illuminate\Support\Facades\DB;

/**
 * Discounts on printed receipts (phase 11-3): the invoice's own snapshot,
 * never the catalogue; no staff note or actor; invoices without a
 * discount print exactly as before.
 */
class ReceiptDiscountTest extends ReceiptTestCase
{
    private const DISCOUNT_LABELS = ['السعر الأصلي', 'قيمة الخصم', 'الصافي المستحق والمدفوع', 'صافي المبلغ المدفوع', 'تعذّر عرض تفاصيل الخصم'];

    private function assertNoDiscountDetails(string $content): void
    {
        foreach (self::DISCOUNT_LABELS as $label) {
            $this->assertStringNotContainsString($label, $content);
        }
        $this->assertStringNotContainsString('<th>الخصم</th>', $content);
    }

    public function test_a_percent_discount_shows_the_list_price_the_discount_and_the_net(): void
    {
        $payment = $this->discountedPayment();

        foreach ([$this->admin, $this->cashier] as $user) {
            foreach (['a4', 'thermal'] as $format) {
                $this->actingAs($user)->get(route('receipts.payment', [$payment, 'format' => $format]))
                    ->assertOk()
                    ->assertSee('الشركة العقارية')
                    ->assertSeeInOrder([
                        'المدة', '30 يوم',
                        'السعر الأصلي', '150.00', '₪ شيكل',
                        'الخصم', 'خصم الطلاب', '10%',
                        'قيمة الخصم', '15.00', '₪ شيكل',
                        'الصافي المستحق والمدفوع', '135.00', '₪ شيكل',
                        'طريقة الدفع',
                    ])
                    ->assertDontSee('المبلغ المدفوع</th>', false)
                    ->assertDontSee('-15.00')
                    ->assertDontSee('ملاحظة داخلية سرية')
                    ->assertDontSee('تعذّر عرض تفاصيل الخصم');
            }
        }
    }

    public function test_a_fixed_discount_shows_its_amount_and_a_rounded_one_its_snapshot(): void
    {
        $fixed = $this->discountedPayment(['name' => 'ولاء', 'type' => 'fixed', 'percent_bp' => null, 'fixed_amount' => '20.00', 'list_amount' => '150.00', 'discount_amount' => '20.00', 'net_amount' => '130.00']);
        $this->actingAs($this->cashier)->get(route('receipts.payment', $fixed))->assertOk()
            ->assertSeeInOrder(['السعر الأصلي', '150.00', 'الخصم', 'ولاء', '20.00 ₪ شيكل', 'قيمة الخصم', '20.00', 'الصافي المستحق والمدفوع', '130.00']);

        // 15% of 33.33 = 4.9995, stored as 5.00 when issued: printed as stored.
        $rounded = $this->discountedPayment(['name' => 'تقريب', 'percent_bp' => 1500, 'list_amount' => '33.33', 'discount_amount' => '5.00', 'net_amount' => '28.33']);
        $this->actingAs($this->cashier)->get(route('receipts.payment', $rounded))->assertOk()
            ->assertSeeInOrder(['33.33', 'تقريب', '15%', '5.00', '28.33']);
    }

    public function test_invoices_without_a_discount_print_as_before(): void
    {
        $new = $this->paidPayment();
        $old = $this->paidPayment(['paid_at' => null, 'paid_by' => null, 'created_by' => null, 'notes' => null, 'duration_days' => null]);
        $refund = $this->refundOf($new);

        foreach ([$new, $old] as $payment) {
            $content = $this->actingAs($this->admin)->get(route('receipts.payment', $payment))->assertOk()
                ->assertSeeInOrder(['المبلغ المدفوع', '150.00', '₪ شيكل'])->getContent();
            $this->assertNoDiscountDetails($content);
        }

        $content = $this->actingAs($this->admin)->get(route('receipts.refund', $refund))->assertOk()
            ->assertSeeInOrder(['مبلغ الدفعة الأصلية', '150.00'])->getContent();
        $this->assertNoDiscountDetails($content);
    }

    public function test_the_receipt_keeps_the_snapshot_after_the_catalogue_discount_changes(): void
    {
        $payment = $this->discountedPayment();
        $discount = Discount::sole();

        app(DiscountService::class)->updateDiscount($discount, ['name' => 'اسم جديد في الكتالوج', 'type' => 'percent', 'percent' => '10'], $this->admin);
        app(DiscountService::class)->setActive($discount, false, $this->admin);

        $this->actingAs($this->admin)->get(route('receipts.payment', $payment))->assertOk()
            ->assertSee('خصم الطلاب')
            ->assertDontSee('اسم جديد في الكتالوج');
    }

    public function test_no_staff_note_or_actor_and_the_name_is_escaped(): void
    {
        $payment = $this->discountedPayment(['name' => '<script>alert(1)</script>'], ['paid_by' => $this->admin->id]);
        $refund = $this->refundOf($payment, ['refunded_from_user_id' => $this->admin->id]);

        foreach ([route('receipts.payment', $payment), route('receipts.refund', $refund)] as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk()
                ->assertDontSee('<script>alert(1)</script>', false)
                ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
                ->assertDontSee('ملاحظة داخلية سرية')
                // The cashier applied the discount; no other row names them here.
                ->assertDontSee('الكاشير رامي');
        }
    }

    public function test_a_refund_receipt_of_a_discounted_payment(): void
    {
        $payment = $this->discountedPayment();
        $refund = $this->refundOf($payment, ['amount' => '35.00']);

        $this->actingAs($this->admin)->get(route('receipts.refund', $refund))->assertOk()
            ->assertSeeInOrder([
                'البيان الأصلي',
                'السعر الأصلي', '150.00',
                'الخصم', 'خصم الطلاب', '10%',
                'قيمة الخصم', '15.00',
                'صافي المبلغ المدفوع', '135.00',
                'طريقة الدفع الأصلية',
                'مبلغ هذا الاسترداد', '35.00',
                'نوع الاسترداد', 'جزئي',
                'إجمالي المسترد حتى هذا الاسترداد', '35.00',
                'المتبقي من الدفعة بعده', '100.00',
            ])
            ->assertDontSee('مبلغ الدفعة الأصلية')
            ->assertDontSee('الصافي المستحق والمدفوع')
            ->assertDontSee('ملاحظة داخلية سرية');
    }

    public function test_multiple_refunds_of_a_discounted_payment_reprint_their_own_totals(): void
    {
        $payment = $this->discountedPayment();
        // Two refunds at the same instant: ordered by id, so each total is fixed.
        $first = $this->refundOf($payment, ['amount' => '35.00', 'refunded_at' => '2026-12-05 16:20:00']);
        $second = $this->refundOf($payment, ['amount' => '50.00', 'refunded_at' => '2026-12-05 16:20:00']);
        $receipt = fn ($refund) => $this->actingAs($this->admin)->get(route('receipts.refund', $refund))->assertOk();

        $firstBefore = $receipt($first)->getContent();
        $receipt($second)->assertSeeInOrder(['نوع الاسترداد', 'جزئي', 'إجمالي المسترد حتى هذا الاسترداد', '85.00', 'المتبقي من الدفعة بعده', '50.00']);

        // A later refund that uses up the net (not the list price) is full.
        $last = $this->refundOf($payment, ['amount' => '50.00', 'refunded_at' => '2026-12-07 09:00:00']);
        $receipt($last)->assertSeeInOrder(['صافي المبلغ المدفوع', '135.00', 'نوع الاسترداد', 'كامل', 'إجمالي المسترد حتى هذا الاسترداد', '135.00', 'المتبقي من الدفعة بعده', '0.00']);

        // Reprinting the first receipt later gives the same figures.
        $receipt($first)->assertSeeInOrder(['نوع الاسترداد', 'جزئي', 'إجمالي المسترد حتى هذا الاسترداد', '35.00', 'المتبقي من الدفعة بعده', '100.00']);
        $strip = fn (string $html) => preg_replace('/طُبع في <span class="ltr">[^<]*<\/span>/u', '', $html);
        $this->assertSame($strip($firstBefore), $strip($receipt($first)->getContent()));

        // The payment receipt: totals from the net, for admins only.
        $this->actingAs($this->admin)->get(route('receipts.payment', $payment))->assertOk()
            ->assertSeeInOrder(['الصافي المستحق والمدفوع', '135.00', 'إجمالي المسترد', '135.00', 'المتبقي', '0.00']);
        $this->actingAs($this->cashier)->get(route('receipts.payment', $payment))->assertOk()
            ->assertSee('الصافي المستحق والمدفوع')
            ->assertDontSee('إجمالي المسترد');
    }

    public function test_a_snapshot_that_does_not_match_the_invoice_shows_only_the_amount_with_a_neutral_notice(): void
    {
        // The database refuses such a snapshot, so it is built in memory.
        $payment = $this->paidPayment(['amount' => '135.00']);
        $refund = $this->refundOf($payment);
        $bad = (new PaymentDiscount)->forceFill([
            'name' => 'خصم الطلاب', 'type' => 'percent', 'percent_bp' => 1000, 'fixed_amount' => null,
            'list_amount' => '150.00', 'discount_amount' => '15.00', 'net_amount' => '140.00',
        ]);
        $service = app(ReceiptService::class);

        foreach ([
            fn () => $payment->setRelation('discount', $bad),
            fn () => $payment->setRelation('discount', (clone $bad)->forceFill(['net_amount' => '135.00', 'list_amount' => '151.00'])),
        ] as $break) {
            $break();
            $data = $service->payment($payment);
            $this->assertSame([null, true], [$data['discount'], $data['discount_mismatch']]);

            $html = view('receipts.payment', $data + ['format' => 'a4', 'showRefundTotals' => true])->render();
            $this->assertStringContainsString('تعذّر عرض تفاصيل الخصم لهذه الفاتورة', $html);
            $this->assertStringContainsString('المبلغ المدفوع', $html);
            $this->assertStringContainsString('135.00', $html);
            foreach (['السعر الأصلي', 'قيمة الخصم', 'خصم الطلاب', '150.00', '140.00', '151.00'] as $hidden) {
                $this->assertStringNotContainsString($hidden, $html);
            }
        }

        $refund->setRelation('payment', $payment->fresh()->setRelation('discount', $bad));
        $data = $service->refund($refund);
        $this->assertSame([null, true], [$data['discount'], $data['discount_mismatch']]);
        $html = view('receipts.refund', $data + ['format' => 'a4'])->render();
        $this->assertStringContainsString('تعذّر عرض تفاصيل الخصم لهذه الدفعة', $html);
        $this->assertStringContainsString('مبلغ الدفعة الأصلية', $html);
        foreach (['السعر الأصلي', 'خصم الطلاب', '140.00'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html);
        }
    }

    public function test_access_is_unchanged_for_discounted_invoices(): void
    {
        $payment = $this->discountedPayment();
        $refund = $this->refundOf($payment);

        $this->actingAs($this->cashier)->get(route('receipts.payment', $payment))->assertOk();
        $this->actingAs($this->cashier)->get(route('receipts.refund', $refund))->assertForbidden();
        $this->actingAs($this->admin)->get(route('receipts.refund', $refund))->assertOk();
        auth()->logout();
        $this->get(route('receipts.payment', $payment))->assertRedirect(route('login'));

        $unpaid = Payment::factory()->for($this->member)->create(['status' => 'unpaid', 'amount' => '135.00']);
        $this->actingAs($this->admin)->get(route('receipts.payment', $unpaid))->assertNotFound();
    }

    public function test_reading_a_discounted_receipt_writes_nothing_and_uses_the_fixed_query_budget(): void
    {
        $payment = $this->discountedPayment();
        $first = $this->refundOf($payment, ['amount' => '1.00']);
        $count = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->get($url)->assertOk();
            $queries = DB::getQueryLog();
            DB::disableQueryLog();
            foreach ($queries as $query) {
                $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace)\b/i', $query['query']);
            }

            return count($queries);
        };

        $few = [$count(route('receipts.payment', $payment)), $count(route('receipts.refund', $first))];
        for ($i = 0; $i < 15; $i++) {
            $this->refundOf($payment, ['amount' => '1.00', 'refunded_at' => '2026-12-06 10:00:00']);
        }
        $many = [$count(route('receipts.payment', $payment)), $count(route('receipts.refund', $first))];

        $this->assertSame($few, $many);
        $this->assertLessThanOrEqual(5, $many[0], 'Payment receipt query budget.');
        $this->assertLessThanOrEqual(8, $many[1], 'Refund receipt query budget.');
    }
}
