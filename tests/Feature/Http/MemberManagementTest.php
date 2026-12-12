<?php

namespace Tests\Feature\Http;

use App\Exceptions\BusinessRuleException;
use App\Exceptions\UnexpectedErrorHandling;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\MemberService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class MemberManagementTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function cashier(): User
    {
        return User::factory()->cashier()->create();
    }

    /**
     * Every row of the four tables, to prove an action changed nothing.
     *
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return collect(['members', 'subscriptions', 'payments', 'plans'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
            ->all();
    }

    /**
     * @return array{0: string, 1: string, 2: array<string, string>}
     */
    private function requestFor(string $operation, Member $member): array
    {
        return match ($operation) {
            'edit' => ['put', route('members.update', $member), ['name' => 'اسم جديد', 'phone' => '0599999999']],
            'deactivate' => ['post', route('members.status', $member), ['status' => 'inactive']],
            'delete' => ['delete', route('members.destroy', $member), []],
        };
    }

    // ---- Permissions (tests 2, 12, 13, 14) -------------------------------

    /**
     * Edit and delete stay admin-only, like adding members. Both roles can
     * deactivate and reactivate.
     *
     * @return array<string, array{0: string, 1: bool, 2: bool}>
     */
    public static function permissions(): array
    {
        return [
            'edit' => ['edit', true, false],
            'deactivate' => ['deactivate', true, true],
            'delete' => ['delete', true, false],
        ];
    }

    #[DataProvider('permissions')]
    public function test_each_role_can_only_use_its_allowed_member_operations(string $operation, bool $adminAllowed, bool $cashierAllowed): void
    {
        foreach (['admin' => $adminAllowed, 'cashier' => $cashierAllowed] as $role => $allowed) {
            $member = Member::factory()->create();
            [$method, $url, $data] = $this->requestFor($operation, $member);
            $user = $role === 'admin' ? $this->admin() : $this->cashier();
            $before = $this->snapshot();

            $response = $this->actingAs($user)->{$method}($url, $data);

            if ($allowed) {
                $response->assertRedirect(route('dashboard'))->assertSessionHas('success');
                $this->assertNotSame($before, $this->snapshot(), "{$role} {$operation} changed nothing");
            } else {
                $response->assertForbidden()->assertSee('ليست لديك صلاحية');
                $this->assertSame($before, $this->snapshot(), "{$role} {$operation} changed data");
            }
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function operations(): array
    {
        return ['edit' => ['edit'], 'deactivate' => ['deactivate'], 'delete' => ['delete']];
    }

    #[DataProvider('operations')]
    public function test_guests_cannot_use_member_operations(string $operation): void
    {
        $member = Member::factory()->create();
        [$method, $url, $data] = $this->requestFor($operation, $member);
        $before = $this->snapshot();

        $this->{$method}($url, $data)->assertRedirect(route('login'));

        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('operations')]
    public function test_member_operations_need_a_csrf_token(string $operation): void
    {
        $member = Member::factory()->create();
        [$method, $url, $data] = $this->requestFor($operation, $member);
        $before = $this->snapshot();

        // Laravel skips the CSRF check while running tests; turn it back on.
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });

        $this->actingAs($this->admin());
        $this->{$method}($url, $data)->assertStatus(419)->assertSee('انتهت صلاحية الصفحة');

        $this->assertSame($before, $this->snapshot());
    }

    public function test_buttons_follow_the_permissions(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($this->cashier())->get('/')
            ->assertOk()
            ->assertSee('نشط')
            ->assertSee(route('members.status', $member), false)
            ->assertSee('تعطيل')
            ->assertDontSee('action="'.route('members.update', $member).'"', false)
            ->assertDontSee('name="_method" value="DELETE"', false);

        $this->actingAs($this->admin())->get('/')
            ->assertOk()
            ->assertSee('action="'.route('members.update', $member).'"', false)
            ->assertSee(route('members.status', $member), false)
            ->assertSee('name="_method" value="DELETE"', false);
    }

    public function test_deactivate_and_delete_ask_for_confirmation(): void
    {
        Member::factory()->create();

        $this->actingAs($this->admin())->get('/')
            ->assertOk()
            ->assertSee('هل تريد تعطيل هذا المشترك؟')
            ->assertSee('هل تريد حذف هذا المشترك؟');
    }

    // ---- Edit (tests 1, 3, 4) ------------------------------------------

    public function test_admin_can_edit_a_member(): void
    {
        $member = Member::factory()->create(['name' => 'قديم', 'phone' => '0590000001', 'email' => 'old@example.com']);

        $this->actingAs($this->admin())
            ->put(route('members.update', $member), ['name' => 'جديد', 'phone' => '0590000002', 'email' => ''])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'تم تحديث بيانات المشترك.');

        $member->refresh();
        $this->assertSame('جديد', $member->name);
        $this->assertSame('0590000002', $member->phone);
        $this->assertNull($member->email);
    }

    public function test_a_missing_member_cannot_be_edited_deactivated_or_deleted(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->put('/members/999', ['name' => 'x', 'phone' => '0591234567'])->assertNotFound();
        $this->actingAs($admin)->post('/members/999/status', ['status' => 'inactive'])->assertNotFound();
        $this->actingAs($admin)->delete('/members/999')->assertNotFound();
    }

    public function test_editing_keeps_own_phone_and_email_but_refuses_another_members(): void
    {
        $member = Member::factory()->create(['phone' => '0590000001', 'email' => 'a@example.com']);
        Member::factory()->create(['phone' => '0590000009', 'email' => 'b@example.com']);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put(route('members.update', $member), ['name' => 'اسم', 'phone' => '0590000001', 'email' => 'a@example.com'])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)->from('/')
            ->put(route('members.update', $member), ['name' => 'اسم', 'phone' => '0590000009', 'email' => 'b@example.com'])
            ->assertSessionHasErrors(['phone', 'email']);

        $this->assertSame('0590000001', $member->fresh()->phone);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function invalidEdits(): array
    {
        return [
            'empty' => [['name' => '', 'phone' => ''], ['name', 'phone']],
            'bad email' => [['name' => 'اسم', 'phone' => '0591234567', 'email' => 'not-an-email'], ['email']],
            'too long' => [['name' => str_repeat('a', 256), 'phone' => str_repeat('1', 31)], ['name', 'phone']],
            'arrays' => [['name' => ['x'], 'phone' => ['y']], ['name', 'phone']],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $errors
     */
    #[DataProvider('invalidEdits')]
    public function test_edit_validation_rejects_invalid_data(array $data, array $errors): void
    {
        $member = Member::factory()->create();
        $before = $this->snapshot();

        $this->actingAs($this->admin())->from('/')
            ->put(route('members.update', $member), $data)
            ->assertRedirect('/')
            ->assertSessionHasErrors($errors);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_editing_changes_no_status_subscription_or_payment(): void
    {
        $member = Member::factory()->inactive()->create();
        $subscription = Subscription::factory()->for($member)->create();
        Payment::factory()->for($member)->for($subscription)->create(['status' => 'paid', 'payment_method' => 'cash', 'paid_at' => now()]);
        $before = $this->snapshot();

        $this->actingAs($this->admin())
            ->put(route('members.update', $member), ['name' => 'اسم', 'phone' => '0591111111', 'status' => 'active']);

        $after = $this->snapshot();
        $this->assertSame('inactive', $member->fresh()->status);
        $this->assertSame($before['subscriptions'], $after['subscriptions']);
        $this->assertSame($before['payments'], $after['payments']);
    }

    // ---- Activate / deactivate (tests 5, 6, 7) -------------------------

    public function test_cashier_can_deactivate_and_reactivate_a_member(): void
    {
        $member = Member::factory()->create();
        $cashier = $this->cashier();

        $this->actingAs($cashier)
            ->post(route('members.status', $member), ['status' => 'inactive'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');
        $this->assertSame('inactive', $member->fresh()->status);

        $this->actingAs($cashier)->get('/')->assertSee('معطّل')->assertSee('تفعيل');

        $this->actingAs($cashier)
            ->post(route('members.status', $member), ['status' => 'active'])
            ->assertSessionHas('success', 'تم تفعيل المشترك.');
        $this->assertSame('active', $member->fresh()->status);
    }

    public function test_status_must_be_valid_and_must_change(): void
    {
        $member = Member::factory()->create();
        $admin = $this->admin();

        $this->actingAs($admin)->from('/')
            ->post(route('members.status', $member), ['status' => 'banned'])
            ->assertSessionHasErrors('status');

        $this->actingAs($admin)->from('/')
            ->post(route('members.status', $member), ['status' => 'active'])
            ->assertSessionHasErrors(['error' => 'هذا المشترك مفعّل بالفعل.']);
    }

    public function test_deactivating_keeps_the_member_subscriptions_and_payments(): void
    {
        $member = Member::factory()->create();
        $active = Subscription::factory()->for($member)->create(['status' => 'active']);
        Payment::factory()->for($member)->for($active)->create(['status' => 'paid', 'payment_method' => 'card', 'paid_at' => now()]);
        Payment::factory()->for($member)->create(['status' => 'unpaid', 'subscription_id' => null]);
        $before = $this->snapshot();

        $this->actingAs($this->cashier())->post(route('members.status', $member), ['status' => 'inactive']);

        $after = $this->snapshot();
        $this->assertSame($before['subscriptions'], $after['subscriptions']);
        $this->assertSame($before['payments'], $after['payments']);
        $this->assertNotSoftDeleted($member);
    }

    public function test_an_inactive_member_cannot_get_a_new_subscription_or_renewal(): void
    {
        $member = Member::factory()->inactive()->create();
        $plan = Plan::factory()->create();
        $subscription = Subscription::factory()->for($member)->for($plan)->create(['status' => 'active']);
        $cashier = $this->cashier();
        $before = $this->snapshot();

        $this->actingAs($cashier)->from('/')
            ->post(route('subscriptions.store'), ['member_id' => $member->id, 'plan_id' => $plan->id])
            ->assertSessionHasErrors(['error' => 'هذا المشترك معطّل. يجب تفعيله قبل إنشاء اشتراك أو تجديده.']);

        $this->actingAs($cashier)->from('/')
            ->post(route('subscriptions.renew', $subscription))
            ->assertSessionHasErrors(['error' => 'هذا المشترك معطّل. يجب تفعيله قبل إنشاء اشتراك أو تجديده.']);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_an_inactive_member_can_still_settle_an_existing_invoice(): void
    {
        $member = Member::factory()->create();
        $plan = Plan::factory()->create(['duration_days' => 30]);
        $subscription = app(SubscriptionService::class)->createSubscription($member, $plan, User::factory()->cashier()->create());
        $member->update(['status' => 'inactive']);
        $invoice = $subscription->payments()->sole();

        $this->actingAs($this->cashier())
            ->post(route('payments.pay', $invoice), ['payment_method' => 'cash'])
            ->assertSessionHas('success');

        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('active', $subscription->fresh()->status);
    }

    public function test_inactive_members_are_not_offered_in_the_create_subscription_form(): void
    {
        Member::factory()->create(['name' => 'عضو نشط']);
        Member::factory()->inactive()->create(['name' => 'عضو معطل']);

        $response = $this->actingAs($this->cashier())->get('/')->assertOk();

        $this->assertSame(['عضو نشط'], $response->viewData('memberOptions')->pluck('name')->all());
        $response->assertSee('عضو معطل'); // still listed in the members table
    }

    // ---- Delete (tests 8, 9, 10, 11) -----------------------------------

    public function test_delete_is_a_soft_delete(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($this->admin())
            ->delete(route('members.destroy', $member))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'تم حذف المشترك.');

        $this->assertSoftDeleted($member);
        $this->assertSame(1, DB::table('members')->count());
        $this->assertNotNull(DB::table('members')->value('deleted_at'));
    }

    public function test_a_deleted_member_is_hidden_from_the_normal_lists(): void
    {
        $kept = Member::factory()->create(['name' => 'باقٍ']);
        $deleted = Member::factory()->create(['name' => 'محذوف تماماً']);
        app(MemberService::class)->deleteMember($deleted);

        $response = $this->actingAs($this->admin())->get('/')->assertOk();

        $this->assertSame([$kept->id], $response->viewData('members')->pluck('id')->all());
        $this->assertSame([$kept->id], $response->viewData('memberOptions')->pluck('id')->all());
        $this->assertSame(1, $response->viewData('stats')['members']);
        $response->assertDontSee('محذوف تماماً');
        $this->assertSame(1, Member::count());
        $this->assertSame(2, Member::withTrashed()->count());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function blockingSubscriptionStatuses(): array
    {
        return ['active' => ['active'], 'frozen' => ['frozen'], 'pending' => ['pending']];
    }

    #[DataProvider('blockingSubscriptionStatuses')]
    public function test_a_member_with_a_running_subscription_cannot_be_deleted(string $status): void
    {
        $member = Member::factory()->create();
        Subscription::factory()->for($member)->create(['status' => $status, 'frozen_at' => $status === 'frozen' ? now() : null]);
        $before = $this->snapshot();

        $this->actingAs($this->admin())->from('/')
            ->delete(route('members.destroy', $member))
            ->assertSessionHasErrors(['error' => 'لا يمكن حذف مشترك لديه اشتراك نشط أو مجمد أو بانتظار الدفع. يمكنك تعطيله بدلاً من ذلك.']);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_member_with_unpaid_dues_cannot_be_deleted(): void
    {
        $member = Member::factory()->create();
        Subscription::factory()->for($member)->expired()->create();
        Payment::factory()->for($member)->create(['status' => 'unpaid', 'amount' => 30, 'subscription_id' => null]);
        $before = $this->snapshot();

        $this->actingAs($this->admin())->from('/')
            ->delete(route('members.destroy', $member))
            ->assertSessionHasErrors(['error' => 'لا يمكن حذف مشترك لديه مستحقات غير مسددة بقيمة: 30']);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_member_with_only_completed_history_can_be_deleted_and_the_history_is_kept(): void
    {
        $member = Member::factory()->create(['name' => 'عضو سابق']);
        $expired = Subscription::factory()->for($member)->expired()->create();
        $cancelled = Subscription::factory()->for($member)->cancelled()->create();
        Payment::factory()->for($member)->for($expired)->create(['status' => 'paid', 'payment_method' => 'cash', 'paid_at' => now()->subMonth()]);
        Payment::factory()->for($member)->for($cancelled)->create(['status' => 'refunded', 'payment_method' => 'card', 'paid_at' => now()->subMonth()]);
        $before = $this->snapshot();

        $this->actingAs($this->admin())
            ->delete(route('members.destroy', $member))
            ->assertSessionHas('success', 'تم حذف المشترك.');

        $after = $this->snapshot();
        $this->assertSoftDeleted($member);
        $this->assertSame($before['subscriptions'], $after['subscriptions']);
        $this->assertSame($before['payments'], $after['payments']);
        $this->assertSame(2, Payment::count());

        // The history still shows the member, marked as deleted.
        $this->assertSame('عضو سابق', Payment::first()->member->name);
        $this->actingAs($this->admin())->get('/')
            ->assertOk()
            ->assertSee('عضو سابق')
            ->assertSee('محذوف');
    }

    public function test_a_deleted_member_cannot_be_used_again(): void
    {
        $member = Member::factory()->create();
        $plan = Plan::factory()->create();
        $old = Subscription::factory()->for($member)->for($plan)->expired()->create();
        $admin = $this->admin();
        $this->actingAs($admin)->delete(route('members.destroy', $member))->assertSessionHas('success');

        $this->actingAs($admin)->put(route('members.update', $member), ['name' => 'x', 'phone' => '0591234567'])->assertNotFound();
        $this->actingAs($admin)->post(route('members.status', $member), ['status' => 'inactive'])->assertNotFound();
        $this->actingAs($admin)->delete(route('members.destroy', $member))->assertNotFound();

        $this->actingAs($admin)->from('/')
            ->post(route('subscriptions.store'), ['member_id' => $member->id, 'plan_id' => $plan->id])
            ->assertSessionHasErrors('member_id');

        $this->actingAs($admin)->from('/')
            ->post(route('subscriptions.renew', $old))
            ->assertSessionHasErrors(['error' => 'هذا المشترك محذوف.']);

        $this->expectException(BusinessRuleException::class);
        app(SubscriptionService::class)->createSubscription($member, $plan, User::factory()->cashier()->create());
    }

    public function test_delete_rechecks_on_the_locked_row_not_the_stale_model(): void
    {
        $member = Member::factory()->create();
        $stale = Member::find($member->id);

        // An unpaid subscription is created after the page was loaded.
        app(SubscriptionService::class)->createSubscription($member, Plan::factory()->create(), User::factory()->cashier()->create());

        try {
            app(MemberService::class)->deleteMember($stale);
            $this->fail('Delete should have been refused.');
        } catch (BusinessRuleException) {
        }

        $this->assertNotSoftDeleted($member);
    }

    // ---- Errors ----------------------------------------------------------

    public function test_unexpected_errors_on_member_actions_show_only_the_safe_message(): void
    {
        $member = Member::factory()->create();
        $secret = 'SQLSTATE[HY000]: secret_tbl /var/www/app';

        $this->mock(MemberService::class, function ($mock) use ($secret) {
            $mock->shouldReceive('updateMember', 'setStatus', 'deleteMember')
                ->andThrow(new RuntimeException($secret));
        });

        $admin = $this->admin();

        foreach (['edit', 'deactivate', 'delete'] as $operation) {
            [$method, $url, $data] = $this->requestFor($operation, $member);
            $response = $this->actingAs($admin)->from('/')->{$method}($url, $data)->assertRedirect('/');

            $this->followRedirects($response)
                ->assertOk()
                ->assertSee(UnexpectedErrorHandling::message())
                ->assertDontSee('SQLSTATE')
                ->assertDontSee('secret_tbl');
        }
    }
}
