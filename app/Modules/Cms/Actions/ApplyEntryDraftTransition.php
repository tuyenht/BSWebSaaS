<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions;

use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Exceptions\EntryDraftRejectedException;
use App\Modules\Cms\Exceptions\EntryNotGovernedException;
use App\Modules\Cms\Exceptions\PublishBlockedException;
use App\Modules\Cms\Exceptions\RouteConflictException;
use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\EntryDraftApplier;
use App\Modules\Cms\Support\EntryDraftAudit;
use App\Modules\Cms\Support\EntryNotifier;
use App\Modules\Cms\Support\EntryWorkflowResolver;
use App\Modules\Cms\Support\SectionWrites;
use App\Modules\Identity\Models\User;
use App\Modules\Workflow\Exceptions\InvalidTransitionException;
use App\Modules\Workflow\Models\Workflow;
use App\Modules\Workflow\Models\WorkflowState;
use App\Modules\Workflow\Services\WorkflowEngine;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Moves a live entry's pending change through the entry's own approval workflow (design.md §8,
 * §15.4): the same stages and the same permissions as the entry, with the trail row marked as a
 * change so it never reads as the post leaving the website. The engine decides whether the move
 * is legal; this action decides what it means for the change.
 *
 * The entry stays live and at its stage throughout. Only a move onto a stage that publishes
 * applies the change: its content is written onto the entry through the editor's checks (a new
 * address moves the route and leaves a 301), a `publish` revision is recorded in the approver's
 * name, the change is deleted and an audit line says so — all in the transaction that holds the
 * trail row, so an address clash rolls everything back and the change stays as it was.
 *
 * Every move carries the change's version as the screen showed it: a change returned, edited and
 * sent again lands on the same stage, and a reviewer's older tab must not approve content they
 * never read.
 */
