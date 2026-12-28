<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Console;

use App\Modules\Shared\Contracts\CounterReconciler;
use App\Modules\Shared\Contracts\SubjectCounterReconciler;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Services\SiteCounters;
use App\Modules\Tenancy\Support\SiteTurns;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Recount every website's running totals (site_counters) from the rows they count and correct the
 * ones that drifted. Scheduled nightly, so a write path that missed its counter heals at the
 * website's next turn (within a day while a pass fits in one run), and the warning logged per drift
 * (site, metric, old → new) shows which total it was. Run once after the deploy that adds a metric,
 * to fill the totals of the websites that already have rows.
 *
 * Each module recounts its own metrics (a Shared\Contracts\CounterReconciler tagged
 * CounterReconciler::TAG), so this command depends on no module. Website by website, inside its
 * tenant context (RLS and an explicit site_id pick its own rows):
 *
 * - First a recount WITHOUT locks, in chunks of --chunk rows, compared with the stored totals, so
 *   the uploads running meanwhile never wait for it.
 * - Only a website whose totals look drifted is then corrected, in a transaction of its own and
 *   still without holding its counter rows: one statement reads the true totals and the stored ones
 *   from one snapshot (SiteCounters::drift()), and the difference is added (one upsert, like any
 *   counted change). A change committed before that statement is in both figures, one committed
 *   after it adds itself on top of the correction: never lost, and an upload is never kept waiting
 *   by the recount. Only totals that differ are written, so a second run reports 0.
 *   One case waits for the website's next turn: a total stored too low when a deletion commits between that
 *   statement and the correction. A total never goes below 0, so part of the deletion is dropped and
 *   the total stays too high until the next recount; holding the row through the count would close it,
 *   and make saves wait.
 * - Two runs at the same moment (one started by hand beside the nightly one) correct a website one
 *   after the other: the transaction first takes the website's recount lock (LOCK), and the statement
 *   after it reads what the other run left, so a difference is never added twice. Only recounts take
 *   this lock; a page save or an upload never waits for it.
 * - A reconciler of day buckets (Shared\Contracts\SubjectCounterReconciler) is recounted the same
 *   way for each subject it names (the recent days), then its rows older than those are removed.
 * - A website that fails is logged (Log::error) and skipped; the others are still reconciled, and
 *   the command then exits non-zero so the scheduler's failure hooks see it.
 * - With --minutes the run stops on time and the next one goes on with the websites that were left
 *   (SiteTurns), so a pass that does not fit in one run still reaches every website.
 */
final class ReconcileCounters extends Command
{
    /** The advisory lock (with the website's id) that a recount holds while it corrects that website. */
    public const string LOCK = 'counters_recount:';

    #[\Override]
    protected $signature = 'counters:reconcile
        {--chunk=5000 : Rows counted per step}
        {--minutes= : Stop after this many minutes and go on from there the next run; default no limit}';

    #[\Override]
    protected $description = "Recount every website's running totals (media storage, pages, posts, products, leads…) and correct the stored ones (safe to re-run)";

    public function handle(Tenancy $tenancy): int
    {
        $chunk = max(1, Cast::int($this->option('chunk'), 5000));
        /** @var list<CounterReconciler> $reconcilers */
        $reconcilers = iterator_to_array(app()->tagged(CounterReconciler::TAG), false);
        $minutes = SiteTurns::minutes($this->option('minutes'));
        if ($minutes === false) {
            $this->error('--minutes must be a whole number of minutes, 1 or more.');

            return self::INVALID;
        }
        $turns = new SiteTurns($tenancy, 'counters:reconcile', $minutes);
        $sites = 0;
        $corrected = 0;
        $failed = 0;

        foreach ($turns->walk() as $siteId) {
            $sites++;
            try {
                foreach ($reconcilers as $reconciler) {
                    $subjects = $reconciler instanceof SubjectCounterReconciler ? $tenancy->enter($siteId, fn (): array => $reconciler->subjects()) : [0];
                    $drifted = $tenancy->enter($siteId, fn (): array => array_values(array_filter($subjects, fn (int $subject): bool => $this->drifted($reconciler, $chunk, $subject))));
                    if ($drifted !== []) {
                        $corrected += $tenancy->enter($siteId, fn (): int => array_sum(array_map(fn (int $subject): int => $this->correct($reconciler, $siteId, $subject), $drifted)));
                    }
                    if ($reconciler instanceof SubjectCounterReconciler) {
                        $tenancy->enter($siteId, fn (): int => app(SiteCounters::class)->prune($reconciler->metrics(), min($subjects)));
                    }
                }
            } catch (Throwable $e) {
                $failed++;
                Log::error('Site counter reconcile failed for a site', ['site_id' => $siteId, 'exception' => $e]);
                $this->error("Site {$siteId}: {$e->getMessage()}");
            }
        }

        $this->info('Checked '.count($reconcilers)." counter group(s) on {$sites} site(s); corrected {$corrected}.".$turns->note());
        if ($failed > 0) {
            $this->error("Failed on {$failed} site(s); see the log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** Whether the current website's stored totals (of one subject) differ from a lock-free recount. */
    private function drifted(CounterReconciler $reconciler, int $chunk, int $subject): bool
    {
        $actual = $reconciler->count($chunk, $subject);
        $stored = app(SiteCounters::class)->read($reconciler->metrics(), null, $subject)['values'];
        foreach ($reconciler->metrics() as $metric) {
            if (($actual[$metric] ?? 0) !== ($stored[$metric] ?? 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Recount the current website's totals against the stored ones in one snapshot and add each difference,
     * logging it. The lock is a statement of its own, before the recount: the recount's snapshot is then
     * taken after any other run's correction has committed.
     */
    private function correct(CounterReconciler $reconciler, int $siteId, int $subject): int
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [self::LOCK.$siteId]);
        $counters = app(SiteCounters::class);
        $corrections = [];
        foreach ($counters->drift($reconciler->metrics(), $reconciler->recount($subject), $subject) as $metric => $seen) {
            if ($seen['true'] !== $seen['stored']) {
                // the day (or other subject) only for the counters kept per subject
                $where = $reconciler instanceof SubjectCounterReconciler ? ['subject' => $subject] : [];
                Log::warning('Site counter drifted', ['site_id' => $siteId, 'metric' => $metric, ...$where, 'from' => $seen['stored'], 'to' => $seen['true']]);
                $corrections[$metric] = $seen['true'] - $seen['stored'];
            }
        }
        // together, in metric order: the order every other writer takes the same rows in
        $counters->addMany($corrections, $subject);

        return count($corrections);
    }
}
