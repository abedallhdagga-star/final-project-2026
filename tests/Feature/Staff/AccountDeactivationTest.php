<?php

namespace Tests\Feature\Staff;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class AccountDeactivationTest extends StaffTestCase
{
    public function test_a_deactivated_account_cannot_sign_in(): void
    {
        $user = User::factory()->cashier()->inactive()->create(['email' => 'off@example.test']);

        $jar = [];
        $this->follow($jar, $this->send($jar, 'POST', route('login.store'), ['email' => 'off@example.test', 'password' => self::PASSWORD], route('login')))
            ->assertSee('تم تعطيل هذا الحساب. تواصل مع المدير.');
        $this->assertSignedOut($jar);

        // A wrong password gets the generic message (status not revealed).
        $this->follow($jar, $this->send($jar, 'POST', route('login.store'), ['email' => 'off@example.test', 'password' => 'wrong-password'], route('login')))
            ->assertSee('البريد الإلكتروني أو كلمة المرور غير صحيحة.')
            ->assertDontSee('تم تعطيل هذا الحساب');
        $this->assertFalse($user->fresh()->is_active);
    }

    public function test_deactivation_ends_open_sessions_and_remember_me(): void
    {
        $admin = User::factory()->admin()->create();
        $cashier = User::factory()->cashier()->create();
        $desk = $this->signIn($cashier);
        $phone = $this->signIn($cashier, remember: true);
        $this->assertArrayHasKey(auth()->guard()->getRecallerName(), $phone);
        $this->assertSame(2, DB::table('sessions')->where('user_id', $cashier->id)->count());
        $oldToken = $cashier->fresh()->remember_token;

        $adminJar = $this->signIn($admin);
        $this->follow($adminJar, $this->send($adminJar, 'POST', route('staff.status', $cashier), ['active' => '0'])
            ->assertRedirect(route('staff.index')))->assertSee('تم تعطيل الحساب وإنهاء جلساته.');

        $cashier->refresh();
        $this->assertFalse($cashier->is_active);
        $this->assertSame($admin->id, $cashier->deactivated_by);
        $this->assertNotNull($cashier->deactivated_at);
        $this->assertNotSame($oldToken, $cashier->remember_token);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $cashier->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $admin->id)->count());

        $this->assertSignedOut($desk);
        // Only the remember-me cookie is left on the phone: refused too.
        $phone = array_intersect_key($phone, [auth()->guard()->getRecallerName() => true]);
        $this->assertSignedOut($phone);
        $this->assertSignedIn($adminJar);
    }

    public function test_a_session_that_survives_is_signed_out_on_its_next_request(): void
    {
        // A session that wasn't deleted (another session driver, or an
        // account changed outside StaffService): the per-request check signs
        // it out anyway.
        $cashier = User::factory()->cashier()->create();
        $jar = $this->signIn($cashier);
        $this->assertSignedIn($jar);

        DB::table('users')->where('id', $cashier->id)->update(['is_active' => false]);

        $this->follow($jar, $this->send($jar, 'GET', '/')->assertRedirect(route('login')))
            ->assertSee('تم تعطيل هذا الحساب. تواصل مع المدير.');
        $this->assertSignedOut($jar);
        $this->send($jar, 'POST', route('members.store'), ['name' => 'x', 'phone' => '0590000001'])->assertRedirect(route('login'));
        $this->assertDatabaseMissing('members', ['phone' => '0590000001']);
    }

    public function test_a_deactivated_account_has_no_abilities(): void
    {
        $admin = User::factory()->admin()->inactive()->create();

        foreach (['view-dashboard', 'manage-staff', 'record-payment', 'view-reports', 'change-own-password'] as $ability) {
            $this->assertFalse($admin->can($ability), $ability);
        }
    }

    public function test_reactivation_allows_signing_in_again_without_old_sessions(): void
    {
        $admin = User::factory()->admin()->create();
        $cashier = User::factory()->cashier()->create();
        $old = $this->signIn($cashier);
        $adminJar = $this->signIn($admin);

        $this->send($adminJar, 'POST', route('staff.status', $cashier), ['active' => '0'])->assertRedirect();
        $this->follow($adminJar, $this->send($adminJar, 'POST', route('staff.status', $cashier), ['active' => '1']))
            ->assertSee('تمت إعادة تفعيل الحساب.');

        $this->assertTrue($cashier->fresh()->is_active);
        $this->assertSignedOut($old); // the old session is not restored
        $new = $this->signIn($cashier);
        $this->assertSignedIn($new);
    }

    public function test_status_changes_that_change_nothing_are_refused(): void
    {
        $admin = User::factory()->admin()->create();
        $cashier = User::factory()->cashier()->create();

        $this->actingAs($admin)->from(route('staff.index'))->post(route('staff.status', $cashier), ['active' => '1'])
            ->assertSessionHasErrors(['error' => 'هذا الحساب فعّال بالفعل.']);
        $this->actingAs($admin)->from(route('staff.index'))->post(route('staff.status', $cashier), ['active' => 'maybe'])
            ->assertSessionHasErrors(['active' => 'الطلب غير صالح.']);
    }
}
