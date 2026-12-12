<?php

namespace Tests\Feature\Staff;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use LogicException;

class StaffManagementTest extends StaffTestCase
{
    public function test_admin_sees_the_staff_list(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'المدير']);
        User::factory()->cashier()->create(['name' => 'كاشير أول', 'email' => 'c1@example.test']);
        $off = User::factory()->cashier()->inactive()->create(['name' => 'كاشير معطّل', 'deactivated_by' => $admin->id]);

        $this->actingAs($admin)->get(route('staff.index'))
            ->assertOk()
            ->assertSee('<html lang="ar" dir="rtl">', false)
            ->assertSee('كاشير أول')
            ->assertSee('c1@example.test')
            ->assertSee('كاشير معطّل')
            ->assertSee('معطّل')
            ->assertSeeText('بواسطة المدير')
            ->assertDontSee(Hash::make('x')) // no password data at all
            ->assertDontSee($off->password);
    }

    public function test_admin_creates_an_account_that_must_change_its_password(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('staff.store'), [
            'name' => 'سارة', 'email' => 'sara@example.test', 'role' => 'cashier',
            'password' => 'temporary-pass', 'password_confirmation' => 'temporary-pass',
            'is_active' => '0', 'must_change_password' => '0', 'deactivated_by' => $admin->id, // ignored
        ])->assertRedirect(route('staff.index'))->assertSessionHas('success');

        $user = User::where('email', 'sara@example.test')->sole();
        $this->assertSame(['سارة', 'cashier', true, true, null], [$user->name, $user->role, $user->is_active, $user->must_change_password, $user->deactivated_by]);
        $this->assertTrue(Hash::check('temporary-pass', $user->password));
        $this->assertNotSame('temporary-pass', $user->getRawOriginal('password'));
    }

    public function test_account_creation_is_validated(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->create(['email' => 'taken@example.test']);

        $this->actingAs($admin)->from(route('staff.index'))->post(route('staff.store'), [
            'name' => '', 'email' => 'taken@example.test', 'role' => 'owner', 'password' => 'short', 'password_confirmation' => 'other',
        ])->assertSessionHasErrors([
            'name' => 'يجب إدخال اسم الموظف.',
            'email' => 'هذا البريد الإلكتروني مستخدم لحساب آخر.',
            'role' => 'الدور غير صالح.',
            'password' => 'يجب ألا تقل كلمة المرور عن 10 أحرف.',
        ]);
        $this->assertSame(2, User::count());
    }

    public function test_admin_edits_name_and_role(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->cashier()->create(['email' => 'keep@example.test']);

        $this->actingAs($admin)->put(route('staff.update', $user), [
            'name' => 'اسم جديد', 'role' => 'admin', 'email' => 'changed@example.test', 'is_active' => '0',
        ])->assertRedirect(route('staff.index'));

        $user->refresh();
        $this->assertSame(['اسم جديد', 'admin', 'keep@example.test', true], [$user->name, $user->role, $user->email, $user->is_active]);

        $this->actingAs($admin)->put(route('staff.update', $user), ['name' => 'اسم جديد', 'role' => 'cashier'])->assertRedirect();
        $this->assertSame('cashier', $user->fresh()->role);
    }

    public function test_cashiers_and_guests_cannot_reach_staff_management(): void
    {
        $cashier = User::factory()->cashier()->create();
        $other = User::factory()->cashier()->create();
        $before = DB::table('users')->orderBy('id')->get()->toArray();

        $requests = [
            ['GET', route('staff.index'), []],
            ['POST', route('staff.store'), ['name' => 'x', 'email' => 'x@example.test', 'role' => 'admin', 'password' => 'aaaaaaaaaa', 'password_confirmation' => 'aaaaaaaaaa']],
            ['PUT', route('staff.update', $other), ['name' => 'x', 'role' => 'admin']],
            ['PUT', route('staff.update', $cashier), ['name' => 'x', 'role' => 'admin']], // self-promotion
            ['POST', route('staff.status', $other), ['active' => '0']],
            ['POST', route('staff.password', $other), ['password' => 'aaaaaaaaaa', 'password_confirmation' => 'aaaaaaaaaa']],
        ];

        foreach ($requests as [$method, $uri, $data]) {
            $this->actingAs($cashier)->call($method, $uri, $data)->assertForbidden();
            $this->app['auth']->forgetGuards();
            $this->call($method, $uri, $data)->assertRedirect(route('login'));
        }

        $this->assertEquals($before, DB::table('users')->orderBy('id')->get()->toArray());
        $this->actingAs($cashier)->get('/')->assertOk()->assertDontSee(route('staff.index'));
    }

    public function test_admins_see_the_staff_link_and_everyone_the_password_link(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get('/')
            ->assertSee(route('staff.index'))->assertSee(route('account.password.edit'));
        $this->actingAs(User::factory()->cashier()->create())->get('/')
            ->assertDontSee(route('staff.index'))->assertSee(route('account.password.edit'));
    }

    public function test_no_account_can_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->cashier()->create();

        $this->actingAs($admin)->delete('/staff/'.$user->id)->assertStatus(405);
        $staffRoutes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'staff'));
        $this->assertFalse($staffRoutes->contains(fn ($r) => in_array('DELETE', $r->methods(), true)));

        try {
            $user->delete();
            $this->fail('A staff account was deleted.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('cannot be deleted', $e->getMessage());
        }
        $this->assertNotNull($user->fresh());
    }

    public function test_role_and_status_are_not_mass_assignable(): void
    {
        $user = new User(['name' => 'x', 'email' => 'x@example.test', 'password' => 'aaaaaaaaaa', 'role' => 'admin', 'is_active' => false, 'must_change_password' => false, 'deactivated_by' => 1]);

        $this->assertNull($user->role);
        $this->assertTrue($user->is_active);
        $this->assertNull($user->deactivated_by);
    }
}
