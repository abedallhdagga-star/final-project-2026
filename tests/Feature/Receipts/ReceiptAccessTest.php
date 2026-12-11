<?php

namespace Tests\Feature\Receipts;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Who may open a receipt, what is a 404, the response headers, the print
 * links, and that showing a receipt writes nothing.
 */
class ReceiptAccessTest extends ReceiptTestCase
{
    public function test_guests_are_sent_to_the_login_page(): void
    {
        $payment = $this->paidPayment();
        $refund = $this->refundOf($payment);

        $this->get(route('receipts.payment', $payment))->assertRedirect(route('login'));
        $this->get(route('receipts.refund', $refund))->assertRedirect(route('login'));
    }

    public function test_admins_and_cashiers_open_payment_receipts(): void
    {
        $payment = $this->paidPayment();

        $this->actingAs($this->admin)->get(route('receipts.payment', $payment))->assertOk();
        $this->actingAs($this->cashier)->get(route('receipts.payment', $payment))->assertOk();
    }

    public function test_refund_receipts_are_for_admins_only(): void
    {
        $refund = $this->refundOf($this->paidPayment());

        $this->actingAs($this->admin)->get(route('receipts.refund', $refund))->assertOk();
        $this->actingAs($this->cashier)->get(route('receipts.refund', $refund))->assertForbidden();
    }

    public function test_deactivated_and_must_change_password_accounts_cannot_open_receipts(): void
    {
        $payment = $this->paidPayment();
        $refund = $this->refundOf($payment);

        $inactive = User::factory()->admin()->inactive()->create();
        $this->actingAs($inactive)->get(route('receipts.payment', $payment))->assertRedirect(route('login'));

        $mustChange = User::factory()->admin()->create();
        $mustChange->forceFill(['must_change_password' => true])->save();
        $this->actingAs($mustChange)->get(route('receipts.refund', $refund))->assertRedirect(route('account.password.edit'));
    }

    public function test_only_paid_invoices_have_a_payment_receipt(): void
    {
        foreach (['unpaid', 'cancelled', 'refunded'] as $status) {
            $payment = Payment::factory()->for($this->member)->for($this->subscription)->create([
                'status' => $status, 'amount' => '20.00', 'duration_days' => 30,
            ]);

            $this->actingAs($this->admin)->get(route('receipts.payment', $payment))->assertNotFound();
            $this->actingAs($this->cashier)->get(route('receipts.payment', $payment))->assertNotFound();
        }
    }

    public function test_missing_and_non_numeric_ids_are_404(): void
    {
        $this->actingAs($this->admin)->get('/receipts/payments/999999')->assertNotFound();
        $this->actingAs($this->admin)->get('/receipts/refunds/999999')->assertNotFound();
        $this->actingAs($this->admin)->get('/receipts/payments/abc')->assertNotFound();
        $this->actingAs($this->admin)->get('/receipts/refunds/1%20OR%201=1')->assertNotFound();
    }

    public function test_a_deleted_members_receipts_are_404_for_cashiers_and_shown_to_admins(): void
    {
        $payment = $this->paidPayment();
        $refund = $this->refundOf($payment);
        $this->member->delete();

        $this->actingAs($this->cashier)->get(route('receipts.payment', $payment))->assertNotFound();

        $this->actingAs($this->admin)->get(route('receipts.payment', $payment))->assertOk()->assertSee('محذوف');
        $this->actingAs($this->admin)->get(route('receipts.refund', $refund))->assertOk()->assertSee('محذوف');
    }

    public function test_receipts_are_not_cached_or_indexed(): void
    {
        $payment = $this->paidPayment();
        $refund = $this->refundOf($payment);

        foreach ([route('receipts.payment', $payment), route('receipts.refund', $refund)] as $url) {
            $response = $this->actingAs($this->admin)->get($url)->assertOk();
            $cacheControl = $response->headers->get('Cache-Control');
            $this->assertStringContainsString('no-store', $cacheControl);
            $this->assertStringContainsString('private', $cacheControl);
            $response->assertHeader('X-Robots-Tag', 'noindex');
        }
    }

