<?php

namespace Tests\Feature\Localization;

use App\Models\Discount;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Refund;
use App\Models\Subscription;
use App\Models\User;
use App\Services\MemberProfileService;
use App\Support\MemberSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Js;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase E-5: the dashboard, members, plans, subscriptions, invoices and
 * refunds (pages, flashes, business rule and validation messages, and the
 * label functions that replaced the label constants) follow the language.
 * The Arabic is the same as before, and no raw translation key is shown.
 */
class OperationsTranslationsTest extends TestCase
{
    use RefreshDatabase;

    private const FILES = ['dashboard', 'members', 'plans', 'subscriptions', 'payments'];

    /** Raw keys of the files this phase fills, e.g. "members.flash.created". */
    private const RAW_KEY = '/\b(dashboard|members|plans|subscriptions|payments|common)\.[a-z_]+(\.[a-z0-9_]+)*\b/';

    /** Arabic letters (the interface text; the data in these tests is English). */
    private const ARABIC = '/[\x{0600}-\x{06FF}]/u';

    public static function languages(): array
    {
        return [
            'Arabic' => ['ar'],
            'English' => ['en'],
        ];
    }

    private function staff(string $role, string $locale): User
    {
        $user = User::factory()->{$role}()->create(['name' => 'Staff '.$role]);
        $user->forceFill(['locale' => $locale])->save();

        return $user->fresh();
    }

    /** Visible text and attribute values only, not URLs, CSS or scripts. */
    private function visible(string $html): string
    {
        $text = preg_replace('/<(style|script)\b.*?<\/\1>/s', '', $html);

        return preg_replace('/(href|action|src)="[^"]*"/', '', $text);
    }

    /** The page without the language switch, which names Arabic in Arabic on purpose. */
    private function withoutLocaleSwitch(string $text): string
    {
        return preg_replace('/<button[^>]*lang="ar"[^>]*>[^<]*<\/button>/u', '', $text);
    }

