<?php

namespace App\Providers;

use App\Models\CashClosing;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->defineAbilities();

        RateLimiter::for('staff-writes', fn (Request $request) => Limit::perMinute(60)
            ->by($request->user()?->id ?: $request->ip()));

        // The language switch (POST /locale), for guests too.
        RateLimiter::for('locale', fn (Request $request) => Limit::perMinute(20)
            ->by($request->user()?->id ?: $request->ip()));
    }

    /**
     * Staff permissions. Cashiers handle subscriptions, renewals and
     * payments for existing members. Adding members, and actions that move
     * a subscription's end date outside the normal pay/renew flow, are
     * limited to admins.
     */
    private function defineAbilities(): void
    {
        // A deactivated account has no ability at all (EnsureAccountIsActive
        // also signs it out on its next request).
        $staff = fn (User $user): bool => $user->isActive() && in_array($user->role, User::ROLES, true);
        $admin = fn (User $user): bool => $user->isActive() && $user->isAdmin();

        Gate::define('view-dashboard', $staff);
        Gate::define('create-member', $admin);
        Gate::define('manage-members', $admin); // edit and delete
        Gate::define('change-member-status', $staff); // deactivate / reactivate
        Gate::define('view-members', $staff); // member search and details page (read only)
        Gate::define('view-subscription-alerts', $staff); // subscriptions ending soon / ended without renewal (read only)
        Gate::define('view-deleted-members', $admin); // soft-deleted members in search and details (read only)
        Gate::define('view-member-email', $admin); // email on the details page
        Gate::define('manage-plans', $admin); // add, edit, activate/deactivate, delete unused
        Gate::define('manage-discounts', $admin); // discount catalogue: add, edit, activate/deactivate, delete unused (phase 11-1)
        Gate::define('apply-discount', $staff); // pick an available discount when issuing an invoice (create, renew; phase 11-2)
        Gate::define('create-subscription', $staff);
        Gate::define('renew-subscription', $staff);
        Gate::define('record-payment', $staff);
        Gate::define('freeze-subscription', $admin);
        Gate::define('cancel-invoice', $staff); // unpaid invoices only
        Gate::define('cancel-subscription', $admin);
        Gate::define('refund-payment', $admin);
        Gate::define('view-reports', $admin); // financial reports page (read only)
        Gate::define('export-reports', $admin); // CSV download of the same reports
        Gate::define('manage-staff', $admin); // staff accounts: list, add, edit, (de)activate, set password
        Gate::define('change-own-password', $staff);
        // Daily cash closing: everyone closes their own drawer; admins see
        // all closings, close for others, approve and add corrections.
        Gate::define('close-own-cash', $staff);
        Gate::define('view-cash-closings', $admin);
        Gate::define('close-cash-for-others', $admin);
        Gate::define('approve-cash-closing', $admin);
        // Printable receipts (read only). A payment receipt is for every staff
        // member, like the member details page that already lists every
        // invoice; a refund receipt is for admins only. A deleted member's
        // receipts need view-deleted-members too (checked in the controller).
        Gate::define('view-payment-receipt', $staff);
        Gate::define('view-refund-receipt', $admin);
        Gate::define('view-cash-closing', fn (User $user, CashClosing $closing): bool => $user->isActive()
            && ($user->isAdmin() || $closing->user_id === $user->id));
    }
}
