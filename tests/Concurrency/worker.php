<?php

/**
 * Runs one SubscriptionService call in its own PHP process (its own DB
 * connection), so the concurrency tests can fire real parallel requests.
 *
 * Usage: php tests/Concurrency/worker.php <action> <id> <idempotencyKey|-> <startAtMicrotime>
 *   action: create (id = member id, uses the first plan), create-paid, renew (id = subscription id),
 *           pay, cancel-invoice, refund (id = payment id; refund is 30.00, key = idempotency key),
 *           cancel-subscription (id = subscription id). Every action runs as the first admin.
 *   staff actions: deactivate-staff, demote-staff (id = target user id, key = acting admin's user id).
 *   refund-from: refunds 30.00 of payment `id` in cash from the drawer of user `key`, as the first admin.
 *   close-cash: closes the drawer of user `id` for today (the local business day, Asia/Hebron), as that user, counted cash 0,
 *           key = idempotency key. The cash closing start date is 2000-01-01 in every worker.
 *   actions run as user `key` (loaded before the start time, like a request that was already
 *   authorised when another admin changes that account):
 *     refund-as: refunds 30.00 of payment `id` in cash from the first admin's drawer.
 *     close-cash-for: closes the drawer of user `id` for today, counted cash 0.
 *     approve-closing / adjust-closing: approves closing `id` / adds a 1.00 correction to it.
 *   create-discount: adds a 10% discount on plan `id`, as the first admin.
 *   delete-plan: deletes plan `id` (PlanService::deletePlan).
 *   discounts (phase 11-2), as the first admin:
 *     create-discounted: creates an unpaid subscription for member `id` on the first plan with discount
 *           `key` ("<discount id>" or "<discount id>:<idempotency key>").
 *     renew-discounted: renews subscription `id` with discount `key`.
 *     update-discount: changes discount `id` to 20% (keeps its name and plan); key unused.
 *     update-discount-after-read: the same, inside a transaction that first reads payment_discounts
 *           with a plain (non-locking) read, so on MySQL/InnoDB REPEATABLE READ its read view is older
 *           than a snapshot committed while it waits for the discount lock.
 *     deactivate-discount / delete-discount: disables / deletes discount `id`.
 *
 * Prints one JSON line: {"result": "ok" | "business" | "error", "message": "..."}.
 */

use App\Exceptions\BusinessRuleException;
use App\Models\CashClosing;
use App\Models\Discount;
use App\Models\Member;
use App\Models\Payment;
use App\Models\PaymentDiscount;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\CashClosingService;
use App\Services\DiscountService;
use App\Services\PlanService;
use App\Services\RefundService;
use App\Services\StaffService;
use App\Services\SubscriptionService;
use App\Support\BusinessDay;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $action, $id, $key, $startAt] = $argv;
$key = $key === '-' ? null : $key;

$service = $app->make(SubscriptionService::class);
config(['app.cash_closing_start_date' => '2000-01-01']);

// Load everything first, then wait for the shared start time so all workers
// hit the service at (almost) the same moment.
$onPayment = in_array($action, ['pay', 'cancel-invoice', 'refund', 'refund-from', 'refund-as'], true);
$onSubscription = in_array($action, ['renew', 'renew-discounted', 'cancel-subscription'], true);
$onStaff = in_array($action, ['deactivate-staff', 'demote-staff'], true);
$drawerOwner = in_array($action, ['close-cash', 'close-cash-for'], true) ? User::findOrFail((int) $id) : null;
$onClosing = in_array($action, ['approve-closing', 'adjust-closing'], true);
$closing = $onClosing ? CashClosing::findOrFail((int) $id) : null;
$actingAs = in_array($action, ['refund-as', 'close-cash-for', 'approve-closing', 'adjust-closing'], true) ? User::findOrFail((int) $key) : null;
$onPlan = in_array($action, ['create-discount', 'delete-plan'], true);
$discount = in_array($action, ['update-discount', 'update-discount-after-read', 'deactivate-discount', 'delete-discount'], true) ? Discount::findOrFail((int) $id) : null;
[$discountId, $discountKey] = array_pad(explode(':', (string) $key, 2), 2, null);
$member = $onPayment || $onSubscription || $onStaff || $drawerOwner || $onClosing || $onPlan || $discount ? null : Member::findOrFail((int) $id);
$subscription = $onSubscription ? Subscription::findOrFail((int) $id) : null;
$payment = $onPayment ? Payment::findOrFail((int) $id) : null;
$plan = Plan::query()->orderBy('id')->first();
$admin = User::query()->where('role', User::ROLE_ADMIN)->orderBy('id')->first();
$staffTarget = $onStaff ? User::findOrFail((int) $id) : null;
$staffActor = $onStaff ? User::findOrFail((int) $key) : null;

