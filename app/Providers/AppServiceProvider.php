<?php

namespace App\Providers;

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
    }

    /**
     * Staff permissions. Cashiers handle subscriptions, renewals and
     * payments for existing members. Adding members, and actions that move
     * a subscription's end date outside the normal pay/renew flow, are
     * limited to admins.
     */
    private function defineAbilities(): void
    {
        $staff = fn (User $user): bool => in_array($user->role, User::ROLES, true);
        $admin = fn (User $user): bool => $user->isAdmin();

        Gate::define('view-dashboard', $staff);
        Gate::define('create-member', $admin);
        Gate::define('manage-members', $admin); // edit and delete
        Gate::define('change-member-status', $staff); // deactivate / reactivate
        Gate::define('manage-plans', $admin); // add, edit, activate/deactivate, delete unused
        Gate::define('create-subscription', $staff);
        Gate::define('renew-subscription', $staff);
        Gate::define('record-payment', $staff);
        Gate::define('freeze-subscription', $admin);
        Gate::define('cancel-invoice', $staff); // unpaid invoices only
        Gate::define('cancel-subscription', $admin);
        Gate::define('refund-payment', $admin);
        Gate::define('view-reports', $admin); // financial reports page (read only)
        Gate::define('export-reports', $admin); // CSV download of the same reports
    }
}
