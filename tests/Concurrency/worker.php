<?php

/**
 * Runs one SubscriptionService call in its own PHP process (its own DB
 * connection), so the concurrency tests can fire real parallel requests.
 *
 * Usage: php tests/Concurrency/worker.php <action> <id> <idempotencyKey|-> <startAtMicrotime>
 *   action: create (id = member id, uses the first plan), create-paid, renew (id = subscription id)
 *
 * Prints one JSON line: {"result": "ok" | "business" | "error", "message": "..."}.
 */

use App\Exceptions\BusinessRuleException;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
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
$member = $action === 'renew' ? null : Member::findOrFail((int) $id);
$subscription = $action === 'renew' ? Subscription::findOrFail((int) $id) : null;
$plan = Plan::query()->orderBy('id')->firstOrFail();

$wait = (float) $startAt - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    match ($action) {
        'create' => $service->createSubscription($member, $plan, idempotencyKey: $key),
        'create-paid' => $service->createSubscription($member, $plan, payNow: true, paymentMethod: 'cash', idempotencyKey: $key),
        'renew' => $service->requestRenewal($subscription, $key),
    };
    $out = ['result' => 'ok', 'message' => ''];
} catch (BusinessRuleException $e) {
    $out = ['result' => 'business', 'message' => $e->getMessage()];
} catch (Throwable $e) {
    $out = ['result' => 'error', 'message' => get_class($e).': '.$e->getMessage()];
}

echo json_encode($out, JSON_UNESCAPED_UNICODE).PHP_EOL;
