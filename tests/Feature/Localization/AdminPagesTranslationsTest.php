<?php

namespace Tests\Feature\Localization;

use App\Models\CashClosing;
use App\Models\Discount;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\CashClosingService;
use App\Support\BusinessDay;
use App\Support\Currency;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Js;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase E-6: the discounts, staff, cash closing and subscription alerts
 * pages (with their flashes, business rule, validation and confirm
 * messages, and the label functions that replaced label constants) follow
 * the language. The Arabic is the same as before, and no raw key is shown.
 */
class AdminPagesTranslationsTest extends TestCase
{
    use RefreshDatabase;

    private const FILES = ['discounts', 'staff', 'cash_closing', 'alerts'];

    private const RAW_KEY = '/\b(discounts|staff|cash_closing|alerts|common)\.[a-z_]+(\.[a-z0-9_]+)*\b/';

    private const ARABIC = '/[\x{0600}-\x{06FF}]/u';

    private User $admin;

    public static function languages(): array
    {
        return [
            'Arabic' => ['ar'],
            'English' => ['en'],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.cash_closing_start_date' => '2026-12-01']);
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
    }

    private function staff(string $role, string $locale, string $name): User
    {
        $user = User::factory()->{$role}()->create(['name' => $name]);
        $user->forceFill(['locale' => $locale])->save();

        return $user->fresh();
    }

    private function visible(string $html): string
    {
        $text = preg_replace('/<(style|script)\b.*?<\/\1>/s', '', $html);

        return preg_replace('/(href|action|src)="[^"]*"/', '', $text);
    }

    /**
     * Arabic letters left on an English page, apart from the language switch
     * (which names Arabic in Arabic) and the time zone and currency names,
     * which are translated with the receipts (phase E-8).
     */
    private function assertNoArabic(string $text, string $where): void
    {
        $text = preg_replace('/<button[^>]*lang="ar"[^>]*>[^<]*<\/button>/u', '', $text);
        $text = str_replace([BusinessDay::label(), Currency::name()], '', $text);

        $this->assertDoesNotMatchRegularExpression(self::ARABIC, $text, $where);
    }

    private function assertPhrases(string $text, array $phrases): void
    {
        foreach ($phrases as $phrase) {
            $this->assertStringContainsString(e($phrase), $text, $phrase);
        }
    }

    public function test_every_key_has_text_in_both_languages(): void
    {
        foreach (self::FILES as $file) {
            $flat = [];
            $walk = function (array $items, string $prefix) use (&$walk, &$flat) {
                foreach ($items as $key => $value) {
                    is_array($value) ? $walk($value, "{$prefix}{$key}.") : $flat[] = $prefix.$key;
                }
            };
            $walk(require lang_path("ar/{$file}.php"), "{$file}.");
            $this->assertNotEmpty($flat, $file);

            foreach (['ar', 'en'] as $locale) {
                app()->setLocale($locale);
                foreach ($flat as $key) {
                    $value = __($key);
                    $this->assertIsString($value, $key);
                    $this->assertNotSame('', trim($value), "{$locale}: {$key}");
                    $this->assertNotSame($key, $value, "{$locale}: {$key}");
                }
            }

            app()->setLocale('en');
            foreach ($flat as $key) {
                $this->assertDoesNotMatchRegularExpression(self::ARABIC, __($key), $key);
            }
        }
    }

    public function test_the_label_functions_follow_the_language(): void
    {
        $percent = Discount::factory()->percent(1250)->make();
        $fixed = Discount::factory()->fixed('20.00')->make();
        $admin = User::factory()->admin()->make();
        $cashier = User::factory()->cashier()->make();

        app()->setLocale('ar');
        $this->assertSame(['percent' => 'نسبة مئوية', 'fixed' => 'مبلغ ثابت'], Discount::typeLabels());
        $this->assertSame('نسبة مئوية', $percent->typeLabel());
        $this->assertSame('متاح اليوم', $percent->availabilityLabel('2026-12-10'));
        $this->assertSame('مدير', $admin->roleLabel());
        $this->assertSame('كاشير', $cashier->roleLabel());
        $this->assertSame('لا يمكنك اعتماد إغلاق صندوقك بنفسك ما دام هناك مدير فعّال آخر. يجب أن يعتمده مدير آخر.', CashClosingService::selfApprovalRefused());

        app()->setLocale('en');
        $this->assertSame(['percent' => 'Percentage', 'fixed' => 'Fixed amount'], Discount::typeLabels());
        $this->assertSame('Fixed amount', $fixed->typeLabel());
        $this->assertSame('Available today', $percent->availabilityLabel('2026-12-10'));
        $this->assertSame('Admin', $admin->roleLabel());
        $this->assertSame('Cashier', $cashier->roleLabel());
        $this->assertSame('You cannot approve your own drawer\'s closing while there is another active admin. Another admin must approve it.', CashClosingService::selfApprovalRefused());

        // Values keep their format in both languages; the calculations are untouched.
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->assertSame('12.5%', $percent->valueLabel());
            $this->assertStringStartsWith('20.00 ₪', $fixed->valueLabel());
        }

        $unknown = Discount::factory()->percent(1000)->make();
        $unknown->type = 'mystery';
        $this->assertSame('mystery', $unknown->typeLabel());
    }

