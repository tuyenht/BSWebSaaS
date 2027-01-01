<?php

namespace App\Modules\Cms\Console;

use App\Modules\Cms\Actions\ApproveEntryForLater;
use App\Modules\Cms\Actions\PublishScheduledEntry;
use App\Modules\Cms\Actions\UnpublishExpiredEntry;
use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Exceptions\PublishBlockedException;
use App\Modules\Cms\Exceptions\RouteConflictException;
use App\Modules\Cms\Exceptions\SectionChangedMeanwhileException;
use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Cms\Exceptions\WorkflowGovernedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Shared\Support\ConcurrencyError;
use App\Modules\Tenancy\Context\DueSites;
use App\Modules\Tenancy\Context\SitesFailed;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Publishes entries whose scheduled slot has arrived (status=scheduled, published_at<=now). Only the
 * websites that have one are visited (DueSites: one read for all of them). Runs per-site through Tenancy::eachSite so RLS + the model global scope resolve each tenant's own content
 * (a CLI has no site context otherwise) — the same shape as media:purge-trash. Scheduled every
 * minute so a page goes live within a minute of its slot.
 *
 * A lock conflict (deadlock, serialization failure, a lock not free within LOCK_TIMEOUT) ends that site's
 * batch: it is momentary, so it is not counted against one entry. So does a statement refused because an
 * earlier failure aborted the transaction: nothing more can run in it (all three: Shared\Support\ConcurrencyError).
 * The site is rolled back
 * as one and its entries stay due for the next minute's run, which the output and the log say with the site's id
 * (a lock that was only not free in time is not reported as a fault);
 * the sites after it are swept as usual. Any other fault outside one entry's work (the read of the due rows, the commit, a step
 * after it) costs that site only too, but is a failure: reported with the site's id, and the run ends with
 * a failure code (Tenancy::eachSite).
 *
 * A post approved for later under an approval workflow (entries.scheduled_by set) is not published
 * here directly: ApproveEntryForLater::publishDue applies the stage's publishing move through the
 * workflow engine as its approver, rights judged again. One it cannot publish (the approver lost the
 * right, the flow changed) goes back to waiting and is counted as held back; its author and approver
 * are told. So does one that stands at a stage of its flow with no approver on record (the approver's
 * account was deleted and scheduled_by went NULL): nobody approved what would go live. So does a plain
 * scheduled post whose section went under an approval flow after it was scheduled: back at the flow's
 * initial stage as a draft, its author told, counted once. One whose stage is itself a published one
 * (stale, never an approval) is skipped and counted. With the flow switched off since, either goes live
 * at its time like any scheduled post.
 *
 * A post whose publication would write an address other content already uses (its own, or a sub-page's
 * that moves with it: RouteConflictException, raised before anything is written and rolled back in the
 * publication's own savepoint) fails the same way every minute until someone changes an address. So it
 * leaves the due queue (ApproveEntryForLater::holdTakenAddress: a draft again, or back to waiting under
 * an approval flow), its author and whoever scheduled it are told once, and it is counted on its own
 * line. So does an official document that lacks something it needs on the website (its number, day, issuer…:
 * IncompleteLegalDocumentException, ApproveEntryForLater::holdIncompleteDocument): never published, its
 * author told once. Any other failure is reported and the entry stays due for the next run.
 */
class PublishDueEntries extends Command
{
    /**
     * How long the run waits for a lock before it puts the website off. A long change of one website (a content
     * pack being loaded) may hold one for minutes; the websites after it are published on time all the same.
     */
    private const string LOCK_TIMEOUT = '3s';

    #[\Override]
    protected $signature = 'entries:publish-due';

    #[\Override]
    protected $description = 'Publish scheduled entries whose publish time has arrived';

    public function handle(Tenancy $tenancy, DueSites $dueSites, PublishScheduledEntry $publisher, ApproveEntryForLater $approved): int
    {
        $published = 0;
        $skipped = 0;
        $failed = 0;
        $held = 0;
        $taken = 0;
        $expired = 0;
        $incomplete = 0;
        $blocked = 0;
        $closed = 0;
        $deferred = 0;
        $failure = null;

        // a lock conflict is momentary: told, and the site stays due for the next run
        $putOff = function (Throwable $e, int $siteId) use (&$deferred): bool {
            if (! self::isMomentary($e)) {
                return false;
            }

            // a lock that was only not free in time (a category still being moved, a post being saved), or a category
            // moved meanwhile, is ordinary work of a colleague, not a fault
            if (! $e instanceof SectionChangedMeanwhileException && ! ConcurrencyError::lockNotFree($e)) {
                report($e);
            }
            // which website waits is told every time; the schedule keeps no output, so the log has it too
            $this->line("Website {$siteId} is left for the next run after a lock conflict.");
            Log::info('entries:publish-due left a website for the next run after a lock conflict.', ['site_id' => $siteId]);
            $deferred++;

            return true;
        };

        try {
            // the counts come only once the site commits: a site rolled back published nothing
            $tenancy->eachSite(fn (): array => $this->sweepSite($publisher, $approved), kept: static function (array $counts) use (&$published, &$skipped, &$failed, &$held, &$taken, &$expired, &$incomplete, &$blocked, &$closed): void {
                [$sitePublished, $siteSkipped, $siteFailed, $siteHeld, $siteTaken, $siteExpired, $siteIncomplete, $siteBlocked, $siteClosed] = $counts;
                $published += $sitePublished;
                $skipped += $siteSkipped;
                $failed += $siteFailed;
                $held += $siteHeld;
                $taken += $siteTaken;
                $expired += $siteExpired;
                $incomplete += $siteIncomplete;
                $blocked += $siteBlocked;
                $closed += $siteClosed;
            }, siteIds: $dueSites->ids(DueSites::ENTRIES_PUBLISH, now()), putOff: $putOff);
        } catch (SitesFailed $failure) {
            // told below, after what was published
        }

        $this->info("Published {$published} scheduled entr(y/ies), skipped {$skipped} governed by an approval workflow, {$failed} failed, {$deferred} site(s) left for the next run after a lock conflict. {$held} approved entr(y/ies) held back and waiting for review again.");
        $this->info("{$taken} entr(y/ies) not published because an address they need is already in use: taken off the schedule, their author and scheduler told.");
        $this->info("{$blocked} entr(y/ies) not published because their content still holds a template's sample text, a placeholder or a reference that leads nowhere: taken off the schedule, their author and scheduler told.");
        $this->info("{$expired} entr(y/ies) past their end time before they went live: archived, never published.");
        $this->info("{$incomplete} official document(s) not published because facts they need are missing: taken off the schedule, their author and scheduler told.");
        $this->info("{$closed} post(s) not published because the plan does not include their section: taken off the schedule, their author and scheduler told.");

        if ($failure !== null) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * One site's due entries, inside its tenant transaction.
     *
     * @return array{int, int, int, int, int, int, int, int, int} published, skipped, failed, held back, address taken, past their end time, facts missing, blocked by the checklist, section not in the plan
     */
    private function sweepSite(PublishScheduledEntry $publisher, ApproveEntryForLater $approved): array
    {
        $counts = ['published' => 0, 'skipped' => 0, 'failed' => 0, 'held' => 0, 'taken' => 0, 'expired' => 0, 'incomplete' => 0, 'blocked' => 0, 'closed' => 0];
        DB::statement("set local lock_timeout = '".self::LOCK_TIMEOUT."'");   // until this site's transaction ends

        $due = Entry::query()
            ->where('status', 'scheduled')
            ->where('published_at', '<=', now())
            ->orderBy('id')
            ->get();
        LegalDocumentFiles::holdRun(array_values($due->all()));

        foreach ($due as $entry) {
            try {
                $outcome = $this->sweepEntry($entry, $publisher, $approved);
                if ($outcome !== 'not_due') {
                    $counts[$outcome]++;
                }
            } catch (Throwable $e) {
                // a lock conflict: the site rolls back as one and waits for the next run
                // (caught per site in handle())
                if (self::isMomentary($e)) {
                    throw $e;
                }

                // One entry must never take the sweep down with it. An escaping
                // exception would roll back the tenant transaction this loop runs in
                // (Tenancy::enter), un-publishing the entries that already went live,
                // and abort every site after this one. Reported, and left due: the
                // next run tries it again.
                report($e);
                $counts['failed']++;
            }
        }

        return [$counts['published'], $counts['skipped'], $counts['failed'], $counts['held'], $counts['taken'], $counts['expired'], $counts['incomplete'], $counts['blocked'], $counts['closed']];
    }

    /** A lock conflict, or a lock that was not free within LOCK_TIMEOUT. */
    private static function isMomentary(Throwable $e): bool
    {
        return ConcurrencyError::is($e) || ConcurrencyError::lockNotFree($e);
    }

    /** @return 'published'|'skipped'|'held'|'taken'|'expired'|'incomplete'|'blocked'|'closed'|'not_due' */
    private function sweepEntry(Entry $entry, PublishScheduledEntry $publisher, ApproveEntryForLater $approved): string
    {
        // its end time came before its publish run did: it never goes live, on either road
        if (UnpublishExpiredEntry::isPast($entry)) {
            return app(UnpublishExpiredEntry::class)->archiveScheduled($entry) ? 'expired' : 'not_due';
        }

        try {
            if ($entry->scheduled_by === null && $entry->workflow_state === null) {
                try {
                    // False: an editor trashed, unscheduled or rescheduled it after the read above.
                    return $publisher->handle($entry) ? 'published' : 'not_due';
                } catch (WorkflowGovernedException) {
                    // Scheduled before its section went under an approval flow: nobody approved it,
                    // so it is held back below as an approval with no approver is, never put live.
                }
            }

            // Approved for later under a workflow (or at a stage of one, its approver gone), or governed
            // since it was scheduled: only the engine puts it live, as its approver; with the flow
            // switched off since, as any scheduled post.
            return $approved->publishDue($entry);
        } catch (RouteConflictException $conflict) {
            // An address it needs is taken: permanent until someone edits one, so out of the queue, told once.
            return $approved->holdTakenAddress($entry, $conflict) ? 'taken' : 'not_due';
        } catch (IncompleteLegalDocumentException $refused) {
            // Permanent too, until someone fills in what is missing.
            return $approved->holdIncompleteDocument($entry, $refused) ? 'incomplete' : 'not_due';
        } catch (PublishBlockedException $blocked) {
            // Its content still holds an error of «Kiểm tra trước khi đăng»: it stays so until someone
            // edits it, so out of the queue, told once — never tried again every minute.
            return $approved->holdBlocked($entry, $blocked) ? 'blocked' : 'not_due';
        } catch (SectionReadOnlyException) {
            // Until the plan gives the section again: the post is kept there, only read.
            return $approved->holdClosedSection($entry) ? 'closed' : 'not_due';
        }
    }
}