final readonly class ApplyEntryDraftTransition
{
    public function __construct(
        private EntryWorkflowResolver $workflows,
        private WorkflowEngine $engine,
        private EntryDraftApplier $applier,
        private RecordEntryRevision $revisions,
        private EntryNotifier $notifier,
        private SectionResolver $sections,
    ) {}

    /**
     * Move the change; returns the destination stage key.
     *
     * @param  string  $locale  the language the move was made from (trail row and notices)
     * @param  string  $seenVersion  EntryDraft::version() of the change the actor was shown
     *
     * @throws EntryNotGovernedException no workflow governs this entry (apply with ApplyEntryDraft)
     * @throws EntryDraftRejectedException not_live · change_stale · content_invalid · category_governed · slug_taken · subpage_path_taken
     * @throws SectionReadOnlyException the post's section is outside the website's plan, and the move is not back to the starting stage
     * @throws InvalidTransitionException unknown move, wrong origin, or a missing required note
     * @throws AuthorizationException the actor lacks the move's permission, sends a change to an entry they may not edit (or moves an unsent one on without that right), the entry or the change's category lies outside their category limits, or $assignTo cannot take the change on
     */
    public function handle(
        Entry $entry,
        string $locale,
        User $actor,
        string $transitionKey,
        string $seenVersion,
        ?string $note = null,
        ?int $assignTo = null,
    ): string {
        try {
            return DB::transaction(function () use ($entry, $locale, $actor, $transitionKey, $seenVersion, $note, $assignTo): string {
                // Lock the entry FIRST, then read the change: two reviewers acting on the same
                // change queue here, and the second one reads the first one's result.
                Entry::withTrashed()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
                $entry->refresh();
                // The screen asked for the post's section before this waited, and its category may have moved since,
                // to another section or out of the actor's limits.
                $this->sections->flush();
                app(CategoryScopes::class)->forgetReach();

                // Read under the lock, like the change: the workflow is the one governing now.
                $workflow = $this->workflows->forEntry($entry)
                    ?? throw EntryNotGovernedException::for($entry->id);

                if ($entry->status !== 'published' || $entry->trashed()) {
                    throw new EntryDraftRejectedException('not_live');
                }
                app(SectionWrites::class)->guardMove($entry, $workflow, $transitionKey, ofChange: true);

                $change = EntryDraft::query()->where('entry_id', $entry->id)->first();
                if ($change === null || ! hash_equals($change->version(), $seenVersion)) {
                    throw new EntryDraftRejectedException('change_stale');
                }

                // Sending a change on is working on its entry: the same per-entry rule as the entry's own moves.
                $this->workflows->authorizeMove($workflow, $transitionKey, $entry, $actor);
                // A change may re-file the post: whoever moves it on must be able to write there too.
                $this->workflows->authorizeChangeTarget($change, $entry, $actor);
                $origin = $this->workflows->changeOriginFor($workflow, $change);
                // An unsent change is its writers' work, whatever move a site's own flow offers from there.
                if (! $this->workflows->mayMoveChangeFrom($workflow, $origin, $entry, $actor)) {
                    throw new AuthorizationException(__('workflow.err_transition_forbidden'));
                }
                $this->authorizeAssignee($workflow, $transitionKey, $entry, $change, $assignTo);

                $destination = $this->engine->apply(
                    $workflow, $transitionKey, $origin, $actor,
                    $entry->id, $locale, $note, $assignTo, WorkflowEngine::TARGET_CHANGE,
                );
                // live, or sent for review from the start: never with a template's sample text, a placeholder
                // or a reference that leads nowhere; sent back or moved between review stages is always
                // allowed (the move and its trail row roll back with a refusal)
                // (only the change's languages go live: those it carries, whatever language the editor is on)
                if ($destination->is_published || (! $destination->is_initial && ! $destination->is_terminal && $origin === $workflow->initialState()?->key)) {
                    PublishBlockedException::guard($entry, $change, []);
                }

                if ($destination->is_published) {
                    $this->applyLive($entry, $change, $actor, $destination);
                } else {
                    $change->update([
                        'workflow_state' => $destination->key,
                        'assigned_to' => $assignTo ?? $change->assigned_to,
                    ]);
                }

                // part of the same move: a clash here takes both back
                $this->notify($entry, $locale, $actor, $destination, $change, $note, $assignTo);

                return $destination->key;
            });
        } catch (RouteConflictException $e) {
            throw EntryDraftRejectedException::fromRouteConflict($e, $entry->id);
        }
    }

    /**
     * A change is handed only to a member of this website who can move it on from where it is going
     * (the inbox's own rule for «Giao cho»), never to any users.id the caller passes. A move the
     * workflow does not define passes through, for the engine to report.
     *
     * @throws AuthorizationException
     */
    private function authorizeAssignee(Workflow $workflow, string $transitionKey, Entry $entry, EntryDraft $change, ?int $assignTo): void
    {
        $transition = $assignTo !== null ? $workflow->transitions()->where('key', $transitionKey)->first() : null;
        if ($transition === null) {
            return;
        }

        $next = $workflow->transitions()->where('from_state', $transition->to_state)->get();
        $member = $this->workflows->membersWhoMayApply($next, $entry, $change)?->whereKey($assignTo)->exists() === true;
        if (! $member) {
            throw new AuthorizationException(__('workflow.err_transition_forbidden'));
        }
    }

    /** Write the change onto the website, keep what went live, and close the change. */
    private function applyLive(Entry $entry, EntryDraft $change, User $actor, WorkflowState $destination): void
    {
        $applied = $this->applier->apply($entry, $change, actor: $actor);

        // What visitors now see is kept in the approver's name: every language when a shared
        // field changed (it is part of every language's page), otherwise the languages changed.
        if ($applied['all_locales']) {
            $this->revisions->forAllLocales($entry, RevisionKind::Publish, $actor);
        } else {
            foreach ($applied['translations'] as $translation) {
                $this->revisions->forLocale($entry, $translation, RevisionKind::Publish, $actor);
            }
        }

        $change->delete();

        EntryDraftAudit::record(EntryDraftAudit::APPLIED, $entry, $actor, $applied['locales'], $destination->key, [
            'via' => 'workflow',
            'dropped_media' => $applied['dropped_media'],
        ]);
    }

    /**
     * The same people hear of a change as of the entry: an assignee that the work is theirs; the
     * change's author that it went live or came back with the note; otherwise the reviewers.
     */
    private function notify(Entry $entry, string $locale, User $actor, WorkflowState $destination, EntryDraft $change, ?string $note, ?int $assignTo): void
    {
        if ($assignTo !== null) {
            $this->notifier->assigned($entry, $locale, $actor, $assignTo, $change);
        }

        if ($destination->is_published) {
            $this->notifier->published($entry, $locale, $actor, $change);
        } elseif ($destination->is_initial) {
            $this->notifier->returned($entry, $locale, $actor, $note, $change);
        } elseif ($assignTo === null) {
            $this->notifier->awaitingReview($entry, $locale, $actor, 'entries.review', $change);
        }
    }
}
