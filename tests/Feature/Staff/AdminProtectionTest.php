<?php

namespace Tests\Feature\Staff;

use App\Exceptions\BusinessRuleException;
use App\Models\User;
use App\Services\StaffService;

/**
 * There is always at least one active admin. The acting admin must be an
 * active admin on the locked row, and can't deactivate or demote
 * themselves; so the last active admin can't be removed by anyone. The
 * parallel versions of these rules are in tests/Concurrency.
 */
class AdminProtectionTest extends StaffTestCase
{
    private function refused(User $admin, string $method, string $uri, array $data, string $message): void
    {
        $this->actingAs($admin)->from(route('staff.index'))->call($method, $uri, $data)
            ->assertRedirect(route('staff.index'))
            ->assertSessionHasErrors(['error' => $message]);
    }

    private function serviceRefuses(callable $attempt, string $message): void
    {
        try {
            $attempt();
            $this->fail("Not refused: {$message}");
        } catch (BusinessRuleException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    private function activeAdmins(): int
    {
        return User::where('role', 'admin')->where('is_active', true)->count();
    }

    public function test_an_admin_cannot_deactivate_themselves(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->admin()->create(); // not the last admin

        $this->refused($admin, 'POST', route('staff.status', $admin), ['active' => '0'], 'لا يمكنك تعطيل حسابك بنفسك.');
        $this->assertTrue($admin->fresh()->is_active);
    }

    public function test_an_admin_cannot_demote_themselves(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'المدير']);
        User::factory()->admin()->create();

        $this->refused($admin, 'PUT', route('staff.update', $admin), ['name' => 'اسم آخر', 'role' => 'cashier'], 'لا يمكنك تخفيض دورك بنفسك.');
        $this->assertSame(['admin', 'المدير'], [$admin->fresh()->role, $admin->fresh()->name]);

        // Editing their own name is fine.
        $this->actingAs($admin)->put(route('staff.update', $admin), ['name' => 'اسم آخر', 'role' => 'admin'])->assertSessionHasNoErrors();
        $this->assertSame('اسم آخر', $admin->fresh()->name);
    }

    public function test_the_only_active_admin_cannot_be_deactivated(): void
    {
        $a = User::factory()->admin()->create();
        $b = User::factory()->admin()->create();
        User::factory()->admin()->inactive()->create(); // inactive admins don't count
        $service = app(StaffService::class);

        // Two active admins: A may deactivate B. A is now the last one.
        $service->setActive($a, $b, false);
        $this->assertSame(1, $this->activeAdmins());

        // A can't deactivate A; B (deactivated) can't act any more, and its
        // requests are signed out before they reach the service anyway.
        $this->refused($a, 'POST', route('staff.status', $a), ['active' => '0'], 'لا يمكنك تعطيل حسابك بنفسك.');
        $this->serviceRefuses(fn () => $service->setActive($b->fresh(), $a, false), 'لم تعد تملك صلاحية إدارة الموظفين.');
        $this->actingAs($b->fresh())->post(route('staff.status', $a), ['active' => '0'])->assertRedirect(route('login'));
        $this->assertSame(1, $this->activeAdmins());
        $this->assertTrue($a->fresh()->is_active);
    }

    public function test_the_only_active_admin_cannot_be_demoted(): void
    {
        $a = User::factory()->admin()->create();
        $b = User::factory()->admin()->create();
        $service = app(StaffService::class);

        $service->updateStaff($a, $b, $b->name, 'cashier'); // A demotes B: A is the last admin
        $this->assertSame(1, $this->activeAdmins());

        $this->refused($a, 'PUT', route('staff.update', $a), ['name' => $a->name, 'role' => 'cashier'], 'لا يمكنك تخفيض دورك بنفسك.');
        $this->serviceRefuses(fn () => $service->updateStaff($b->fresh(), $a, $a->name, 'cashier'), 'لم تعد تملك صلاحية إدارة الموظفين.');
        $this->actingAs($b->fresh())->put(route('staff.update', $a), ['name' => 'x', 'role' => 'cashier'])->assertForbidden();
        $this->assertSame(['admin', true], [$a->fresh()->role, $a->fresh()->is_active]);
    }

    public function test_the_actor_is_checked_on_the_current_row_not_the_request(): void
    {
        $target = User::factory()->admin()->create();
        $actor = User::factory()->admin()->create();
        // The actor lost their rights after the request was authorised
        // (another admin acted first): the service re-reads and refuses.
        User::whereKey($actor->id)->update(['role' => 'cashier']);

        $service = app(StaffService::class);
        $this->serviceRefuses(fn () => $service->setActive($actor, $target, false), 'لم تعد تملك صلاحية إدارة الموظفين.');
        $this->serviceRefuses(fn () => $service->updateStaff($actor, $target, 'x', 'cashier'), 'لم تعد تملك صلاحية إدارة الموظفين.');
        $this->serviceRefuses(fn () => $service->resetPassword($actor, $target, 'new-password-123'), 'لم تعد تملك صلاحية إدارة الموظفين.');
        $this->serviceRefuses(fn () => $service->createStaff($actor, 'x', 'x@example.test', 'admin', 'new-password-123'), 'لم تعد تملك صلاحية إدارة الموظفين.');
        $this->assertSame(['admin', true], [$target->fresh()->role, $target->fresh()->is_active]);
    }

    public function test_invalid_roles_are_refused(): void
    {
        $admin = User::factory()->admin()->create();
        $cashier = User::factory()->cashier()->create();

        $this->actingAs($admin)->from(route('staff.index'))->put(route('staff.update', $cashier), ['name' => 'x', 'role' => 'owner'])
            ->assertSessionHasErrors(['role' => 'الدور غير صالح.']);
        $this->serviceRefuses(fn () => app(StaffService::class)->updateStaff($admin, $cashier, 'x', 'owner'), 'الدور غير صالح.');
        $this->assertSame('cashier', $cashier->fresh()->role);
    }
}
