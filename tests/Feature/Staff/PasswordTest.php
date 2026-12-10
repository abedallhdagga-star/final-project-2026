<?php

namespace Tests\Feature\Staff;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class PasswordTest extends StaffTestCase
{
    private const NEW = 'my-new-password-1';

    public function test_staff_change_their_own_password(): void
    {
        $cashier = User::factory()->cashier()->create();
        $jar = $this->signIn($cashier);

        $this->send($jar, 'GET', route('account.password.edit'))->assertOk()->assertSee('تغيير كلمة المرور');
        $this->follow($jar, $this->send($jar, 'PUT', route('account.password.update'), [
            'current_password' => self::PASSWORD, 'password' => self::NEW, 'password_confirmation' => self::NEW,
        ])->assertRedirect(route('dashboard')))->assertOk()->assertSee('تم تغيير كلمة المرور');

        $this->assertTrue(Hash::check(self::NEW, $cashier->fresh()->password));
        $this->assertSignedIn($jar); // this device stays signed in

        // The new password works, the old one doesn't.
        $this->signIn($cashier, password: self::NEW);
        $other = [];
        $this->send($other, 'POST', route('login.store'), ['email' => $cashier->email, 'password' => self::PASSWORD]);
        $this->assertSignedOut($other);
    }

    public function test_wrong_current_password_is_refused(): void
    {
        $cashier = User::factory()->cashier()->create();
        $jar = $this->signIn($cashier);

        $this->follow($jar, $this->send($jar, 'PUT', route('account.password.update'), [
            'current_password' => 'not-my-password', 'password' => self::NEW, 'password_confirmation' => self::NEW,
        ], route('account.password.edit')))->assertSee('كلمة المرور الحالية غير صحيحة.');

        $this->assertTrue(Hash::check(self::PASSWORD, $cashier->fresh()->password));
    }

    public function test_short_or_unconfirmed_passwords_are_refused(): void
    {
        $cashier = User::factory()->cashier()->create();
        $jar = $this->signIn($cashier);

        $this->follow($jar, $this->send($jar, 'PUT', route('account.password.update'), [
            'current_password' => self::PASSWORD, 'password' => '123456789', 'password_confirmation' => '123456789',
        ], route('account.password.edit')))->assertSee('يجب ألا تقل كلمة المرور عن 10 أحرف.');
        $this->follow($jar, $this->send($jar, 'PUT', route('account.password.update'), [
            'current_password' => self::PASSWORD, 'password' => self::NEW, 'password_confirmation' => 'something-else',
        ], route('account.password.edit')))->assertSee('تأكيد كلمة المرور غير مطابق.');
        $this->follow($jar, $this->send($jar, 'PUT', route('account.password.update'), [
            'current_password' => self::PASSWORD, 'password' => '1234567890', 'password_confirmation' => '1234567890',
        ], route('account.password.edit')))->assertSee('تم تغيير كلمة المرور');

        $this->assertTrue(Hash::check('1234567890', $cashier->fresh()->password)); // exactly 10 is enough
    }

    public function test_changing_the_password_ends_other_sessions_and_remember_me(): void
    {
        $cashier = User::factory()->cashier()->create();
        $here = $this->signIn($cashier);
        $there = $this->signIn($cashier);
        $phone = $this->signIn($cashier, remember: true);
        $recaller = auth()->guard()->getRecallerName();
        $phoneRememberOnly = array_intersect_key($phone, [$recaller => true]);
        $oldToken = $cashier->fresh()->remember_token;

        $this->send($here, 'PUT', route('account.password.update'), [
            'current_password' => self::PASSWORD, 'password' => self::NEW, 'password_confirmation' => self::NEW,
        ])->assertRedirect(route('dashboard'));

        $this->assertNotSame($oldToken, $cashier->fresh()->remember_token);
        $this->assertSame(1, DB::table('sessions')->where('user_id', $cashier->id)->count());
        $this->assertSignedIn($here);
        $this->assertSignedOut($there);
        $this->assertSignedOut($phone);
        $this->assertSignedOut($phoneRememberOnly);
    }

    public function test_a_password_set_by_an_admin_must_be_changed_at_next_sign_in(): void
    {
        $admin = User::factory()->admin()->create();
        $cashier = User::factory()->cashier()->create();
        $cashierDevice = $this->signIn($cashier, remember: true);
        $adminJar = $this->signIn($admin);

        $this->follow($adminJar, $this->send($adminJar, 'POST', route('staff.password', $cashier), [
            'password' => 'set-by-admin-1', 'password_confirmation' => 'set-by-admin-1', 'current_password' => 'ignored',
        ]))->assertSee('تم تعيين كلمة مرور جديدة');

        $cashier->refresh();
        $this->assertTrue($cashier->must_change_password);
        $this->assertTrue(Hash::check('set-by-admin-1', $cashier->password));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $cashier->id)->count());
        $this->assertSignedOut($cashierDevice);
        $this->assertDontSeeInDatabase('set-by-admin-1');

        // Next sign-in: every page leads to the password page until changed.
        $jar = [];
        $this->send($jar, 'POST', route('login.store'), ['email' => $cashier->email, 'password' => 'set-by-admin-1'])->assertRedirect(route('dashboard'));
        $this->send($jar, 'GET', '/')->assertRedirect(route('account.password.edit'));
        $this->send($jar, 'GET', route('reports.index'))->assertRedirect(route('account.password.edit'));
        $this->send($jar, 'POST', route('members.store'), ['name' => 'x', 'phone' => '0590000002'])->assertRedirect(route('account.password.edit'));
        $this->assertDatabaseMissing('members', ['phone' => '0590000002']);
        $this->send($jar, 'GET', route('account.password.edit'))->assertOk()->assertSee('عُيّنت لك كلمة مرور من المدير');

        $this->send($jar, 'PUT', route('account.password.update'), [
            'current_password' => 'set-by-admin-1', 'password' => self::NEW, 'password_confirmation' => self::NEW,
        ])->assertRedirect(route('dashboard'));
        $this->assertFalse($cashier->fresh()->must_change_password);
        $this->assertSignedIn($jar);
    }

    public function test_a_new_account_must_change_its_password_and_can_sign_out(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->post(route('staff.store'), [
            'name' => 'جديد', 'email' => 'new@example.test', 'role' => 'cashier', 'password' => 'first-password', 'password_confirmation' => 'first-password',
        ]);

        $jar = [];
        $this->send($jar, 'POST', route('login.store'), ['email' => 'new@example.test', 'password' => 'first-password']);
        $this->send($jar, 'GET', '/')->assertRedirect(route('account.password.edit'));
        $this->send($jar, 'POST', route('logout'))->assertRedirect(route('login'));
        $this->assertSignedOut($jar);
    }

    public function test_the_new_password_must_differ_from_the_current_one(): void
    {
        $cashier = User::factory()->cashier()->create(['password' => self::NEW]);
        $jar = $this->signIn($cashier, password: self::NEW);

        $this->follow($jar, $this->send($jar, 'PUT', route('account.password.update'), [
            'current_password' => self::NEW, 'password' => self::NEW, 'password_confirmation' => self::NEW,
        ], route('account.password.edit')))->assertSee('يجب أن تختلف كلمة المرور الجديدة عن الحالية.');
    }

    private function assertDontSeeInDatabase(string $plain): void
    {
        foreach (['users', 'sessions'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString($plain, json_encode($row), "Plain password stored in {$table}.");
            }
        }
    }
}
