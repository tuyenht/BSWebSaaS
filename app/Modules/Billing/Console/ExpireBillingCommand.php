<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Actions\ExpireBilling;
use Illuminate\Console\Command;

/**
 * The expiry pass (scheduled): checkouts whose time to pay is over become expired (a late transfer can
 * still pay them), then websites' first plans never paid within ExpireBilling::PENDING_DAYS days expire
 * with their checkouts cancelled (ExpireBilling). Safe to re-run.
 */
final class ExpireBillingCommand extends Command
{
    #[\Override]
    protected $signature = 'billing:expire';

    #[\Override]
    protected $description = 'Expire checkouts past their time to pay, and first plans never paid (safe to re-run)';

    public function handle(ExpireBilling $expire): int
    {
        $checkouts = $expire->checkouts();
        $subscriptions = $expire->pendingSubscriptions();
        $this->info("Expired {$checkouts} checkout(s) and {$subscriptions} plan(s) never paid.");

        return self::SUCCESS;
    }
}