    #[DataProvider('languages')]
    public function test_the_discounts_page_is_in_the_language(string $locale): void
    {
        $admin = $this->staff('admin', $locale, 'Admin One');
        $plan = Plan::factory()->create(['name' => 'Gold', 'price' => 100]);
        Plan::factory()->inactive()->create(['name' => 'Old', 'price' => 50]);
        Discount::factory()->percent(1250)->create(['name' => 'Spring', 'notes' => 'Seasonal']);
        Discount::factory()->fixed('20.00')->forPlan($plan)->inactive()->create(['name' => 'Gold off', 'valid_from' => '2027-01-01']);

        $html = $this->actingAs($admin)->get(route('discounts.index'))->assertOk()->getContent();
        $text = $this->visible($html);

        $this->assertPhrases($text, $locale === 'ar'
            ? ['الخصومات', 'إضافة خصم', 'نسبة مئوية', 'مبلغ ثابت', 'متاح اليوم', 'معطّل', 'كل الباقات', 'Old - 50.00 (معطّلة)', 'من 2027-01-01', 'حتى مفتوح', 'أنشأه']
            : ['Discounts', 'Add a discount', 'Percentage', 'Fixed amount', 'Available today', 'Disabled', 'All plans', 'Old - 50.00 (inactive)', 'From 2027-01-01', 'Until open', 'Created by']);
        $this->assertStringContainsString('12.5%', $text);
        $this->assertStringContainsString('20.00 ₪', $text);
        $this->assertStringContainsString('confirm('.e(Js::from(__('discounts.table.delete_confirm', [], $locale))).')', $html);
        $this->assertDoesNotMatchRegularExpression(self::RAW_KEY, $text);
        if ($locale === 'en') {
            $this->assertNoArabic($text, 'discounts');
        }
    }

    #[DataProvider('languages')]
    public function test_discount_messages_are_in_the_language(string $locale): void
    {
        $admin = $this->staff('admin', $locale, 'Admin One');
        $this->actingAs($admin);
        $ar = $locale === 'ar';
        $plan = Plan::factory()->create(['price' => 100]);

        $this->post(route('discounts.store'), ['name' => 'Spring', 'type' => 'percent', 'percent' => '10'])
            ->assertSessionHas('success', $ar ? 'تمت إضافة الخصم. يظهر عند إصدار الفواتير ما دام مفعّلاً وضمن تاريخه.' : 'Discount added. It is offered when issuing invoices while it is active and within its dates.');

        $this->post(route('discounts.store'), ['name' => 'Big', 'type' => 'fixed', 'fixed_amount' => '150', 'plan_id' => $plan->id])
            ->assertSessionHasErrors(['error' => $ar ? 'قيمة الخصم الثابت يجب أن تكون أقل من سعر الباقة (100.00).' : 'A fixed discount must be less than the plan price (100.00).']);

        $this->post(route('discounts.store'), ['name' => 'Bad', 'type' => 'percent', 'percent' => '100'])
            ->assertSessionHasErrors(['percent' => $ar ? 'النسبة يجب أن تكون أقل من 100%.' : 'The percentage must be less than 100%.']);

        $discount = Discount::where('name', 'Spring')->firstOrFail();
        $this->post(route('discounts.status', $discount), ['is_active' => 1])
            ->assertSessionHasErrors(['error' => $ar ? 'هذا الخصم مفعّل بالفعل.' : 'This discount is already enabled.']);
    }