$wait = (float) $startAt - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    match ($action) {
        'create' => $service->createSubscription($member, $plan, $admin, idempotencyKey: $key),
        'create-paid' => $service->createSubscription($member, $plan, $admin, payNow: true, paymentMethod: 'cash', idempotencyKey: $key),
        'renew' => $service->requestRenewal($subscription, $admin, $key),
        'pay' => $service->recordPayment($payment, $admin, 'cash'),
        'cancel-invoice' => $app->make(CancellationService::class)->cancelInvoice($payment, $admin, 'سبب'),
        'cancel-subscription' => $app->make(CancellationService::class)->cancelSubscription($subscription, $admin, 'سبب'),
        'refund' => $app->make(RefundService::class)->refund($payment, $admin, '30.00', 'سبب', $admin, 'cash', $key),
        'deactivate-staff' => $app->make(StaffService::class)->setActive($staffActor, $staffTarget, false),
        'demote-staff' => $app->make(StaffService::class)->updateStaff($staffActor, $staffTarget, $staffTarget->name, User::ROLE_CASHIER),
        'refund-from' => $app->make(RefundService::class)->refund($payment, $admin, '30.00', 'سبب', User::findOrFail((int) $key), 'cash'),
        'close-cash' => $app->make(CashClosingService::class)->close($drawerOwner, $drawerOwner, BusinessDay::todayString(), '0', null, $key),
        'refund-as' => $app->make(RefundService::class)->refund($payment, $actingAs, '30.00', 'سبب', $admin, 'cash'),
        'close-cash-for' => $app->make(CashClosingService::class)->close($drawerOwner, $actingAs, BusinessDay::todayString(), '0'),
        'approve-closing' => $app->make(CashClosingService::class)->approve($closing, $actingAs),
        'adjust-closing' => $app->make(CashClosingService::class)->addAdjustment($closing, $actingAs, '1.00', 'سبب'),
        'create-discount' => $app->make(DiscountService::class)->createDiscount(['name' => 'خصم '.$key, 'type' => 'percent', 'percent' => '10', 'plan_id' => (int) $id], $admin),
        'delete-plan' => $app->make(PlanService::class)->deletePlan(Plan::findOrFail((int) $id)),
        'create-discounted' => $service->createSubscription($member, $plan, $admin, idempotencyKey: $discountKey, discountId: (int) $discountId),
        'renew-discounted' => $service->requestRenewal($subscription, $admin, $discountKey, (int) $discountId),
        'update-discount' => $app->make(DiscountService::class)->updateDiscount($discount, discountChange($discount), $admin),
        'update-discount-after-read' => DB::transaction(function () use ($app, $discount, $admin) {
            PaymentDiscount::query()->count();

            return $app->make(DiscountService::class)->updateDiscount($discount, discountChange($discount), $admin);
        }),
        'deactivate-discount' => $app->make(DiscountService::class)->setActive($discount, false, $admin),
        'delete-discount' => $app->make(DiscountService::class)->deleteDiscount($discount),
    };
    $out = ['result' => 'ok', 'message' => ''];
} catch (BusinessRuleException $e) {
    $out = ['result' => 'business', 'message' => $e->getMessage()];
} catch (Throwable $e) {
    $out = ['result' => 'error', 'message' => get_class($e).': '.$e->getMessage()];
}

echo json_encode($out, JSON_UNESCAPED_UNICODE).PHP_EOL;

/** The same discount at 20%: a change of its value only. */
function discountChange(Discount $discount): array
{
    return ['name' => $discount->name, 'type' => 'percent', 'percent' => '20', 'plan_id' => $discount->plan_id];
}
