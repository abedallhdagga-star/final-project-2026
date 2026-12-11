<?php

namespace Database\Seeders;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Support\BusinessDay;
use Illuminate\Database\Seeder;

class WorkspaceSeeder extends Seeder
{
    public function run(): void
    {
        $today = BusinessDay::today();

        $dailyPlan = Plan::updateOrCreate(
            ['duration_days' => 1],
            [
                'name' => 'باقة يومية',
                'price' => 15.00,
                'max_freeze_days' => 0,
                'is_active' => true,
            ]
        );

        $weeklyPlan = Plan::updateOrCreate(
            ['duration_days' => 7],
            [
                'name' => 'باقة أسبوعية',
                'price' => 30.00,
                'max_freeze_days' => 2,
                'is_active' => true,
            ]
        );

        $monthlyPlan = Plan::updateOrCreate(
            ['duration_days' => 30],
            [
                'name' => 'باقة شهرية',
                'price' => 45.00,
                'max_freeze_days' => 7,
                'is_active' => true,
            ]
        );

        $activeMember = Member::updateOrCreate(
            ['email' => 'ahmed.workspace@example.com'],
            [
                'name' => 'أحمد محمود',
                'phone' => '0591112233',
                'status' => 'active',
            ]
        );

        $activeSub = Subscription::updateOrCreate(
            [
                'member_id' => $activeMember->id,
                'plan_id' => $monthlyPlan->id,
            ],
            [
                'starts_at' => $today->copy()->subDays(10),
                'ends_at' => $today->copy()->addDays(20),
                'status' => 'active',
                'frozen_at' => null,
                'frozen_days_used' => 0,
            ]
        );

        Payment::updateOrCreate(
            [
                'member_id' => $activeMember->id,
                'subscription_id' => $activeSub->id,
                'notes' => 'سداد الباقة الشهرية',
            ],
            [
                'amount' => $monthlyPlan->price,
                'duration_days' => $monthlyPlan->duration_days,
                'status' => 'paid',
                'payment_method' => 'cash',
                'paid_at' => $today->copy()->subDays(10),
            ]
        );

        $debtorMember = Member::updateOrCreate(
            ['email' => 'sara.workspace@example.com'],
            [
                'name' => 'سارة حسن',
                'phone' => '0594445566',
                'status' => 'active',
            ]
        );

        $debtorSub = Subscription::updateOrCreate(
            [
                'member_id' => $debtorMember->id,
                'plan_id' => $weeklyPlan->id,
            ],
            [
                'starts_at' => $today->copy()->subDays(10),
                'ends_at' => $today->copy()->subDays(3),
                'status' => 'expired',
                'frozen_at' => null,
                'frozen_days_used' => 0,
            ]
        );

        Payment::updateOrCreate(
            [
                'member_id' => $debtorMember->id,
                'subscription_id' => $debtorSub->id,
                'notes' => 'مستحق سابق غير مسدد - الباقة الأسبوعية',
            ],
            [
                'amount' => $weeklyPlan->price,
                'duration_days' => $weeklyPlan->duration_days,
                'status' => 'unpaid',
                'payment_method' => null,
                'paid_at' => null,
            ]
        );

        Member::updateOrCreate(
            ['email' => 'khaled.workspace@example.com'],
            [
                'name' => 'خالد عمر',
                'phone' => '0597778899',
                'status' => 'active',
            ]
        );

        unset($dailyPlan);
    }
}
