<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Console;

use App\Modules\Catalog\Actions\UnpublishExpiredProduct;
use App\Modules\Catalog\Models\Product;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\ConcurrencyError;
use App\Modules\Tenancy\Context\DueSites;
use App\Modules\Tenancy\Context\SitesFailed;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Takes off the website the live products whose end time («Gỡ khỏi website lúc», expires_at) has
 * come, through UnpublishExpiredProduct. The same shape as entries:unpublish-due: only
 * the websites that have one (DueSites), per site through Tenancy::eachSite, every minute (the product page already answers 404 from that moment, ProductPage),
 * due rows found by a partial index on (site_id, expires_at). One product that fails is reported and
 * stays due; a lock conflict, or a lock not free within LOCK_TIMEOUT, leaves that site for the next run, which the output and the log
 * say with its id (only the conflict is reported as a fault); any other fault of a site is reported with
 * its id and ends the run with a failure code, after the sites that follow.
 */
final class UnpublishDueProducts extends Command
{
    /**
     * How long a batch waits for a lock before the run puts the website off. A long change of one website may hold
     * one for minutes; the products of the websites after it come down on time all the same.
     */
    private const string LOCK_TIMEOUT = '3s';

    #[\Override]
    protected $signature = 'products:unpublish-due {--batch=200 : Due rows per batch}';

    #[\Override]
    protected $description = 'Take off the website the products whose end time has come';

    public function handle(Tenancy $tenancy, DueSites $dueSites, UnpublishExpiredProduct $unpublisher): int
    {
        // due rows per batch: each batch is its own short tenant transaction, so its row locks are brief
        $size = max(1, Cast::int($this->option('batch'), 200));
        $done = 0;
        $failed = 0;
        $deferred = 0;
        $failure = null;

        /** @var array<int, int> $after site id => the last due row its batches have read */
        $after = [];

        $sweep = function (int $siteId) use ($unpublisher, $size, &$after): array {
            return $this->sweepBatch($unpublisher, $after[$siteId] ?? 0, $size);
        };

        // a lock conflict is momentary: told, and the site stays due for the next run
        $putOff = function (Throwable $e, int $siteId) use (&$deferred): bool {
            if (! self::isMomentary($e)) {
                return false;
            }

            // a lock that was only not free in time is ordinary work of a colleague, not a fault
            if (! ConcurrencyError::lockNotFree($e)) {
                report($e);
            }
            // which website waits is told every time; the schedule keeps no output, so the log has it too
            $this->line("Website {$siteId} is left for the next run after a lock conflict.");
            Log::info('products:unpublish-due left a website for the next run after a lock conflict.', ['site_id' => $siteId]);
            $deferred++;

            return true;
        };

        try {
            // one short transaction per batch, counted once it commits (see the entries sweep)
            $tenancy->eachSite($sweep, kept: static function (array $batch, int $siteId) use (&$done, &$failed, &$after): bool {
                [$batchDone, $batchFailed, $after[$siteId], $more] = $batch;
                $done += $batchDone;
                $failed += $batchFailed;

                return $more;
            }, siteIds: $dueSites->ids(DueSites::PRODUCTS_UNPUBLISH, now()), putOff: $putOff);
        } catch (SitesFailed $failure) {
            // told below, after what was taken down
        }

        $this->info("Took {$done} product(s) off the website at their end time, {$failed} failed, {$deferred} site(s) left for the next run after a lock conflict.");

        if ($failure !== null) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * The next batch of the site's due products after id $after (keyset), only their keys read.
     *
     * @return array{0: int, 1: int, 2: int, 3: bool} taken down, failed, the last id read, whether a full batch was read
     */
    private function sweepBatch(UnpublishExpiredProduct $unpublisher, int $after, int $size): array
    {
        $done = 0;
        $failed = 0;

        DB::statement("set local lock_timeout = '".self::LOCK_TIMEOUT."'");   // until this batch's transaction ends

        $due = Product::query()
            ->select(['id', 'site_id'])
            ->where('status', 'published')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->where('id', '>', $after)
            ->orderBy('id')
            ->limit($size)
            ->get();

        foreach ($due as $product) {
            try {
                if ($unpublisher->handle($product)) {
                    $done++;
                }
            } catch (Throwable $e) {
                if (self::isMomentary($e)) {
                    throw $e;
                }

                report($e);
                $failed++;
            }
        }

        return [$done, $failed, (int) ($due->last()->id ?? $after), $due->count() === $size];
    }

    /** A lock conflict, or a lock that was not free within LOCK_TIMEOUT. */
    private static function isMomentary(Throwable $e): bool
    {
        return ConcurrencyError::is($e) || ConcurrencyError::lockNotFree($e);
    }
}
