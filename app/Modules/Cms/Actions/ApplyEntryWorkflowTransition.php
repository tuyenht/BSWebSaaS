<?php

namespace App\Modules\Cms\Actions;

use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Exceptions\EntryNotGovernedException;
use App\Modules\Cms\Exceptions\ExpiredContentException;
use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Exceptions\PublishBlockedException;
use App\Modules\Cms\Exceptions\SectionChangedMeanwhileException;
use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Support\CategoryPublicCounts;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\DefaultLanguageText;
use App\Modules\Cms\Support\EntryDraftFolder;
use App\Modules\Cms\Support\EntryNotifier;
use App\Modules\Cms\Support\EntryStatusAudit;
use App\Modules\Cms\Support\EntryWorkflowResolver;
use App\Modules\Cms\Support\LegalDocumentPublication;
use App\Modules\Cms\Support\PublicationDate;
use App\Modules\Cms\Support\SectionWrites;
use App\Modules\Identity\Models\User;
use App\Modules\Workflow\Exceptions\InvalidTransitionException;
use App\Modules\Workflow\Services\WorkflowEngine;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Workflow Tầng-2 (design.md §15.4) — Cms is the engine's first consumer. The engine owns the
 * rules (edge exists, origin matches, permission, note) and returns the destination state; this
 * action owns what that means for an Entry: its workflow_state, its public lifecycle status, and
 * its route.
 *
 * The two writes live in ONE transaction: a log row saying "approved" while the entry stayed
 * unpublished (or a published entry with no route) is exactly the divergence the engine refuses
 * to own by writing the subject itself.
 *
 * Visibility is decided by the STATE FLAG, never by a state's name: only `is_published` puts
 * content live, so a site may call its final stage anything. Rejecting live content back down
 * therefore takes it offline again, which is the point of an approval gate. A pending change to
 * the live entry is folded into it then (EntryDraftFolder), in the same transaction.
 *
 * A move made from another language takes a default-language text that has never been on the website along
 * at every stage, as «Đăng» and «Gửi duyệt» do (DefaultLanguageText): what goes live was sent and judged.
 */
