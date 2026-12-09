<?php

namespace App\Http\Controllers;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(): View
    {
        $members = Member::with(['subscriptions.plan', 'payments'])
            ->latest()
            ->get();

        $plans = Plan::where('is_active', true)
            ->orderBy('price')
            ->get();

        $subscriptions = Subscription::with(['member', 'plan'])
            ->latest()
            ->get();

        $payments = Payment::with(['member', 'subscription.plan'])
            ->latest()
            ->get();

        return view('dashboard', compact('members', 'plans', 'subscriptions', 'payments'));
    }
}