    /**
     * English data everywhere, so any Arabic left on an English page is
     * interface text that was not translated.
     *
     * @return array{member: Member, plan: Plan, active: Subscription, pending: Subscription, unpaid: Payment, paid: Payment, refund: Refund}
     */
    private function englishData(User $admin): array
    {
        $plan = Plan::factory()->create(['name' => 'Gold plan', 'description' => 'Gym access']);
        $member = Member::factory()->create(['name' => 'John Smith', 'email' => 'john@example.test']);
        $active = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
        $pending = Subscription::factory()->pending()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
        $unpaid = Payment::factory()->create(['member_id' => $member->id, 'subscription_id' => $pending->id, 'notes' => 'Plan fee']);
        $paid = Payment::factory()->paid('card')->create(['member_id' => $member->id, 'subscription_id' => $active->id, 'notes' => 'Plan fee']);
        $paid->forceFill(['created_by' => $admin->id, 'paid_by' => $admin->id])->save();
        $refund = Refund::factory()->create([
            'payment_id' => $paid->id,
            'reason' => 'Customer request',
            'refunded_by' => $admin->id,
            'refunded_from_user_id' => $admin->id,
            'refund_method' => 'transfer',
        ]);

        return compact('member', 'plan', 'active', 'pending', 'unpaid', 'paid', 'refund');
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

            // English text is English (no Arabic letters), except the name
            // search help, which lists the Arabic letters it folds.
            app()->setLocale('en');
            foreach ($flat as $key) {
                if ($key !== 'members.search.help_name') {
                    $this->assertDoesNotMatchRegularExpression(self::ARABIC, __($key), $key);
                }
            }
        }
    }

    public function test_day_counts_use_the_right_english_form(): void
    {
        app()->setLocale('en');
        $this->assertSame('1 day', trans_choice('plans.table.days', 1, ['days' => 1]));
        $this->assertSame('30 days', trans_choice('plans.table.days', 30, ['days' => 30]));
        $this->assertSame('Remaining: 0 days', trans_choice('members.show.remaining', 0, ['days' => 0]));

        // Arabic keeps its one form for every count, as before.
        app()->setLocale('ar');
        $this->assertSame('1 يوم', trans_choice('plans.table.days', 1, ['days' => 1]));
        $this->assertSame('30 يوم', trans_choice('plans.table.days', 30, ['days' => 30]));
        $this->assertSame('المتبقي: 2 يوم', trans_choice('members.show.remaining', 2, ['days' => 2]));
    }

    public function test_the_label_functions_follow_the_language(): void
    {
        $member = new Member(['status' => 'active']);
        $plan = new Plan(['is_active' => false]);

        app()->setLocale('ar');
        $this->assertSame('بانتظار الدفع', Subscription::statusLabel('pending'));
        $this->assertSame('مجمّد', Subscription::statusLabel('frozen'));
        $this->assertSame('مستردة (حالة قديمة)', Payment::statusLabel('refunded'));
        $this->assertSame('ملغاة', Payment::statusLabel('cancelled'));
        $this->assertSame('تحويل بنكي', Payment::methodLabel('transfer'));
        $this->assertSame('بدون طريقة دفع', Payment::methodLabel(null));
        $this->assertSame('بدون طريقة دفع', Payment::methodLabel(''));
        $this->assertSame('نشط', $member->statusLabel());
        $this->assertSame('معطّلة', $plan->statusLabel());
        $this->assertSame('سداد فاتورة', MemberProfileService::eventLabel('invoice_paid'));

        app()->setLocale('en');
        $this->assertSame('Pending payment', Subscription::statusLabel('pending'));
        $this->assertSame('Frozen', Subscription::statusLabel('frozen'));
        $this->assertSame('Refunded (legacy status)', Payment::statusLabel('refunded'));
        $this->assertSame('Cancelled', Payment::statusLabel('cancelled'));
        $this->assertSame('Bank transfer', Payment::methodLabel('transfer'));
        $this->assertSame('No payment method', Payment::methodLabel(null));
        $this->assertSame('Active', $member->statusLabel());
        $this->assertSame('Inactive', $plan->statusLabel());
        $this->assertSame('Invoice paid', MemberProfileService::eventLabel('invoice_paid'));

        // Unknown stored values are shown as they are, never as a raw key.
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->assertSame('mystery', Subscription::statusLabel('mystery'));
            $this->assertSame('mystery', Payment::statusLabel('mystery'));
            $this->assertSame('mystery', Payment::methodLabel('mystery'));
            $this->assertSame('mystery', MemberProfileService::eventLabel('mystery'));
            $this->assertSame('status', MemberProfileService::eventLabel('status'));
        }
    }

    #[DataProvider('languages')]
    public function test_the_dashboard_is_in_the_language(string $locale): void
    {
        $admin = $this->staff('admin', $locale);
        $this->englishData($admin);
        Discount::factory()->percent(1000)->create(['name' => 'Spring offer']);

        $html = $this->actingAs($admin)->get(route('dashboard'))->assertOk()->getContent();
        $text = $this->visible($html);

        $expected = $locale === 'ar'
            ? ['ادارة اشتراكات', 'عدد المشتركين', 'إنشاء اشتراك جديد', 'إضافة باقة جديدة', 'المشتركون وحالة المستحقات',
                'المدفوعات والمستحقات', 'تأكيد الدفع والتجديد', 'طلب تجديد', 'إلغاء الاشتراك', 'سبب الاسترداد', 'بدون خصم',
                '(30 يوم)', 'من صندوق:', '· الوسيلة: تحويل بنكي', 'طباعة إيصال الاسترداد']
            : ['Subscription management', 'Members', 'Create a new subscription', 'Add a new plan', 'Members and dues',
                'Payments and dues', 'Confirm payment and renewal', 'Request renewal', 'Cancel subscription', 'Refund reason', 'No discount',
                '(30 days)', 'From the drawer of:', '· Method: Bank transfer', 'Print refund receipt'];
        foreach ($expected as $phrase) {
            $this->assertStringContainsString(e($phrase), $text, $phrase);
        }

        $this->assertDoesNotMatchRegularExpression(self::RAW_KEY, $text);
        if ($locale === 'en') {
            $this->assertDoesNotMatchRegularExpression(self::ARABIC, $this->withoutLocaleSwitch($text));
        }
    }

    #[DataProvider('languages')]
    public function test_the_dashboard_status_columns_show_labels_in_the_language(string $locale): void
    {
        $admin = $this->staff('admin', $locale);
        $data = $this->englishData($admin);
        $member = $data['member'];
        $plan = $data['plan'];
        Subscription::factory()->frozen()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
        Subscription::factory()->expired()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
        Subscription::factory()->cancelled()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
        $cancelled = Payment::factory()->create(['member_id' => $member->id]);
        $cancelled->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $admin->id, 'cancellation_reason' => 'Mistake'])->save();

        $html = $this->actingAs($admin)->get(route('dashboard'))->assertOk()->getContent();

        // Every subscription and invoice status, as a label in its own cell.
        $labels = $locale === 'ar'
            ? ['subscriptions' => ['نشط', 'بانتظار الدفع', 'مجمّد', 'منتهي', 'ملغى'], 'payments' => ['غير مدفوعة', 'مدفوعة', 'ملغاة']]
            : ['subscriptions' => ['Active', 'Pending payment', 'Frozen', 'Expired', 'Cancelled'], 'payments' => ['Unpaid', 'Paid', 'Cancelled']];
        foreach ($labels['subscriptions'] as $label) {
            $this->assertMatchesRegularExpression('/<td>\s*'.preg_quote(e($label), '/').'\s*(<div|<\/td>)/u', $html, $label);
        }
        foreach ($labels['payments'] as $label) {
            $this->assertMatchesRegularExpression('/<span class="text-(success|danger)">\s*'.preg_quote(e($label), '/').'\s*<\/span>/u', $html, $label);
        }

        // The stored values are never shown as they are in those cells.
        foreach (['pending', 'active', 'frozen', 'expired', 'cancelled'] as $raw) {
            $this->assertDoesNotMatchRegularExpression('/<td>\s*'.$raw.'\s*(<div|<\/td>)/', $html, $raw);
        }
        foreach (['unpaid', 'paid', 'cancelled'] as $raw) {
            $this->assertDoesNotMatchRegularExpression('/<span class="text-(success|danger)">\s*'.$raw.'\s*<\/span>/', $html, $raw);
        }

        // Only the display changed: the stored values stay English.
        $this->assertEqualsCanonicalizing(['active', 'pending', 'frozen', 'expired', 'cancelled'], Subscription::pluck('status')->all());
        $this->assertEqualsCanonicalizing(['unpaid', 'paid', 'cancelled'], Payment::pluck('status')->all());
    }

    #[DataProvider('languages')]
    public function test_confirm_dialogs_are_safe_javascript_in_the_language(string $locale): void
    {
        $admin = $this->staff('admin', $locale);
        $this->englishData($admin);

        $html = $this->actingAs($admin)->get(route('dashboard'))->assertOk()->getContent();

        app()->setLocale($locale);
        foreach (['plans.confirm.delete', 'members.confirm.delete', 'subscriptions.table.cancel_confirm',
            'payments.table.cancel_confirm_pending', 'payments.refund_form.confirm'] as $key) {
            $this->assertStringContainsString('confirm('.e(Js::from(__($key))).')', $html, $key);
        }
    }

    #[DataProvider('languages')]
    public function test_member_search_and_details_are_in_the_language(string $locale): void
    {
        $admin = $this->staff('admin', $locale);
        $data = $this->englishData($admin);

        $search = $this->visible($this->actingAs($admin)->get(route('members.index', ['q' => 'John']))->assertOk()->getContent());
        $details = $this->visible($this->get(route('members.show', $data['member']))->assertOk()->getContent());

        $expected = $locale === 'ar'
            ? [[$search, ['رقم العضوية', 'آخر اشتراك', 'بانتظار الدفع', 'التفاصيل', 'مسح البحث']],
                [$details, ['تفاصيل المشترك', 'الاشتراك الحالي', 'الفواتير والمدفوعات والاستردادات', 'سجل العمليات (الأحدث أولاً)',
                    'سداد فاتورة', 'غير مسجّل', 'مدفوعة', 'بطاقة', 'من صندوق: <bdi>Staff admin</bdi>', '0 من 7']]]
            : [[$search, ['Membership no.', 'Latest subscription', 'Pending payment', 'Details', 'Clear search']],
                [$details, ['Member details', 'Current subscription', 'Invoices, payments and refunds', 'Activity log (newest first)',
                    'Invoice paid', 'Not recorded', 'Paid', 'Card', 'From the drawer of: <bdi>Staff admin</bdi>', '0 of 7']]];
        foreach ($expected as [$page, $phrases]) {
            foreach ($phrases as $phrase) {
                $this->assertStringContainsString(str_contains($phrase, '<bdi>') ? $phrase : e($phrase), $page, $phrase);
            }
            $this->assertDoesNotMatchRegularExpression(self::RAW_KEY, $page);
        }

        if ($locale === 'en') {
            // The search page's help names the Arabic letters it folds.
            $this->assertDoesNotMatchRegularExpression(self::ARABIC, $this->withoutLocaleSwitch($details));
        }
    }

    public function test_an_actor_name_on_the_details_page_stays_escaped(): void
    {
        $admin = $this->staff('admin', 'en');
        $data = $this->englishData($admin);
        $admin->forceFill(['name' => '<script>alert(1)</script>'])->save();

        $html = $this->actingAs($admin)->get(route('members.show', $data['member']))->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('Issued by: <bdi>&lt;script&gt;alert(1)&lt;/script&gt;</bdi>', $html);
    }

    #[DataProvider('languages')]
    public function test_member_search_refusals_are_in_the_language(string $locale): void
    {
        $cashier = $this->staff('cashier', $locale);

        $this->actingAs($cashier)->get(route('members.index', ['q' => '12']))->assertStatus(422)
            ->assertSeeText($locale === 'ar'
                ? 'أدخل 3 أرقام على الأقل للبحث بالجوال، أو اكتب رقم العضوية بالصيغة #123.'
                : 'Enter at least 3 digits to search by mobile, or type the membership number as #123.');

        $this->get(route('members.index', ['q' => str_repeat('a', MemberSearch::MAX_LENGTH + 1)]))->assertStatus(422)
            ->assertSeeText($locale === 'ar' ? 'نص البحث طويل جداً، الحد الأقصى 100 حرف.' : 'The search text is too long. The maximum is 100 characters.');
    }

    #[DataProvider('languages')]
    public function test_success_flashes_are_in_the_language(string $locale): void
    {
        $admin = $this->staff('admin', $locale);
        $this->actingAs($admin);
        $ar = $locale === 'ar';

        $this->post(route('members.store'), ['name' => 'Jane Doe', 'phone' => '0590000001'])
            ->assertSessionHas('success', $ar ? 'تم إضافة المشترك بنجاح.' : 'Member added.');
        $this->post(route('plans.store'), ['name' => 'Silver', 'price' => '100', 'duration_days' => 30, 'max_freeze_days' => 5])
            ->assertSessionHas('success', $ar ? 'تمت إضافة الباقة بنجاح.' : 'Plan added.');

        $member = Member::where('phone', '0590000001')->firstOrFail();
        $plan = Plan::where('name', 'Silver')->firstOrFail();
        $discount = Discount::factory()->percent(1000)->create(['name' => 'Spring']);

        $this->post(route('subscriptions.store'), ['member_id' => $member->id, 'plan_id' => $plan->id, 'discount_id' => $discount->id])
            ->assertSessionHas('success', $ar
                ? 'تم إنشاء الاشتراك بنجاح. طُبّق الخصم «Spring» (10%): السعر 100.00، الخصم 10.00، الصافي 90.00.'
                : 'Subscription created. Discount “Spring” (10%) applied: price 100.00, discount 10.00, net 90.00.');

        $invoice = Payment::where('member_id', $member->id)->firstOrFail();
        $this->post(route('payments.pay', $invoice), ['payment_method' => 'cash'])
            ->assertSessionHas('success', $ar ? 'تم تسجيل الدفع وتحديث حالة الاشتراك تلقائياً.' : 'Payment recorded; the subscription status was updated automatically.');

        $this->post(route('subscriptions.freeze', $invoice->subscription_id))
            ->assertSessionHas('success', $ar ? 'تم تجميد الاشتراك مؤقتاً.' : 'Subscription frozen.');

        $this->post(route('payments.refunds.store', $invoice), [
            'amount' => '5', 'reason' => 'Partial', 'refunded_from_user_id' => $admin->id, 'refund_method' => 'cash',
        ])->assertSessionHas('success', $ar ? 'تم تسجيل الاسترداد. لم تتغير بيانات الدفعة الأصلية.' : 'Refund recorded. The original payment did not change.');
    }

    #[DataProvider('languages')]
    public function test_business_rule_refusals_are_in_the_language(string $locale): void
    {
        $admin = $this->staff('admin', $locale);
        $this->actingAs($admin);
        $ar = $locale === 'ar';
        $data = $this->englishData($admin);

        // Unpaid dues block a new subscription (an amount placeholder).
        $this->post(route('subscriptions.store'), ['member_id' => $data['member']->id, 'plan_id' => $data['plan']->id])
            ->assertSessionHasErrors(['error' => $ar
                ? 'لا يمكن إنشاء اشتراك جديد لوجود مستحقات مالية سابقة بقيمة: 45'
                : 'A new subscription cannot be created while earlier dues are unpaid. Unpaid amount: 45']);

        $this->post(route('subscriptions.unfreeze', $data['active']))
            ->assertSessionHasErrors(['error' => $ar ? 'هذا الاشتراك ليس في حالة تجميد حالياً.' : 'This subscription is not frozen.']);

        $this->post(route('payments.pay', $data['paid']), ['payment_method' => 'cash'])
            ->assertSessionHasErrors(['error' => $ar ? 'هذه الدفعة مسددة بالفعل.' : 'This invoice is already paid.']);

        $this->post(route('payments.cancel', $data['paid']), ['reason' => 'x'])
            ->assertSessionHasErrors(['error' => $ar ? 'لا يمكن إلغاء فاتورة مدفوعة.' : 'A paid invoice cannot be cancelled.']);

        $this->post(route('payments.refunds.store', $data['paid']), [
            'amount' => '40', 'reason' => 'Too much', 'refunded_from_user_id' => $admin->id, 'refund_method' => 'cash',
        ])->assertSessionHasErrors(['error' => $ar
            ? 'مبلغ الاسترداد أكبر من المتبقي القابل للاسترداد من هذه الدفعة (35.00).'
            : 'The refund amount is more than what is left to refund on this payment (35.00).']);

        $this->delete(route('plans.destroy', $data['plan']))
            ->assertSessionHasErrors(['error' => $ar
                ? 'لا يمكن حذف هذه الباقة لأنها مرتبطة باشتراكات (حتى المنتهية أو الملغاة). يمكنك تعطيلها بدلاً من حذفها.'
                : 'This plan cannot be deleted because it is linked to subscriptions (even expired or cancelled ones). You can deactivate it instead.']);

        $this->delete(route('members.destroy', $data['member']))
            ->assertSessionHasErrors(['error' => $ar
                ? 'لا يمكن حذف مشترك لديه اشتراك نشط أو مجمد أو بانتظار الدفع. يمكنك تعطيله بدلاً من ذلك.'
                : 'A member with an active, frozen or pending payment subscription cannot be deleted. You can deactivate them instead.']);
    }

    #[DataProvider('languages')]
    public function test_form_validation_messages_are_in_the_language(string $locale): void
    {
        $admin = $this->staff('admin', $locale);
        $this->actingAs($admin);
        $ar = $locale === 'ar';
        $data = $this->englishData($admin);

        $this->post(route('plans.store'), ['name' => 'Bad', 'price' => '0', 'duration_days' => 10, 'max_freeze_days' => 20])
            ->assertSessionHasErrors([
                'price' => $ar ? 'السعر يجب أن يكون أكبر من صفر.' : 'The price must be greater than zero.',
                'max_freeze_days' => $ar ? 'أيام التجميد يجب ألا تزيد عن مدة الباقة.' : 'Freeze days must not be more than the plan duration.',
            ]);

        $this->post(route('payments.refunds.store', $data['paid']), ['amount' => '', 'reason' => '', 'refund_method' => 'gold'])
            ->assertSessionHasErrors([
                'amount' => $ar ? 'يجب إدخال مبلغ الاسترداد.' : 'Enter the refund amount.',
                'reason' => $ar ? 'يجب كتابة سبب الاسترداد.' : 'Enter the refund reason.',
                'refunded_from_user_id' => $ar ? 'يجب اختيار الموظف الذي خرج المبلغ من صندوقه.' : 'Choose the staff member whose drawer the money left.',
                'refund_method' => $ar ? 'وسيلة الاسترداد غير صالحة.' : 'The refund method is invalid.',
            ]);

        $this->post(route('subscriptions.cancel', $data['active']), ['reason' => ''])
            ->assertSessionHasErrors(['reason' => $ar ? 'يجب كتابة سبب الإلغاء.' : 'Enter the cancellation reason.']);

        // Default Laravel messages with the translated field names (E-4).
        $this->post(route('members.store'), ['name' => '', 'phone' => $data['member']->phone])
            ->assertSessionHasErrors([
                'name' => $ar ? 'حقل الاسم مطلوب.' : 'The name field is required.',
            ]);
    }
}
