<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Actions\ExpireBilling;
use Illuminate\Console\Command;
use Throwable;

/**
 * The expiry pass (scheduled): checkouts whose time to pay is over become expired (a late transfer can
 * still pay them), plan change checkouts ExpireBilling::LATE_DAYS days past their time are cancelled, and the
 * orders of services holding a promotion's use ExpireBilling::CONFIRM_DAYS days after their late days, then
 * websites' first plans never paid within ExpireBilling::PENDING_DAYS days, and whose late days ended
 * ExpireBilling::CONFIRM_DAYS days ago or more, expire with their checkouts cancelled (ExpireBilling). Safe to re-run. One row
 * failing never stops the others: it is reported and named, and the pass ends with a failure status.
 */
final class ExpireBillingCommand extends Command
{
    #[\Override]
    protected $signature = 'billing:expire';

    #[\Override]
    protected $description = 'Expire checkouts past their time to pay, and first plans never paid (safe to re-run)';

    public function handle(ExpireBilling $expire): int
    {
        $failed = 0;
        $onFailure = function (string $what, int $id, Throwable $e) use (&$failed): void {
            $failed++;
            $this->error("The {$what} with id {$id} failed (".$e::class.'); the next pass tries again.');
        };
        $checkouts = $expire->checkouts(failed: $onFailure);
        $changes = $expire->changeCheckouts(failed: $onFailure);
        $subscriptions = $expire->pendingSubscriptions(failed: $onFailure);
        $this->info("Expired {$checkouts} checkout(s); cancelled {$changes} plan change or discounted service checkout(s) past their days of grace; expired {$subscriptions} plan(s) never paid; {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
