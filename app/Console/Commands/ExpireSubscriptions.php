<?php

namespace App\Console\Commands;

use App\Services\SubscriptionService;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Facades\Log;

/**
 * Marks active subscriptions whose end date has been reached as expired.
 * Scheduled in routes/console.php; safe to run by hand or more than once.
 */
class ExpireSubscriptions extends Command implements Isolatable
{
    protected $signature = 'subscriptions:expire';

    protected $description = 'Mark active subscriptions whose end date has been reached as expired.';

    public function handle(SubscriptionService $subscriptionService): int
    {
        $expired = $subscriptionService->expireEndedSubscriptions();

        if ($expired > 0) {
            Log::info('Subscriptions expired.', ['operation' => 'subscriptions:expire', 'count' => $expired]);
        }

        $this->info("Expired subscriptions: {$expired}");

        return self::SUCCESS;
    }
}
