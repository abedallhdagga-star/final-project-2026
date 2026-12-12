<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Staff accounts (admins only, through the manage-staff ability), and each
 * staff member's own password change.
 *
 * Accounts are never deleted: they are deactivated. Deactivating, a new
 * password set by an admin and a password change all sign the account out
 * everywhere else: its rows in the sessions table are deleted and its
 * remember-me token is replaced. Sessions kept by any other session driver
 * are also ended, on their next request, by the auth.session middleware
 * (the stored password hash no longer matches) and by EnsureAccountIsActive.
 *
 * Changes of role or status run in a transaction that first locks, in id
 * order, the acting admin, the target and every active admin, then checks
 * the rules on those locked rows: an admin can't deactivate or demote
 * themselves, the last active admin can't be deactivated or demoted, and
 * the acting admin must still be an active admin. Two admins demoting or
 * deactivating each other at the same moment therefore run one after the
 * other, and the second one sees the first one's change.
 */
class StaffService
{
    public const MIN_PASSWORD_LENGTH = 10;

    public function createStaff(User $by, string $name, string $email, string $role, string $password): User
    {
        $this->ensureRole($role);

        try {
            return DB::transaction(function () use ($by, $name, $email, $role, $password) {
                $this->lockAdmins($by, null);

                $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
                $user->role = $role;
                $user->is_active = true;
                // The admin chose this password, so the new staff member
                // must replace it at first sign-in.
                $user->must_change_password = true;
                $user->save();

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            throw new BusinessRuleException(__('staff.errors.email_taken'));
        }
    }

    public function updateStaff(User $by, User $target, string $name, string $role): User
    {
        $this->ensureRole($role);

        return DB::transaction(function () use ($by, $target, $name, $role) {
            [$actor, $locked, $activeAdmins] = $this->lockAdmins($by, $target);

            if ($locked->role !== $role && $role !== User::ROLE_ADMIN) {
                // A demotion from admin.
                if ($locked->id === $actor->id) {
                    throw new BusinessRuleException(__('staff.errors.self_demote'));
                }
                if ($locked->isActive() && $activeAdmins->count() <= 1) {
                    throw new BusinessRuleException(__('staff.errors.last_admin_demote'));
                }
            }

            $locked->name = $name;
            $locked->role = $role;
            $locked->save();

            return $locked;
        });
    }

    public function setActive(User $by, User $target, bool $active): User
    {
        return DB::transaction(function () use ($by, $target, $active) {
            [$actor, $locked, $activeAdmins] = $this->lockAdmins($by, $target);

            if ($locked->isActive() === $active) {
                throw new BusinessRuleException(__($active ? 'staff.errors.already_active' : 'staff.errors.already_inactive'));
            }

            if (! $active) {
                if ($locked->id === $actor->id) {
                    throw new BusinessRuleException(__('staff.errors.self_deactivate'));
                }
                if ($locked->isAdmin() && $activeAdmins->count() <= 1) {
                    throw new BusinessRuleException(__('staff.errors.last_admin_deactivate'));
                }

                $locked->is_active = false;
                $locked->deactivated_at = now();
                $locked->deactivated_by = $actor->id;
                $locked->save();
                $this->signOutEverywhere($locked);
            } else {
                // Back to work; old sessions and remember-me tokens were
                // ended when it was deactivated and are not restored.
                // deactivated_at/by keep the last deactivation for the record.
                $locked->is_active = true;
                $locked->save();
            }

            return $locked;
        });
    }

    /**
     * An admin sets a new password for a staff member: the old one is never
     * needed or shown, the account is signed out everywhere, and the staff
     * member must choose their own password at the next sign-in.
     */
    public function resetPassword(User $by, User $target, string $password): User
    {
        return DB::transaction(function () use ($by, $target, $password) {
            [, $locked] = $this->lockAdmins($by, $target);

            $locked->password = $password;
            $locked->must_change_password = true;
            $locked->save();
            $this->signOutEverywhere($locked);

            return $locked;
        });
    }

    /**
     * A staff member changes their own password. Every session of the
     * account is ended (the caller signs the current device in again) and
     * the remember-me token is replaced.
     */
    public function changeOwnPassword(User $user, string $currentPassword, string $newPassword): User
    {
        return DB::transaction(function () use ($user, $currentPassword, $newPassword) {
            $this->writeLockSqlite([$user->id]);
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            if (! Hash::check($currentPassword, $locked->password)) {
                throw new BusinessRuleException(__('auth.password.current_wrong'));
            }
            if (Hash::check($newPassword, $locked->password)) {
                throw new BusinessRuleException(__('auth.password.same_as_current'));
            }

            $locked->password = $newPassword;
            $locked->must_change_password = false;
            $locked->save();
            $this->signOutEverywhere($locked);

            return $locked;
        });
    }

    /**
     * Lock (in id order) the acting admin, the target and every active
     * admin, then check the actor on the locked row.
     *
     * @return array{0: User, 1: User|null, 2: Collection<int, User>}
     */
    private function lockAdmins(User $by, ?User $target): array
    {
        $ids = array_values(array_filter([$by->id, $target?->id]));
        $this->writeLockSqlite($ids);

        $rows = User::query()
            ->where(fn ($q) => $q->whereIn('id', $ids)
                ->orWhere(fn ($q) => $q->where('role', User::ROLE_ADMIN)->where('is_active', true)))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $actor = $rows->get($by->id);
        if (! $actor || ! $actor->isAdmin() || ! $actor->isActive()) {
            throw new BusinessRuleException(__('staff.errors.no_permission'));
        }

        $locked = $target ? $rows->get($target->id) : null;
        if ($target && ! $locked) {
            throw new BusinessRuleException(__('staff.errors.missing'));
        }

        $activeAdmins = $rows->filter(fn (User $user) => $user->isAdmin() && $user->isActive())->values();

        return [$actor, $locked, $activeAdmins];
    }

    /**
     * SQLite has no row locks and Laravel drops FOR UPDATE: a no-op UPDATE
     * takes the database write lock first (as LocksMembers does), so a
     * concurrent change waits and then reads the committed rows.
     *
     * @param  list<int>  $ids
     */
    private function writeLockSqlite(array $ids): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::table('users')->whereIn('id', $ids)->update(['id' => DB::raw('id')]);
        }
    }

    /** End every session and remember-me login of the account. */
    private function signOutEverywhere(User $user): void
    {
        $user->setRememberToken(Str::random(60));
        $user->save();

        DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->id)
            ->delete();
    }

    private function ensureRole(string $role): void
    {
        if (! in_array($role, User::ROLES, true)) {
            throw new BusinessRuleException(__('staff.errors.invalid_role'));
        }
    }
}
