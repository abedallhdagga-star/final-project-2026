<?php

namespace App\Http\Controllers;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public const PER_PAGE = 15;

    public function index(): View
    {
        // Unpaid total per member in the same query (no N+1).
        $members = Member::query()
            ->withSum(['payments as unpaid_amount' => fn ($q) => $q->where('status', 'unpaid')], 'amount')
            ->latest()
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'members_page')
            ->withQueryString();

        // Only the columns the "create subscription" select needs.
        $memberOptions = Member::query()
            ->orderBy('name')
            ->get(['id', 'name', 'phone']);

        $plans = Plan::where('is_active', true)
            ->orderBy('price')
            ->get();

        $subscriptions = Subscription::with(['member:id,name', 'plan:id,name,max_freeze_days'])
            ->latest()
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'subscriptions_page')
            ->withQueryString();

        $payments = Payment::with('member:id,name')
            ->latest()
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'payments_page')
            ->withQueryString();

        return view('dashboard', compact('members', 'memberOptions', 'plans', 'subscriptions', 'payments'));
    }
}
