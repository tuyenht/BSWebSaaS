<?php

namespace App\Modules\Cms\Actions;

use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Exceptions\PublishBlockedException;
use App\Modules\Cms\Exceptions\SectionChangedMeanwhileException;
use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Cms\Exceptions\WorkflowGovernedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Support\CategoryPublicCounts;
use App\Modules\Cms\Support\EntryStatusAudit;
use App\Modules\Cms\Support\EntryWorkflowResolver;
use App\Modules\Cms\Support\LegalDocumentPublication;
use App\Modules\Cms\Support\SectionWrites;
use Illuminate\Support\Facades\DB;

/**
 * Publishes a scheduled entry when its time arrives — the counterpart to PublishEntry's Tầng-1
 * flow, but driven by the `entries:publish-due` scheduler. There is NO actor gate here: the entry
 * was already scheduled by an authorized user, and the scheduler is the authority. The entry and
 * every one of its translations go `published`, and each locale's route is synced (nested paths +
 * 301 history via RouteSync). published_at is left as the scheduled slot. Runs inside a site's
 * tenant context (the command enters it).
 *
 * The sweep reads the due rows before it publishes them one by one, and an editor can still trash
 * a post, set it back to draft or move its slot in between. So the row is locked and re-read first,
 * like PublishEntry and the workflow actions, and only a row that is STILL scheduled, out of the
 * Trash and due goes live; anything else is left exactly as the editor put it.
 *
 * The scheduler is not an approver: an entry scheduled while tier-1 was in force whose section
 * has SINCE been put under a workflow is refused here (WorkflowGovernedException), never pushed live
 * behind the gate's back; entries:publish-due then holds it back through ApproveEntryForLater.
 */
final readonly class PublishScheduledEntry
{
    public function __construct(
        private RouteSync $routes,
        private EntryWorkflowResolver $workflows,
        private RecordEntryRevision $revisions,
        private CategoryPublicCounts $publicCounts,
        private LegalDocumentPublication $documents,
    ) {}

    /**
     * @return bool true when this call put the entry live; false when the row was no longer due
     *              (trashed, gone, no longer scheduled, or its slot moved into the future) and
     *              nothing was written
     *
     * @throws WorkflowGovernedException an active workflow governs this entry — only a transition may publish it
     * @throws SectionReadOnlyException the plan no longer gives the post's section (nothing was written)
     * @throws IncompleteLegalDocumentException an official document that lacks something it needs on the website (nothing was written)
     * @throws SectionChangedMeanwhileException its section, or the place of its category that its address holds, changed while this waited: nothing was written, try again
     * @throws PublishBlockedException content that still holds an error of «Kiểm tra trước khi đăng» (nothing was written)
     */
    public function handle(Entry $entry): bool
    {
        // Atomic: if any locale's route sync conflicts, roll the whole publish back rather than
        // leave the entry `published` with some locales unrouted.
        if (! DB::transaction(fn (): bool => $this->publicCounts->track('entry_taxonomies', [$entry->id], fn (): bool => $this->publishLocked($entry)))) {
            return false;
        }

        // Only a scheduled entry is ever published here (checked under the lock).
        EntryStatusAudit::record($entry, 'scheduled', 'published', 'scheduler');

        return true;
    }

    /** False when the entry was no longer due and nothing changed. */
    private function publishLocked(Entry $entry): bool
    {
        // Lock FIRST, then read: every check below judges the row as it is now, not as the sweep
        // read it. refresh() also reloads any relation already loaded (translations, categories),
        // and one not loaded yet is read after this point, so the slugs and section are current.
        $locked = Entry::withTrashed()->whereKey($entry->id)->lockForUpdate()->first();

        if ($locked === null) {
            return false;   // purged from the Trash in the meantime
        }

        $entry->refresh();

        $due = $entry->status === 'scheduled'
            && ! $entry->trashed()
            && $entry->published_at !== null
            && $entry->published_at <= now()
            // past its end time it never goes live: entries:publish-due archives it instead
            && ! UnpublishExpiredEntry::isPast($entry);

        if (! $due) {
            return false;
        }

        $entry->loadMissing('taxonomies');   // read once for the checks and addresses below
        app(SectionWrites::class)->guard($entry);

        // Asked of the locked row: the post may have been re-filed into a governed section since.
        if ($this->workflows->forEntry($entry) !== null) {
            throw new WorkflowGovernedException;
        }
        // every language goes live below, so each one's title is asked for
        $this->documents->guard($entry);
        // judged again when the time comes: a form, a category or a shared block may be gone since
        PublishBlockedException::guard($entry);

        $entry->update(['status' => 'published']);

        foreach ($entry->translations as $translation) {
            $translation->update(['status' => 'published']);
            $this->routes->sync($entry, $translation->locale, $translation->slug);
        }
        // a page's sub-pages follow the addresses it went live at (left behind while it was offline)
        $this->routes->syncSubPagesOf($entry);

        // The scheduler has no actor: created_by stays null.
        $this->revisions->forAllLocales($entry, RevisionKind::Publish, null);

        return true;
    }
}