    public function test_print_links_follow_the_abilities_on_the_dashboard_and_member_page(): void
    {
        $paid = $this->paidPayment();
        $refund = $this->refundOf($paid);
        $unpaid = Payment::factory()->for($this->member)->for($this->subscription)->create(['status' => 'unpaid', 'amount' => '20.00', 'duration_days' => 30]);

        foreach ([route('dashboard'), route('members.show', $this->member)] as $page) {
            $admin = $this->actingAs($this->admin)->get($page)->assertOk()->getContent();
            $this->assertStringContainsString(route('receipts.payment', $paid), $admin);
            $this->assertStringContainsString(route('receipts.refund', $refund), $admin);
            $this->assertStringNotContainsString(route('receipts.payment', $unpaid).'"', $admin);

            $cashier = $this->actingAs($this->cashier)->get($page)->assertOk()->getContent();
            $this->assertStringContainsString(route('receipts.payment', $paid), $cashier);
            $this->assertStringNotContainsString(route('receipts.refund', $refund), $cashier);
        }
    }

    public function test_the_dashboard_hides_a_deleted_members_receipt_link_from_cashiers(): void
    {
        $paid = $this->paidPayment();
        $this->member->delete();

        $this->assertStringNotContainsString(
            route('receipts.payment', $paid),
            $this->actingAs($this->cashier)->get(route('dashboard'))->assertOk()->getContent()
        );
        $this->assertStringContainsString(
            route('receipts.payment', $paid),
            $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->getContent()
        );
    }

    public function test_showing_and_printing_a_receipt_writes_nothing(): void
    {
        $payment = $this->paidPayment();
        $refund = $this->refundOf($payment);
        $oldPayment = $this->paidPayment(['paid_at' => null, 'paid_by' => null, 'created_by' => null]);
        $discounted = $this->discountedPayment();
        $discountedRefund = $this->refundOf($discounted);

        $tables = ['members', 'subscriptions', 'payments', 'refunds', 'plans', 'users', 'cash_closings', 'cash_closing_items', 'cash_closing_adjustments', 'discounts', 'payment_discounts'];
        $snapshot = fn () => collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->toJson()])->all();
        $before = $snapshot();

        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) && ! str_contains($query->sql, '"sessions"')) {
                $writes[] = $query->sql;
            }
        });

        foreach (['a4', 'thermal'] as $format) {
            $this->actingAs($this->admin)->get(route('receipts.payment', [$payment, 'format' => $format]))->assertOk();
            $this->actingAs($this->cashier)->get(route('receipts.payment', [$payment, 'format' => $format]))->assertOk();
            $this->actingAs($this->admin)->get(route('receipts.payment', [$oldPayment, 'format' => $format]))->assertOk();
            $this->actingAs($this->admin)->get(route('receipts.refund', [$refund, 'format' => $format]))->assertOk();
            $this->actingAs($this->cashier)->get(route('receipts.payment', [$discounted, 'format' => $format]))->assertOk();
            $this->actingAs($this->admin)->get(route('receipts.refund', [$discountedRefund, 'format' => $format]))->assertOk();
        }

        $this->assertSame([], $writes);
        $this->assertSame($before, $snapshot());
    }

    public function test_the_receipt_pages_have_no_forms(): void
    {
        $payment = $this->paidPayment();
        $refund = $this->refundOf($payment);

        foreach ([route('receipts.payment', $payment), route('receipts.refund', $refund)] as $url) {
            $content = $this->actingAs($this->admin)->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('<form', $content);
            $this->assertStringNotContainsString(route('logout'), $content);
        }
    }

    public function test_query_count_is_fixed_whatever_the_number_of_refunds(): void
    {
        $count = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->get($url)->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $payment = $this->paidPayment(['amount' => '1000.00']);
        $first = $this->refundOf($payment, ['amount' => '1.00']);
        $few = [$count(route('receipts.payment', $payment)), $count(route('receipts.refund', $first))];

        for ($i = 0; $i < 15; $i++) {
            $this->refundOf($payment, ['amount' => '1.00', 'refunded_at' => '2026-12-06 10:00:00']);
        }
        $many = [$count(route('receipts.payment', $payment)), $count(route('receipts.refund', $first))];

        $this->assertSame($few, $many);
        // +1 each for the discount snapshot (phase 11-3): payment 5, refund 8.
        $this->assertLessThanOrEqual(5, $many[0]);
        $this->assertLessThanOrEqual(8, $many[1]);
    }
}
