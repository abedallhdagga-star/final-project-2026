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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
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

    // ---- Permissions -------------------------------------------------

    public function test_cashier_cannot_edit_deactivate_or_delete_members(): void
    {
        $member = Member::factory()->create(['name' => 'قديم', 'phone' => '0590000001']);
        $cashier = $this->cashier();
        $before = $member->fresh()->toArray();

        $this->actingAs($cashier)
            ->put(route('members.update', $member), ['name' => 'جديد', 'phone' => '0590000002'])
            ->assertForbidden()->assertSee('ليست لديك صلاحية');
        $this->actingAs($cashier)
            ->post(route('members.status', $member), ['status' => 'inactive'])
            ->assertForbidden();
        $this->actingAs($cashier)
            ->delete(route('members.destroy', $member))
            ->assertForbidden();

        $this->assertSame($before, $member->fresh()->toArray());
    }

    public function test_guests_are_sent_to_login(): void
    {
        $member = Member::factory()->create();

        $this->put(route('members.update', $member), ['name' => 'x', 'phone' => '1'])->assertRedirect(route('login'));
        $this->post(route('members.status', $member), ['status' => 'inactive'])->assertRedirect(route('login'));
        $this->delete(route('members.destroy', $member))->assertRedirect(route('login'));

        $this->assertNotSoftDeleted($member);
    }

    public function test_member_actions_are_hidden_from_cashiers(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($this->cashier())->get('/')
            ->assertOk()
            ->assertSee('نشط')
            ->assertDontSee(route('members.update', $member), false)
            ->assertDontSee(route('members.status', $member), false);

        $this->actingAs($this->admin())->get('/')
            ->assertOk()
            ->assertSee(route('members.update', $member), false)
            ->assertSee(route('members.status', $member), false)
            ->assertSee('حذف');
    }

    // ---- Edit ----------------------------------------------------------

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

    public function test_editing_keeps_own_phone_and_email_but_refuses_another_members(): void
    {
        $member = Member::factory()->create(['phone' => '0590000001', 'email' => 'a@example.com']);
        Member::factory()->create(['phone' => '0590000009', 'email' => 'b@example.com']);
        $admin = $this->admin();

        // Same phone and email as before: allowed.
        $this->actingAs($admin)
            ->put(route('members.update', $member), ['name' => 'اسم', 'phone' => '0590000001', 'email' => 'a@example.com'])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->from('/')
            ->put(route('members.update', $member), ['name' => 'اسم', 'phone' => '0590000009', 'email' => 'b@example.com'])
            ->assertSessionHasErrors(['phone', 'email']);

        $this->assertSame('0590000001', $member->fresh()->phone);
    }

    public function test_edit_validation(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($this->admin())
            ->from('/')
            ->put(route('members.update', $member), ['name' => '', 'phone' => '', 'email' => 'not-an-email'])
            ->assertSessionHasErrors(['name', 'phone', 'email']);
    }

    public function test_editing_does_not_change_status_or_financial_records(): void
    {
        $member = Member::factory()->inactive()->create();
        $payment = Payment::factory()->for($member)->create(['status' => 'paid', 'payment_method' => 'cash', 'paid_at' => now()]);
        $paymentBefore = $payment->fresh()->toArray();

        $this->actingAs($this->admin())
            ->put(route('members.update', $member), ['name' => 'اسم', 'phone' => '0591111111', 'status' => 'active']);

        $this->assertSame('inactive', $member->fresh()->status);
        $this->assertSame($paymentBefore, $payment->fresh()->toArray());
    }

    // ---- Activate / deactivate ----------------------------------------

    public function test_admin_can_deactivate_and_reactivate_a_member(): void
    {
        $member = Member::factory()->create();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('members.status', $member), ['status' => 'inactive'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');
        $this->assertSame('inactive', $member->fresh()->status);

        $this->actingAs($admin)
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

    public function test_an_inactive_member_cannot_get_a_new_subscription_or_renewal(): void
    {
        $member = Member::factory()->inactive()->create();
        $plan = Plan::factory()->create();
        $subscription = Subscription::factory()->for($member)->for($plan)->create(['status' => 'active']);
        $cashier = $this->cashier();

        $this->actingAs($cashier)->from('/')
            ->post(route('subscriptions.store'), ['member_id' => $member->id, 'plan_id' => $plan->id])
            ->assertSessionHasErrors(['error' => 'هذا المشترك معطّل. يجب تفعيله قبل إنشاء اشتراك أو تجديده.']);

        $this->actingAs($cashier)->from('/')
            ->post(route('subscriptions.renew', $subscription))
            ->assertSessionHasErrors('error');

        $this->assertSame(1, Subscription::count());
        $this->assertSame(0, Payment::count());
    }

    public function test_an_inactive_member_can_still_pay_an_existing_invoice(): void
    {
        $member = Member::factory()->create();
        $plan = Plan::factory()->create(['duration_days' => 30]);
        $subscription = app(SubscriptionService::class)->createSubscription($member, $plan);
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

        $options = $response->viewData('memberOptions')->pluck('name')->all();
        $this->assertSame(['عضو نشط'], $options);
        $response->assertSee('معطّل'); // still listed in the members table
    }

    // ---- Delete ----------------------------------------------------------

    public function test_admin_can_soft_delete_a_member_without_financial_records(): void
    {
        $member = Member::factory()->create(['name' => 'بلا سجلات']);

        $this->actingAs($this->admin())
            ->delete(route('members.destroy', $member))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'تم حذف المشترك.');

        $this->assertSoftDeleted($member);
        $this->assertSame(1, Member::withTrashed()->count());

        $this->actingAs($this->admin())->get('/')->assertOk()->assertDontSee('بلا سجلات');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function paymentStatuses(): array
    {
        return ['paid' => ['paid'], 'unpaid' => ['unpaid'], 'refunded' => ['refunded']];
    }

    #[DataProvider('paymentStatuses')]
    public function test_a_member_with_any_payment_cannot_be_deleted(string $status): void
    {
        $member = Member::factory()->create();
        Payment::factory()->for($member)->create(['status' => $status, 'subscription_id' => null]);

        $this->actingAs($this->admin())->from('/')
            ->delete(route('members.destroy', $member))
            ->assertSessionHasErrors(['error' => 'لا يمكن حذف مشترك لديه اشتراكات أو سجلات مالية. يمكنك تعطيله بدلاً من ذلك.']);

        $this->assertNotSoftDeleted($member);
        $this->assertSame(1, Payment::count());
    }

    public function test_a_member_with_a_subscription_cannot_be_deleted(): void
    {
        $member = Member::factory()->create();
        Subscription::factory()->for($member)->cancelled()->create();

        $this->actingAs($this->admin())->from('/')
            ->delete(route('members.destroy', $member))
            ->assertSessionHasErrors('error');

        $this->assertNotSoftDeleted($member);
    }

    public function test_a_deleted_member_cannot_be_used_again(): void
    {
        $member = Member::factory()->create();
        $plan = Plan::factory()->create();
        $admin = $this->admin();
        $this->actingAs($admin)->delete(route('members.destroy', $member));

        // Routes no longer find the member.
        $this->actingAs($admin)->put(route('members.update', $member), ['name' => 'x', 'phone' => '1'])->assertNotFound();
        $this->actingAs($admin)->delete(route('members.destroy', $member))->assertNotFound();

        // And the create form rejects it.
        $this->actingAs($admin)->from('/')
            ->post(route('subscriptions.store'), ['member_id' => $member->id, 'plan_id' => $plan->id])
            ->assertSessionHasErrors('member_id');

        // The service refuses it too, even if called with a stale model.
        $this->expectException(BusinessRuleException::class);
        app(SubscriptionService::class)->createSubscription($member, $plan);
    }

    public function test_delete_rechecks_on_the_locked_row_not_the_stale_model(): void
    {
        $member = Member::factory()->create();
        $stale = Member::find($member->id);

        // A subscription is created after the page was loaded.
        app(SubscriptionService::class)->createSubscription($member, Plan::factory()->create());

        try {
            app(MemberService::class)->deleteMember($stale);
            $this->fail('Delete should have been refused.');
        } catch (BusinessRuleException) {
        }

        $this->assertNotSoftDeleted($member);
    }

    public function test_deleting_never_removes_rows_from_the_database(): void
    {
        $member = Member::factory()->create();

        app(MemberService::class)->deleteMember($member);

        $this->assertSame(1, DB::table('members')->count());
        $this->assertNotNull(DB::table('members')->value('deleted_at'));
    }

    // ---- Errors ----------------------------------------------------------

    public function test_unexpected_errors_on_member_actions_show_only_the_safe_message(): void
    {
        $member = Member::factory()->create();
        $secret = 'SQLSTATE[HY000]: secret_tbl /var/www/app';

        $this->mock(MemberService::class, function ($mock) use ($secret) {
            $mock->shouldReceive('updateMember', 'setStatus', 'deleteMember')
                ->andThrow(new \RuntimeException($secret));
        });

        $admin = $this->admin();
        $requests = [
            fn () => $this->actingAs($admin)->from('/')->put(route('members.update', $member), ['name' => 'اسم', 'phone' => '0591234567']),
            fn () => $this->actingAs($admin)->from('/')->post(route('members.status', $member), ['status' => 'inactive']),
            fn () => $this->actingAs($admin)->from('/')->delete(route('members.destroy', $member)),
        ];

        foreach ($requests as $send) {
            $response = $send()->assertRedirect('/');

            $this->followRedirects($response)
                ->assertOk()
                ->assertSee(UnexpectedErrorHandling::MESSAGE)
                ->assertDontSee('SQLSTATE')
                ->assertDontSee('secret_tbl');
        }
    }
}
