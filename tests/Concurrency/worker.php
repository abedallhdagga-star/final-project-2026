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
 *
 * Prints one JSON line: {"result": "ok" | "business" | "error", "message": "..."}.
 */

use App\Exceptions\BusinessRuleException;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\RefundService;
use App\Services\StaffService;
use App\Services\SubscriptionService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $action, $id, $key, $startAt] = $argv;
$key = $key === '-' ? null : $key;

$service = $app->make(SubscriptionService::class);

// Load everything first, then wait for the shared start time so all workers
// hit the service at (almost) the same moment.
$onPayment = in_array($action, ['pay', 'cancel-invoice', 'refund'], true);
$onSubscription = in_array($action, ['renew', 'cancel-subscription'], true);
$onStaff = in_array($action, ['deactivate-staff', 'demote-staff'], true);
$member = $onPayment || $onSubscription || $onStaff ? null : Member::findOrFail((int) $id);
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
        'refund' => $app->make(RefundService::class)->refund($payment, $admin, '30.00', 'سبب', $key),
        'deactivate-staff' => $app->make(StaffService::class)->setActive($staffActor, $staffTarget, false),
        'demote-staff' => $app->make(StaffService::class)->updateStaff($staffActor, $staffTarget, $staffTarget->name, User::ROLE_CASHIER),
    };
    $out = ['result' => 'ok', 'message' => ''];
} catch (BusinessRuleException $e) {
    $out = ['result' => 'business', 'message' => $e->getMessage()];
} catch (Throwable $e) {
    $out = ['result' => 'error', 'message' => get_class($e).': '.$e->getMessage()];
}

echo json_encode($out, JSON_UNESCAPED_UNICODE).PHP_EOL;