    #[DataProvider('languages')]
    public function test_the_staff_page_and_messages_are_in_the_language(string $locale): void
    {
        $admin = $this->staff('admin', $locale, 'Admin One');
        $off = User::factory()->cashier()->inactive()->create(['name' => 'Gone']);
        User::factory()->cashier()->create(['name' => 'Still Here']);
        $ar = $locale === 'ar';

        $html = $this->actingAs($admin)->get(route('staff.index'))->assertOk()->getContent();
        $text = $this->visible($html);
        $this->assertPhrases($text, $ar
            ? ['الموظفون', 'إضافة موظف', 'كلمة مرور مؤقتة (10 أحرف على الأقل)', 'أنت', 'فعّال', 'معطّل', 'كاشير', 'مدير', 'إعادة تفعيل']
            : ['Staff', 'Add a staff member', 'Temporary password (at least 10 characters)', 'You', 'Active', 'Inactive', 'Cashier', 'Admin', 'Reactivate']);
        $this->assertStringContainsString('confirm('.e(Js::from(__('staff.form.deactivate_confirm', [], $locale))).')', $html);
        $this->assertDoesNotMatchRegularExpression(self::RAW_KEY, $text);
        if (! $ar) {
            $this->assertNoArabic($text, 'staff');
        }

        $this->post(route('staff.status', $admin), ['active' => 0])
            ->assertSessionHasErrors(['error' => $ar ? 'لا يمكنك تعطيل حسابك بنفسك.' : 'You cannot deactivate your own account.']);
        $this->post(route('staff.status', $off), ['active' => 1])
            ->assertSessionHas('success', $ar ? 'تمت إعادة تفعيل الحساب.' : 'Account reactivated.');
        $this->post(route('staff.store'), ['name' => '', 'email' => 'x', 'role' => 'boss', 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertSessionHasErrors([
                'name' => $ar ? 'يجب إدخال اسم الموظف.' : 'Enter the staff member\'s name.',
                'role' => $ar ? 'الدور غير صالح.' : 'The role is invalid.',
            ]);
    }

    #[DataProvider('languages')]
    public function test_the_cash_closing_pages_and_messages_are_in_the_language(string $locale): void
    {
        $admin = $this->staff('admin', $locale, 'Admin One');
        $cashier = $this->staff('cashier', $locale, 'Cash Ier');
        $member = Member::factory()->create(['name' => 'John Smith']);
        $payment = Payment::factory()->create(['member_id' => $member->id, 'status' => 'paid', 'payment_method' => 'cash', 'amount' => '50.00', 'paid_at' => '2026-12-10 08:00:00', 'paid_by' => $cashier->id]);
        $ar = $locale === 'ar';

        // The cashier's own page: blind count, then closing.
        $own = $this->actingAs($cashier)->get(route('cash-closing.own'))->assertOk()->getContent();
        $this->assertPhrases($this->visible($own), $ar
            ? ['إغلاق الصندوق', 'عمليات صندوقك غير المغلقة', 'نقداً', 'آخر يوم أُغلق: لا يوجد', 'بداية النظام: 2026-12-01', 'يوم العمل']
            : ['Cash closing', 'Your drawer\'s open operations', 'Cash', 'Last closed day: None', 'System start: 2026-12-01', 'Business day']);
        // The confirm text is filled in the browser with the chosen day.
        $this->assertStringContainsString('confirm('.e(Js::from(__('cash_closing.form.confirm', [], $locale))).".replace(':date', () => this.business_date.value))", $own);
        if (! $ar) {
            $this->assertNoArabic($this->visible($own), 'own');
        }

        $this->post(route('cash-closing.store'), ['business_date' => '2026-12-11', 'counted_cash' => '50'])
            ->assertSessionHasErrors(['error' => $ar ? 'لا يمكن إغلاق يوم لم يأتِ بعد.' : 'A day that has not come yet cannot be closed.']);
        $this->post(route('cash-closing.store'), ['business_date' => '2026-12-10', 'counted_cash' => '-1'])
            ->assertSessionHasErrors(['counted_cash' => $ar ? 'لا يمكن أن يكون المبلغ المعدود سالباً.' : 'The counted amount cannot be negative.']);
        $this->post(route('cash-closing.store'), ['business_date' => '2026-12-10', 'counted_cash' => '45'])
            ->assertSessionHas('success', $ar ? 'تم إغلاق الصندوق. لا يمكن تعديل هذا الإغلاق.' : 'Cash drawer closed. This closing cannot be edited.');

        $closing = CashClosing::firstOrFail();
        $this->flushSession();
        $this->actingAs($admin);

        $show = $this->visible($this->get(route('cash-closings.show', $closing))->assertOk()->getContent());
        $this->assertPhrases($show, $ar
            ? ['إغلاق الصندوق ليوم 2026-12-10', 'الحالة: بانتظار الاعتماد', 'العمليات (1 دفعة، 0 استرداد)', 'دفعة #'.$payment->id, 'اعتماد الإغلاق', 'إضافة قيد تصحيح']
            : ['Cash closing for 2026-12-10', 'Status: Awaiting approval', 'Operations (payments: 1, refunds: 0)', 'Payment #'.$payment->id, 'Approve the closing', 'Add an adjustment']);
        $index = $this->visible($this->get(route('cash-closings.index'))->assertOk()->getContent());
        $this->assertPhrases($index, $ar
            ? ['إغلاقات الصندوق', 'صناديق الموظفين', 'إغلاق صندوق Admin One', 'بانتظار الاعتماد', 'كاشير']
            : ['Cash closings', 'Staff drawers', 'Close the drawer of Admin One', 'Awaiting approval', 'Cashier']);
        foreach ([$show, $index] as $page) {
            $this->assertDoesNotMatchRegularExpression(self::RAW_KEY, $page);
            if (! $ar) {
                $this->assertNoArabic($page, 'cash closing');
            }
        }

        $this->post(route('cash-closings.adjustments.store', $closing), ['amount' => '0', 'reason' => ''])
            ->assertSessionHasErrors([
                'amount' => $ar ? 'يجب ألا يكون مبلغ التصحيح صفراً.' : 'The adjustment amount must not be zero.',
                'reason' => $ar ? 'يجب كتابة سبب التصحيح.' : 'Enter the adjustment reason.',
            ]);
        $this->post(route('cash-closings.approve', $closing))
            ->assertSessionHas('success', $ar ? 'تم اعتماد الإغلاق. لا يمكن تعديله بعد الآن.' : 'Closing approved. It can no longer be changed.');
        $this->post(route('cash-closings.approve', $closing))
            ->assertSessionHasErrors(['error' => $ar ? 'هذا الإغلاق معتمد بالفعل.' : 'This closing is already approved.']);
    }

    #[DataProvider('languages')]
    public function test_the_subscription_alerts_page_is_in_the_language(string $locale): void
    {
        $cashier = $this->staff('cashier', $locale, 'Cash Ier');
        $plan = Plan::factory()->create(['name' => 'Gold']);
        $soon = Member::factory()->create(['name' => 'John Smith']);
        $ended = Member::factory()->inactive()->create(['name' => 'Jane Doe']);
        Subscription::factory()->create(['member_id' => $soon->id, 'plan_id' => $plan->id, 'starts_at' => '2026-11-11', 'ends_at' => '2026-12-10']);
        Subscription::factory()->expired()->create(['member_id' => $ended->id, 'plan_id' => $plan->id, 'starts_at' => '2026-11-01', 'ends_at' => '2026-12-08']);
        $ar = $locale === 'ar';

        $text = $this->visible($this->actingAs($cashier)->get(route('subscription-alerts.index'))->assertOk()->getContent());
        $this->assertPhrases($text, $ar
            ? ['تنبيهات الاشتراكات', 'اشتراكات تنتهي خلال 7 أيام', 'ينتهي اليوم', '3 أيام', 'اشتراكات انتهت خلال آخر 30 يوماً ولم تُجدَّد', '2 يوم', 'معطّل']
            : ['Subscription alerts', 'Subscriptions ending within 7 days', 'Ends today', '3 days', 'Subscriptions that ended in the last 30 days without renewal', '2 days', 'Inactive']);
        $this->assertDoesNotMatchRegularExpression(self::RAW_KEY, $text);
        if (! $ar) {
            $this->assertNoArabic($text, 'alerts');
        }

        $this->get(route('subscription-alerts.index', ['days' => 5]))->assertStatus(422)
            ->assertSeeText($ar ? 'مدة التنبيه غير صالحة. الخيارات المتاحة: 3 أو 7 أو 14 يوماً.' : 'The alert period is invalid. The options are 3, 7 or 14 days.');
    }
}