final readonly class ApplyEntryWorkflowTransition
{
    public function __construct(
        private EntryWorkflowResolver $workflows,
        private WorkflowEngine $engine,
        private RouteSync $routes,
        private EntryNotifier $notifier,
        private RecordEntryRevision $revisions,
        private CategoryPublicCounts $publicCounts,
        private EntryDraftFolder $folder,
        private LegalDocumentPublication $documents,
        private PublicationDate $publicationDate,
        private DefaultLanguageText $defaultText,
    ) {}

    /**
     * Move an entry along its workflow; returns the destination state key.
     *
     * @throws EntryNotGovernedException no workflow governs this entry (the caller should use tier-1)
     * @throws InvalidTransitionException not a move of this flow from where the entry stands, a missing required note, or its section changed meanwhile
     * @throws SectionChangedMeanwhileException its category went to another place in its section meanwhile, where its address holds that place: nothing was written, try again; or the sweep met a change of section, and tries again on its next run
     * @throws AuthorizationException the actor lacks the move's permission, or sends an entry they may not edit
     * @throws SectionReadOnlyException a move a section outside the website's plan does not take (SectionWrites::allowsMove())
     * @throws IncompleteLegalDocumentException a move that publishes an official document lacking something it needs on the website
     */
    public function handle(
        Entry $entry,
        string $locale,
        User $actor,
        string $transitionKey,
        ?string $note = null,
        ?int $assignTo = null,
    ): string {
        $translation = $entry->translationFor($locale)
            ?? throw new RuntimeException("Entry {$entry->id} has no '{$locale}' translation to move.");

        $workflow = $this->workflows->forEntry($entry)
            ?? throw EntryNotGovernedException::for($entry->id);

        $fromStatus = $entry->status;

        // The categories' public totals follow the entry and its translation as one change
        // (CategoryPublicCounts), inside the transition's transaction.
        // $onTime: the sweep putting live a post approved for later, as its approver (ApproveEntryForLater).
        return DB::transaction(fn (): string => $this->publicCounts->track('entry_taxonomies', [$entry->id], function () use ($entry, $translation, $locale, $actor, $workflow, $transitionKey, $note, $assignTo, $fromStatus): string {
            // Take the row lock FIRST, then read. A shared review inbox makes two people acting
            // on the same post routine; if the stage were read before the lock, both would read
            // the same value, then queue on the lock and both pass the engine's origin guard —
            // two trail rows, two audit rows, a last-writer-wins status, and one reviewer told
            // their decision stuck when it did not. Reading after the lock makes the second
            // caller see the first one's result and be refused, which is the point.
            Entry::withTrashed()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            $entry->refresh();
            app(CategoryScopes::class)->forgetReach();   // the member's limits as they are now, not as the screen read them
            $wasLive = $entry->status === 'published';
            $onTime = $entry->status === 'scheduled' && $entry->scheduled_by === $actor->id
                && $entry->published_at instanceof DateTimeInterface && $entry->published_at <= now();

            // Trashed content stays off the website until it is restored, whichever tier moves it.
            if ($entry->trashed()) {
                throw new AuthorizationException(__('entries.err_publish_forbidden'));
            }
            // the language too: a save that finished while this waited may have changed its status
            $translation->refresh();
            $entry->loadMissing('taxonomies');   // read once for the checks and the address below

            // An entry created before the workflow was switched on carries no state yet: live
            // content stands at the published stage, anything else at the initial one — never
            // stranded outside the machine, never hidden by joining it.
            $fromState = $this->workflows->originFor($workflow, $entry);

            // The engine knows the move's permission, not the entry: sending someone else's
            // draft along also needs the right to edit it. Judged on the locked row.
            $this->workflows->authorizeMove($workflow, $transitionKey, $entry, $actor);
            app(SectionWrites::class)->guardMove($entry, $workflow, $transitionKey);

            $destination = $this->engine->apply(
                $workflow, $transitionKey, $fromState, $actor, $entry->id, $locale, $note, $assignTo,
            );
            // judged before anything is written: the default-language text that moves with this one
            $along = $this->defaultText->goingWith($entry, $locale);
            $going = $along === null ? [$locale] : [$locale, $along->locale];
            // not live past its end time (the move and its trail row roll back with the refusal)
            if ($destination->is_published) {
                ExpiredContentException::guard($entry->expires_at);
                try {
                    foreach ($going as $language) {
                        $this->documents->guard($entry, $language);   // nor an official document before its facts are complete
                    }
                } catch (SectionChangedMeanwhileException $changed) {
                    // in another section, the flow that let this move through is not its section's any more (the sweep
                    // tries again by itself); in another place of the same one it is, so the person tries again too
                    throw $onTime || $changed->placeOnly ? $changed : InvalidTransitionException::wrongOrigin($transitionKey, $fromState);
                }
            }
            // live, or sent for review from the start: never with a template's sample text, a placeholder
            // or a reference that leads nowhere; sent back, moved between review stages, or off the
            // website («Lưu trữ») is always allowed (the stage that puts it live judges it again)
            if ($destination->is_published || (! $destination->is_initial && ! $destination->is_terminal && $fromState === $workflow->initialState()?->key)) {
                // a live entry that stays live puts up nothing it already shows; one leaving the website for
                // review is judged on all it would put back
                PublishBlockedException::guard($entry, going: $going, keepsLive: $wasLive && $destination->is_published);
            }

            // Map the workflow stage onto the public lifecycle: live only when the stage says so;
            // back at the start = a draft again; anywhere in between = in the pipeline, not public.
            // An end of the line that is not live (a site's «Lưu trữ») is off the website with its
            // content kept: archived, never "waiting for review".
            $status = match (true) {
                $destination->is_published => 'published',
                $destination->is_initial => 'draft',
                $destination->is_terminal => 'archived',
                default => 'pending',
            };

            $entry->update([
                'workflow_state' => $destination->key,
                'status' => $status,
                // Going live dates the entry by the same rule as «Đăng» (PublicationDate): the decision to
                // publish is being taken today, and post lists order by this column, so a slot still to
                // come — an entry scheduled before the flow was switched on — must not park it on top.
                // A post approved for later that a move takes elsewhere drops the time it was approved for.
                'published_at' => match (true) {
                    $destination->is_published => $this->publicationDate->whenPutLive($entry),
                    $entry->scheduled_by !== null => null,
                    default => $entry->published_at,
                },
                'assigned_to' => $assignTo ?? $entry->assigned_to,
                // Any move ends an approval for later (ApproveEntryForLater): the post now stands wherever this move put it.
                'scheduled_by' => null,
            ]);
            // read under the lock (the translation in hand was read before it); asked only where it matters
            $languageWasLive = $wasLive && $destination->is_published && $entry->translationFor($locale)?->status === 'published';
            $translation->update(['status' => $status]);
            $along?->update(['status' => $status]);

            // Leaving the website: a pending change of the live entry goes into it, nobody's work lost.
            if ($wasLive && $status !== 'published') {
                $this->folder->fold($entry, $actor);
            }

            if ($destination->is_published) {
                $this->routes->sync($entry, $locale, $translation->slug);
                if ($along !== null) {
                    $this->routes->sync($entry, $along->locale, $along->slug);
                }
                // a page's sub-pages follow the address it went live at (left behind while it was offline);
                // a page already live: only a language going live now
                if (! $wasLive) {
                    $this->routes->syncSubPagesOf($entry);
                } elseif (! $languageWasLive) {
                    $this->routes->syncSubPagesOf($entry, $locale);
                }
                $this->revisions->forAllLocales($entry, RevisionKind::Publish, $actor);
            }

            // The workflow_log row is the transition's own record; this line is what lets ONE
            // query answer "who changed this entry's status, by any road" across tier-1 and tier-2.
            // In the same transaction as the move, like the notices: a clash here takes the move back too.
            EntryStatusAudit::record($entry, $fromStatus, $entry->status, 'workflow', $actor, ['transition' => $transitionKey]);

            if ($onTime && $entry->status === 'published') {
                $this->notifier->publishedOnTime($entry, $locale);   // «… đã tự đăng theo giờ hẹn», not "… đã đăng"
            } else {
                $this->notify($entry, $locale, $actor, $note, $assignTo);
            }

            return $destination->key;
        }));
    }

    /**
     * Who hears about this move: an assignee is told the work is theirs; the author learns their
     * entry went live, or came back with the reviewer's note; otherwise the reviewers learn that
     * something waits for them. Part of the move's own transaction.
     */
    private function notify(Entry $entry, string $locale, User $actor, ?string $note, ?int $assignTo): void
    {
        if ($assignTo !== null) {
            $this->notifier->assigned($entry, $locale, $actor, $assignTo);
        }

        match ($entry->status) {
            'published' => $this->notifier->published($entry, $locale, $actor),
            'draft' => $this->notifier->returned($entry, $locale, $actor, $note),
            'archived' => null,   // taken off the website: nothing waits for anyone
            default => $assignTo === null ? $this->notifier->awaitingReview($entry, $locale, $actor, 'entries.review') : null,
        };
    }
}
