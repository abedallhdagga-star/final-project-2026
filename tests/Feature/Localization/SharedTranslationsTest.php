<?php

namespace Tests\Feature\Localization;

use App\Exceptions\UnexpectedErrorHandling;
use App\Models\Member;
use App\Models\User;
use App\Services\CashClosingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase E-4: the shared parts (top bars, pagination, error pages, login,
 * change password) and Laravel's default validation messages are in the
 * current language. The Arabic text is the same as before, and no raw
 * translation key is ever shown.
 */
class SharedTranslationsTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-battery';

    /** Raw keys of the files this phase fills, e.g. "common.nav.logout" or "validation.required". */
    private const RAW_KEY = '/\b(common|auth|errors|validation)\.[a-z_]+(\.[a-z0-9_]+)*\b/';

    public static function languages(): array
    {
        return [
            'Arabic' => ['ar'],
            'English' => ['en'],
        ];
    }

    private function staff(string $role, string $locale): User
    {
        $user = User::factory()->{$role}()->create(['password' => self::PASSWORD]);
        $user->forceFill(['locale' => $locale])->save();

        return $user->fresh();
    }

    private function assertNoRawKeys(string $html, string $where): void
    {
        // Only the visible text and attribute values, not URLs or CSS.
        $text = preg_replace('/<(style|script)\b.*?<\/\1>/s', '', $html);
        $text = preg_replace('/(href|action|src)="[^"]*"/', '', $text);

        $this->assertDoesNotMatchRegularExpression(self::RAW_KEY, $text, $where);
    }

    public function test_every_shared_key_has_text_in_both_languages(): void
    {
        foreach (['common', 'auth', 'errors', 'validation'] as $file) {
            $ar = require lang_path("ar/{$file}.php");
            $flat = [];
            $walk = function (array $items, string $prefix) use (&$walk, &$flat) {
                foreach ($items as $key => $value) {
                    is_array($value) ? $walk($value, "{$prefix}{$key}.") : $flat[] = $prefix.$key;
                }
            };
            $walk($ar, "{$file}.");

            foreach (['ar', 'en'] as $locale) {
                app()->setLocale($locale);
                foreach ($flat as $key) {
                    $value = __($key);
                    $this->assertIsString($value, $key);
                    $this->assertNotSame('', trim($value), "{$locale}: {$key}");
                    $this->assertNotSame($key, $value, "{$locale}: {$key}");
                }
            }
        }
    }

    public function test_the_arabic_text_is_unchanged(): void
    {
        app()->setLocale('ar');

        $this->assertSame('لوحة التحكم', __('common.nav.dashboard'));
        $this->assertSame('تسجيل الخروج', __('common.nav.logout'));
        $this->assertSame('إغلاق صندوقي', __('common.nav.my_cash_closing'));
        $this->assertSame('صفحة 2 من 5 (70 سجل)', __('common.pagination.summary', ['current' => 2, 'last' => 5, 'total' => 70]));
        $this->assertSame('العودة إلى لوحة التحكم', __('errors.back_to_dashboard'));
        $this->assertSame('حدث خطأ غير متوقع أثناء تنفيذ العملية. يرجى المحاولة مرة أخرى، وإذا استمرت المشكلة تواصل مع المسؤول.', UnexpectedErrorHandling::message());
        $this->assertSame('محاولات دخول كثيرة. حاول مرة أخرى بعد 42 ثانية.', __('auth.login.throttled', ['seconds' => 42]));
        $this->assertSame('كلمة المرور الجديدة (10 أحرف على الأقل)', __('auth.password.new', ['min' => 10]));
        $this->assertSame('يجب ألا تقل كلمة المرور عن 10 أحرف.', __('auth.password.min', ['min' => 10]));
    }

    public function test_arabic_pages_show_the_same_text_as_before(): void
    {
        $admin = $this->staff('admin', 'ar');

        $this->get(route('login'))->assertOk()
            ->assertSee('<title>تسجيل الدخول - إدارة الاشتراكات</title>', false)
            ->assertSee('<h2>تسجيل دخول الموظفين</h2>', false)
            ->assertSee('<label for="email">البريد الإلكتروني</label>', false)
            ->assertSee('<button type="submit">دخول</button>', false)
            ->assertSee('تذكرني');

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertSee('<span class="badge">مدير</span>', false)
            ->assertSee('>البحث عن المشتركين</a>', false)
            ->assertSee('>تنبيهات الاشتراكات</a>', false)
            ->assertSee('>كلمة المرور</a>', false)
            ->assertSee('>تسجيل الخروج</button>', false);

        $this->actingAs($admin)->get(route('account.password.edit'))->assertOk()
            ->assertSee('<title>تغيير كلمة المرور</title>', false)
            ->assertSee('<label for="password">كلمة المرور الجديدة (10 أحرف على الأقل)</label>', false)
            ->assertSee('بعد التغيير تنتهي جلساتك على الأجهزة الأخرى.');
    }

    #[DataProvider('languages')]
    public function test_every_top_bar_is_in_the_current_language(string $locale): void
    {
        config(['app.cash_closing_start_date' => '2026-12-01']);
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $admin = $this->staff('admin', $locale);
        $cashier = $this->staff('cashier', $locale);
        $closing = app(CashClosingService::class)->close($cashier, $cashier, '2026-12-09', '0.00');
        $member = Member::factory()->create();

        app()->setLocale($locale);
        $pages = [
            [$admin, route('dashboard'), ['members_search', 'reports', 'staff', 'discounts', 'my_cash_closing', 'subscription_alerts', 'cash_closings_log', 'password']],
            [$admin, route('account.password.edit'), ['dashboard']],
            [$admin, route('staff.index'), ['dashboard']],
            [$admin, route('reports.index'), ['dashboard', 'staff', 'discounts', 'my_cash_closing', 'cash_closings_log', 'password']],
            [$admin, route('discounts.index'), ['dashboard']],
            [$admin, route('members.index'), ['dashboard', 'members_search', 'subscription_alerts', 'my_cash_closing', 'cash_closings_log', 'reports']],
            [$admin, route('members.show', $member), ['dashboard', 'members_search']],
            [$admin, route('subscription-alerts.index'), ['dashboard', 'subscription_alerts']],
            [$cashier, route('cash-closing.own'), ['dashboard', 'members_search', 'my_cash_closing']],
            [$admin, route('cash-closings.index'), ['dashboard', 'cash_closings_log']],
            [$admin, route('cash-closings.show', $closing), ['dashboard', 'reports']],
        ];

        foreach ($pages as [$user, $url, $links]) {
            $this->flushSession(); // auth.session: each account needs its own session
            $html = $this->actingAs($user)->get($url)->assertOk()->getContent();

            foreach ($links as $link) {
                $this->assertStringContainsString('>'.e(__('common.nav.'.$link)).'</a>', $html, "{$url} {$link}");
            }
            $this->assertStringContainsString('>'.e(__('common.nav.logout')).'</button>', $html, $url);
            $this->assertStringContainsString('<span class="badge">'.e(__('common.roles.'.$user->role)).'</span>', $html, $url);
            $this->assertNoRawKeys($html, $url);
        }

        if ($locale === 'en') {
            $this->flushSession();
            $this->actingAs($admin)->get(route('dashboard'))
                ->assertSee('>Member search</a>', false)
                ->assertSee('>Sign out</button>', false)
                ->assertSee('<span class="badge">Admin</span>', false)
                ->assertDontSee('تسجيل الخروج');
        }
    }

    #[DataProvider('languages')]
    public function test_pagination_is_in_the_current_language(string $locale): void
    {
        Member::factory()->count(20)->create();
        $admin = $this->staff('admin', $locale);

        $html = $this->actingAs($admin)->get(route('dashboard', ['members_page' => 2]))->assertOk()->getContent();

        $expected = $locale === 'ar'
            ? ['aria-label="التنقل بين الصفحات"', '>السابق</a>', '>التالي</span>', 'صفحة 2 من 2 (20 سجل)']
            : ['aria-label="Pagination"', '>Previous</a>', '>Next</span>', 'Page 2 of 2 (20 records)'];
        foreach ($expected as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertNoRawKeys($html, 'dashboard');
    }

    public static function errorPages(): array
    {
        return [
            '403 Arabic' => [403, 'ar', 'غير مصرح', 'ليست لديك صلاحية لتنفيذ هذا الإجراء. تواصل مع مدير النظام إذا كنت تحتاجها.', 'العودة إلى لوحة التحكم'],
            '403 English' => [403, 'en', 'Not authorized', 'You do not have permission to do this.', 'Back to the dashboard'],
            '404 Arabic' => [404, 'ar', 'الصفحة غير موجودة', 'السجل أو الصفحة المطلوبة غير موجودة.', 'العودة إلى لوحة التحكم'],
            '404 English' => [404, 'en', 'Page not found', 'The requested record or page does not exist.', 'Back to the dashboard'],
            '419 Arabic' => [419, 'ar', 'انتهت صلاحية الصفحة', 'انتهت صلاحية الجلسة. أعد تحميل الصفحة وحاول مرة أخرى.', 'العودة إلى لوحة التحكم'],
            '419 English' => [419, 'en', 'Page expired', 'Your session has expired.', 'Back to the dashboard'],
            '429 Arabic' => [429, 'ar', 'طلبات كثيرة', 'تم إرسال طلبات كثيرة خلال وقت قصير. انتظر قليلاً ثم حاول مرة أخرى.', 'العودة إلى لوحة التحكم'],
            '429 English' => [429, 'en', 'Too many requests', 'Too many requests were sent in a short time.', 'Back to the dashboard'],
            '500 Arabic' => [500, 'ar', 'حدث خطأ غير متوقع', 'لم تتم العملية بسبب خطأ داخلي، وتم تسجيله للمراجعة. حاول مرة أخرى، وإذا تكرر الخطأ تواصل مع مدير النظام.', 'العودة إلى لوحة التحكم'],
            '500 English' => [500, 'en', 'An unexpected error occurred', 'The operation was not completed because of an internal error', 'Back to the dashboard'],
            '503 Arabic' => [503, 'ar', 'الخدمة غير متاحة مؤقتاً', 'النظام قيد الصيانة حالياً. حاول مرة أخرى بعد قليل.', 'العودة إلى لوحة التحكم'],
            '503 English' => [503, 'en', 'Service temporarily unavailable', 'The system is under maintenance.', 'Back to the dashboard'],
        ];
    }

    #[DataProvider('errorPages')]
    public function test_error_pages_are_in_the_current_language(int $status, string $locale, string $title, string $message, string $back): void
    {
        config(['app.debug' => false]);
        Route::middleware('web')->get('/_test/error', fn () => abort($status));

        $response = $this->withSession(['locale' => $locale])->get('/_test/error')->assertStatus($status);

        $response->assertSee('<html lang="'.$locale.'" dir="'.($locale === 'ar' ? 'rtl' : 'ltr').'">', false)
            ->assertSee('<title>'.$title.'</title>', false)
            ->assertSee('<h2>'.$title.'</h2>', false)
            ->assertSee($message)
            ->assertSee('>'.$back.'</a>', false);
        $this->assertNoRawKeys($response->getContent(), (string) $status);
    }

    public function test_the_unexpected_error_message_follows_the_language(): void
    {
        app()->setLocale('en');
        $this->assertSame('An unexpected error occurred while carrying out the operation. Please try again, and if the problem continues, contact the administrator.', UnexpectedErrorHandling::message());
    }

    #[DataProvider('languages')]
    public function test_the_login_page_and_its_messages_are_in_the_current_language(string $locale): void
    {
        $user = $this->staff('cashier', $locale);
        $ar = $locale === 'ar';

        $html = $this->withSession(['locale' => $locale])->get(route('login'))->assertOk()
            ->assertSee($ar ? 'تسجيل دخول الموظفين' : 'Staff sign-in')
            ->assertSee('<label for="password">'.($ar ? 'كلمة المرور' : 'Password').'</label>', false)
            ->assertSee($ar ? 'تذكرني' : 'Remember me')
            ->assertSee('<button type="submit">'.($ar ? 'دخول' : 'Sign in').'</button>', false)
            ->getContent();
        $this->assertNoRawKeys($html, 'login');

        // Laravel's default messages with the translated field name.
        $this->from(route('login'))->post(route('login.store'), ['email' => '', 'password' => ''])
            ->assertSessionHasErrors([
                'email' => $ar ? 'حقل البريد الإلكتروني مطلوب.' : 'The email field is required.',
                'password' => $ar ? 'حقل كلمة المرور مطلوب.' : 'The password field is required.',
            ]);
        $this->from(route('login'))->post(route('login.store'), ['email' => 'not-an-email', 'password' => 'x'])
            ->assertSessionHasErrors(['email' => $ar ? 'يجب أن يكون حقل البريد الإلكتروني بريداً إلكترونياً صالحاً.' : 'The email field must be a valid email address.']);

        $this->from(route('login'))->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertSessionHasErrors(['email' => $ar ? 'البريد الإلكتروني أو كلمة المرور غير صحيحة.' : 'The email or password is incorrect.']);

        $this->followingRedirects()->from(route('login'))->post(route('login.store'), ['email' => '', 'password' => ''])
            ->assertSee($ar ? 'حقل البريد الإلكتروني مطلوب.' : 'The email field is required.')
            ->assertDontSee('validation.required');
    }

    #[DataProvider('languages')]
    public function test_a_deactivated_account_is_told_in_the_current_language(string $locale): void
    {
        $user = $this->staff('cashier', $locale);
        $user->forceFill(['is_active' => false])->save();

        $this->withSession(['locale' => $locale])->from(route('login'))
            ->post(route('login.store'), ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertSessionHasErrors(['email' => $locale === 'ar' ? 'تم تعطيل هذا الحساب. تواصل مع المدير.' : 'This account has been deactivated. Contact the administrator.']);
    }

    #[DataProvider('languages')]
    public function test_the_password_page_and_its_messages_are_in_the_current_language(string $locale): void
    {
        $user = $this->staff('cashier', $locale);
        $user->forceFill(['must_change_password' => true])->save();
        $ar = $locale === 'ar';

        $html = $this->actingAs($user->fresh())->get(route('account.password.edit'))->assertOk()
            ->assertSee('<title>'.($ar ? 'تغيير كلمة المرور' : 'Change password').'</title>', false)
            ->assertSee($ar ? 'عُيّنت لك كلمة مرور من المدير.' : 'An administrator set your password.')
            ->assertSee('<label for="password">'.($ar ? 'كلمة المرور الجديدة (10 أحرف على الأقل)' : 'New password (at least 10 characters)').'</label>', false)
            ->assertSee($ar ? 'تأكيد كلمة المرور الجديدة' : 'Confirm the new password')
            ->getContent();
        $this->assertNoRawKeys($html, 'password');

        $update = fn (array $data) => $this->actingAs($user->fresh())->from(route('account.password.edit'))
            ->put(route('account.password.update'), $data);

        $update(['current_password' => '', 'password' => 'short', 'password_confirmation' => 'other'])
            ->assertSessionHasErrors([
                'current_password' => $ar ? 'يجب إدخال كلمة المرور الحالية.' : 'Enter your current password.',
                'password' => $ar ? 'يجب ألا تقل كلمة المرور عن 10 أحرف.' : 'The password must be at least 10 characters.',
            ]);
        $update(['current_password' => 'wrong-password', 'password' => 'brand-new-password', 'password_confirmation' => 'brand-new-password'])
            ->assertSessionHasErrors(['error' => $ar ? 'كلمة المرور الحالية غير صحيحة.' : 'The current password is incorrect.']);
        $update(['current_password' => self::PASSWORD, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertSessionHasErrors(['error' => $ar ? 'يجب أن تختلف كلمة المرور الجديدة عن الحالية.' : 'The new password must be different from the current one.']);
        $update(['current_password' => self::PASSWORD, 'password' => 'brand-new-password', 'password_confirmation' => 'brand-new-password'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', $ar ? 'تم تغيير كلمة المرور، وأُنهيت جلساتك على الأجهزة الأخرى.' : 'Your password was changed, and your sessions on other devices were ended.');
    }

    public function test_field_names_are_translated(): void
    {
        $rules = ['plan_id' => 'required', 'duration_days' => 'required', 'refunded_from_user_id' => 'required'];

        app()->setLocale('ar');
        $errors = validator([], $rules)->errors();
        $this->assertSame('حقل الباقة مطلوب.', $errors->first('plan_id'));
        $this->assertSame('حقل المدة بالأيام مطلوب.', $errors->first('duration_days'));
        $this->assertSame('حقل الصندوق مطلوب.', $errors->first('refunded_from_user_id'));

        app()->setLocale('en');
        $errors = validator([], $rules)->errors();
        $this->assertSame('The plan field is required.', $errors->first('plan_id'));
        $this->assertSame('The duration (days) field is required.', $errors->first('duration_days'));
        $this->assertSame('The cash drawer field is required.', $errors->first('refunded_from_user_id'));
    }

    #[DataProvider('languages')]
    public function test_validation_messages_never_show_a_raw_key(string $locale): void
    {
        app()->setLocale($locale);
        $data = ['a' => 'x', 'b' => 'abc', 'c' => 5, 'd' => 'not-a-date', 'e' => ['x'], 'f' => 'x', 'g' => '1'];
        $rules = [
            'a' => 'integer', 'b' => 'max:2', 'c' => 'min:10', 'd' => 'date', 'e' => 'string',
            'f' => 'email', 'g' => 'confirmed', 'h' => 'required', 'i' => 'required_if:a,x',
        ];

        foreach (validator($data, $rules)->errors()->all() as $message) {
            $this->assertDoesNotMatchRegularExpression('/^validation\./', $message);
            $this->assertStringNotContainsString(':attribute', $message);
        }
        $this->assertCount(9, validator($data, $rules)->errors()->all());
    }
}
