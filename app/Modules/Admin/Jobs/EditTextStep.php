<?php

declare(strict_types=1);

namespace App\Modules\Admin\Jobs;

use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Models\AiTextRun;
use App\Modules\Admin\Support\Ai\AiEntryRights;
use App\Modules\Admin\Support\Ai\AiTextJob;
use App\Modules\Admin\Support\Ai\AiTextPlacing;
use App\Modules\Admin\Support\Ai\AiTextPlan;
use App\Modules\Admin\Support\Ai\AiTextRuns;
use App\Modules\Admin\Support\Ai\AiTextSource;
use App\Modules\Admin\Support\Ai\AiTextStatus;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Cms\Support\EntryPassages;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiReserve;
use App\Modules\Shared\Ai\AiSlot;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\AiTurns;
use App\Modules\Shared\Ai\AiWords;
use App\Modules\Shared\Ai\Checks\Passage;
use App\Modules\Shared\Ai\Checks\PassageChange;
use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Editing\CheckRequest;
use App\Modules\Shared\Ai\Editing\EditedPassage;
use App\Modules\Shared\Ai\Editing\EditedText;
use App\Modules\Shared\Ai\Editing\EditPlace;
use App\Modules\Shared\Ai\Editing\EditRequest;
use App\Modules\Shared\Ai\Editing\EditText;
use App\Modules\Shared\Ai\Editing\PassageKind;
use App\Modules\Shared\Ai\Editing\TextEditorException;
use App\Modules\Shared\Ai\Editing\TextEditorFailure;
use App\Modules\Shared\Ai\Editing\TextVerdict;
use App\Modules\Shared\Ai\Writing\PostStorageException;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One part of a run over a text (AiTextRuns): one call that edits some of its passages, or the question of its
 * quality check. Nothing here touches the entry or the draft the text belongs to.
 *
 *  - Made for one run and one part: when the run moved on, was started anew or is gone, the job does nothing, so
 *    a job handed out twice stores and charges once.
 *  - Its parts: a short transaction that checks everything again and reads the words left; the slot
 *    (AiGateway::acquire); a second one that holds the words, then marks the run as running; the AI call, with
 *    no transaction open; a short one that asks once more, with nothing remembered, whether the person may still
 *    have this text edited; and a last one that locks the run, charges and stores the texts together. Then the
 *    slot goes and the next part is queued.
 *  - Turns: a part that finds no slot is put back and leaves a mark (AiTurns). While somebody else's stands,
 *    another website's or another person's of this one, a part (the first of a run too) is queued later than
 *    anybody is put back for, so the one that waits finds the slot; with nobody waiting it is queued at once.
 *  - The order of locks: the slot, then the row of the draft the text belongs to, if any, then the run's row, then
 *    the month's row of the word book (settle). The words are held before the rows are locked, never under them.
 *  - Only a text that can be put where it belongs and that a reader can tell from the old one is stored, and only
 *    what is stored is charged. A call that gives nothing to use fails its own part alone: the parts before stand
 *    and the next one goes on. It is recorded with its cost and counts toward the website's pause
 *    (AiGateway::failed). A part that comes back with nothing to store counts at once toward the day's limit of
 *    its job over the text (AiTextRuns::tooOften), whatever becomes of the run.
 *  - A right taken away, a plan closed, an entry in the Trash or a draft started over during the call: its texts
 *    are neither stored nor charged, and the run rests with that code.
 *  - What came in after the person's «stop» still lands, where it is shown. After anything else (started anew,
 *    run again) it is dropped and nothing is charged.
 *  - No free slot, or words held elsewhere for a moment: put back for some ten seconds, WAIT_SECONDS at most.
 *  - A part no worker took for so long that the run reads as died (AiTextRun::isStalled) is given up, neither asked
 *    nor charged: the text may be written anew since.
 *  - $tries is 1: a worker killed in the middle leaves the job to be handed out once more after the connection's
 *    retry_after, which ends in failed(); nothing was stored or charged then, and the part can be run again.
 */
final class EditTextStep implements ShouldQueue
{
    use Queueable;

    /** How long a part may be put back before it gives up. */
    public const int WAIT_SECONDS = 1800;

    /** The least and the most seconds a part is put back for. */
    private const array PUT_BACK_SECONDS = [8, 13];

    /** How long a queued part leaves the slot to somebody who waits: over the most of PUT_BACK_SECONDS, and the queue's own few seconds. */
    private const int TURN_SECONDS = AiTurns::SECONDS;

    public int $tries = 1;

    /** Longer than a slot lasts (AiGateway::lockSeconds), shorter than the connection's retry_after. */
    public int $timeout = 300;

    public bool $failOnTimeout = true;

    /** @param  int  $since  when the part was first queued (a Unix time) */
    public function __construct(
        public readonly int $siteId,
        public readonly int $runId,
        public readonly int $run,
        public readonly int $step,
        public readonly int $since,
    ) {
        $this->onConnection(WritePostStep::CONNECTION);
        $this->onQueue(WritePostStep::QUEUE);
        $this->afterCommit();
    }

    /** Queue the part $run stands at, the first one too, once the caller's transaction commits; later while somebody else waits. */
    public static function send(AiTextRun $run): void
    {
        $delay = AiTurns::othersWait($run->task(), AiTurns::who($run->site_id, $run->user_id)) ? self::TURN_SECONDS : null;
        self::dispatch($run->site_id, $run->id, $run->run, $run->step, CarbonImmutable::now()->getTimestamp())->delay($delay);
    }

    public function handle(Tenancy $tenancy, AiGateway $ai, AiWordQuota $quota, AiTextRuns $runs, EntryPassages $passages): void
    {
        $work = $tenancy->enter($this->siteId, fn (): array|string|null => $this->prepare($ai, $quota, $runs, $passages));
        if ($work === null) {
            return;
        }
        if (is_string($work)) {
            $this->rest($tenancy, $work);

            return;
        }
        $task = $work['request'] instanceof CheckRequest ? AiTask::Check : AiTask::Rewrite;
        $paused = $ai->pausedFor($task, $this->siteId);
        if ($paused !== null && $paused > 0) {
            $this->rest($tenancy, 'paused');

            return;
        }
        $slot = $paused === null ? null : $ai->acquire($task, $this->siteId, 'run:'.$this->runId);
        $who = AiTurns::who($this->siteId, $work['user']);
        if ($slot === null) {
            AiTurns::waits($task, $who);
            $this->putBack($tenancy);

            return;
        }
        try {
            AiTurns::came($task, $who);
            $outcome = $this->work($tenancy, $ai, $slot, $runs, $passages, $work);
        } finally {
            $slot->release();
        }
        // after the slot went, so the next part finds it free
        match ($outcome) {
            'busy' => $this->putBack($tenancy),
            'next' => $tenancy->enter($this->siteId, fn () => $this->queueNext()),
            'gone', 'rests' => null,
            default => $this->rest($tenancy, $outcome),
        };
    }

    /** The worker died, ran out of time, or the part broke outside a call: the run says so and can be run again. */
    public function failed(?Throwable $e = null): void
    {
        try {
            $this->rest(app(Tenancy::class), 'fault');
        } catch (Throwable $error) {
            report($error);
        }
    }

    /**
     * Everything the call needs, read and checked again; the code of what stops it; null when the run no longer
     * waits for this job.
     *
     * @return array{user: int, units: int, limit: int, request: EditRequest|CheckRequest, key: string, source: AiTextSource, passages: list<Passage>}|string|null
     */
    private function prepare(AiGateway $ai, AiWordQuota $quota, AiTextRuns $runs, EntryPassages $reader): array|string|null
    {
        // a right taken away stops the next part, also in a worker that lives on: the platform roles it
        // remembers are forgotten here, and the person is read anew below, with no role loaded yet
        app(PlatformAccess::class)->forgetMemo();
        $run = $this->read();
        if ($run === null || ! $this->isCurrent($run)) {
            return null;
        }
        $user = User::query()->whereKey($run->user_id)->first();
        $why = $user === null ? 'right' : $runs->refusal($user, $run->subject(), $run->task()) ?? ($run->kind === AiTextRun::CHECK ? $runs->tooOften($run->subject(), $run->kind) : null);
        if ($why !== null) {
            return $why;
        }
        try {
            $source = AiTextSource::fromStorage($run->source);
        } catch (PostStorageException $e) {
            report($e);

            return 'unreadable';
        }
        [$job, $part] = $run->at($this->step) ?? [0, 0];
        $asked = $run->jobs[$job] ?? null;
        $asks = $asked['parts'][$part] ?? null;
        if ($asked === null || $asks === null) {
            return 'unreadable';
        }
        $passages = $source->passages($reader);
        if ($run->kind === AiTextRun::CHECK) {
            $request = AiTextRuns::checkRequest($passages, $asked['ask'], $run->locale);
        } else {
            $edit = AiTextJob::fromStorage($asked['ask']);
            if ($edit === null) {
                return 'unreadable';
            }
            $request = AiTextPlan::request($edit, $asks, $passages, $run->locale);
        }
        $state = $quota->state($ai->period());
        if ($state['left'] < $asks['held']) {
            return 'quota';
        }

        return ['user' => $run->user_id, 'units' => $asks['held'], 'limit' => $state['limit'], 'request' => $request, 'key' => $asked['key'], 'source' => $source, 'passages' => $passages];
    }

    /**
     * Hold, call, land. `next` when a part follows, `rests` when none does, `gone` when the run no longer takes
     * the texts, `busy` to be put back, else the code of what stops the whole run.
     *
     * @param  array{user: int, units: int, limit: int, request: EditRequest|CheckRequest, key: string, source: AiTextSource, passages: list<Passage>}  $work
     */
    private function work(Tenancy $tenancy, AiGateway $ai, AiSlot $slot, AiTextRuns $runs, EntryPassages $reader, array $work): string
    {
        $held = $tenancy->enter($this->siteId, fn (): string => $this->claim($ai, $slot, $runs, $work));
        if ($held !== 'held') {
            return $held;
        }
        $slot->begin();
        try {
            $answer = $work['request'] instanceof CheckRequest ? $ai->checkText($work['request'], $slot) : $ai->editText($work['request'], $slot);
            [$results, $used] = $answer instanceof TextVerdict ? [[self::found($answer, $work['passages'])], []] : self::usable($answer, $work, $reader);
        } catch (Throwable $e) {
            report($e);
            if ($e instanceof TextEditorException && ! $e->failure->reachedAi()) {
                return $e->failure === TextEditorFailure::Off ? 'off' : $this->failPart($tenancy, 'refused');   // no call was made
            }
            $this->unkept($tenancy, $ai, $slot, 'failed', $e instanceof TextEditorException ? $e->failure->value : 'no_answer');

            return $this->failPart($tenancy, 'answer');
        }
        try {
            // asked before the transaction that charges, which then waits for none of these reads
            $landed = $tenancy->enter($this->siteId, $this->refusalNow(...))
                ?? $tenancy->enter($this->siteId, fn (): string => $this->land($ai, $slot, $runs, $results, $used));
        } catch (Throwable $e) {
            // the transaction that charged was rolled back: the hold is back, and goes with the record
            report($e);
            $slot->unsettled();
            $this->unkept($tenancy, $ai, $slot, 'failed', 'not_stored');

            return 'fault';
        }
        if ($landed !== 'next' && $landed !== 'rests') {
            $this->unkept($tenancy, $ai, $slot, 'skipped', $landed);
        }

        return $landed;
    }

    /** Why the person may not have the text edited any more, as a code, with nothing remembered from before the call; null: they may. */
    private function refusalNow(): ?string
    {
        AiEntryRights::forgetWhatIsRemembered();
        $run = $this->read();
        if ($run === null) {
            return 'gone';
        }
        $user = User::query()->whereKey($run->user_id)->first();

        return $user === null ? 'right' : app(AiTextRuns::class)->refusal($user, $run->subject(), $run->task());
    }

    /**
     * Hold the part's words, then mark the run as running, if it still waits for this job; `fault` when it waited so
     * long that it reads as died. Whoever writes the draft anew judges that behind the same lock.
     *
     * @param  array{user: int, units: int, limit: int, request: EditRequest|CheckRequest, key: string, source: AiTextSource, passages: list<Passage>}  $work
     */
    private function claim(AiGateway $ai, AiSlot $slot, AiTextRuns $runs, array $work): string
    {
        $reserved = $ai->reserve($slot, $work['units'], $work['limit'], $work['user']);
        if ($reserved !== AiReserve::Held) {
            // full: the words are there but held by another running part, so waiting helps
            return $reserved === AiReserve::Expiring ? 'quota' : 'busy';
        }
        $run = $this->locked();
        if ($run === null || ! $this->isCurrent($run)) {
            return 'gone';
        }
        if ($run->isStalled()) {
            return 'fault';
        }
        if ($run->kind === AiTextRun::CHECK) {
            $runs->countFree($run->subject(), $run->kind);
        }
        $run->put(['status' => AiTextStatus::Running, 'step_started_at' => CarbonImmutable::now(), 'error_code' => null]);

        return 'held';
    }

    /**
     * Of an answer, the texts that can be put where they belong and are not the old ones over again: as they are
     * stored, and as they are charged.
     *
     * @param  array{key: string, source: AiTextSource, passages: list<Passage>, ...}  $work
     * @return array{list<array<string, mixed>>, list<EditedPassage>}
     */
    private static function usable(EditedText $answer, array $work, EntryPassages $reader): array
    {
        $changes = [];
        $edits = [];
        $results = [];
        foreach ($answer->edits as $edit) {
            $adds = $edit->place !== EditPlace::Instead;
            // a text before a passage stands behind the one above it
            $at = $work['passages'][$edit->number - ($edit->place === EditPlace::Before ? 2 : 1)] ?? null;
            if ($at === null) {
                continue;
            }
            $heading = $adds && $edit->kind === PassageKind::Heading;
            $markup = $heading || (! $adds && AiTextPlan::isFormatted($at));
            $text = $heading ? '<h2>'.e($edit->text).'</h2>' : $edit->text;
            if (! $adds && AiTextPlacing::linesOf($markup ? EditText::plain($edit->text) : $edit->text) === AiTextPlacing::linesOf($markup ? EditText::plain($at->markup) : $at->text)) {
                continue;   // unchanged to a reader: its tags are the old ones already (EditText::keepTags)
            }
            $changes[] = $adds ? PassageChange::insertAfter($at->place, $at->mark, $text, $markup) : PassageChange::replace($at->place, $at->mark, $text, $markup);
            $edits[] = $edit;
            $results[] = [
                'job' => $work['key'], 'action' => $adds ? 'insert_after' : 'replace', 'place' => $at->place, 'mark' => $at->mark,
                'text' => $text, 'markup' => $markup, 'heading' => $edit->kind === PassageKind::Heading,
                'was' => $adds ? '' : $at->text, 'now' => $adds ? $edit->text : trim(EditText::plain($edit->text)), 'words' => AiWords::count([$edit->text]),
                'to_read' => array_map(static fn (PostFigure $figure): string => $figure->words, $edit->toRead), 'lost' => $edit->lost, 'kept' => true,
            ];
        }
        foreach ($work['source']->change($reader, $changes)[1]->refused as $refused) {
            unset($edits[$refused['change']], $results[$refused['change']]);
        }

        return [array_values($results), array_values($edits)];
    }

    /**
     * What a check found, its passages by place and mark.
     *
     * @param  list<Passage>  $passages
     * @return array<string, mixed>
     */
    private static function found(TextVerdict $verdict, array $passages): array
    {
        $named = static fn (?int $number): ?array => $number === null || ! isset($passages[$number - 1]) ? null : ['place' => $passages[$number - 1]->place, 'mark' => $passages[$number - 1]->mark];

        return [
            'unanswered' => $verdict->unanswered,
            'strays' => array_values(array_filter(array_map($named, $verdict->strays))),
            'call' => $verdict->call->value,
            'call_passage' => $named($verdict->callPassage),
        ];
    }

    /**
     * Charge and store in the caller's transaction, both or neither: `next`, `rests`, `gone`, `expired`, or
     * `changed` when the draft the text belongs to was started over.
     *
     * @param  list<array<string, mixed>>  $results
     * @param  list<EditedPassage>  $used
     */
    private function land(AiGateway $ai, AiSlot $slot, AiTextRuns $runs, array $results, array $used): string
    {
        $run = $this->locked();
        if ($run === null || ! $this->takes($run)) {
            return 'gone';
        }
        if ($run->draft_id !== null && AiPostDraft::query()->whereKey($run->draft_id)->where('ulid', $run->draft_ulid)->doesntExist()) {
            return 'changed';
        }
        $words = $used === [] ? 0 : AiGateway::editCharge($slot, $used);
        if ($ai->settle($slot, 'ok', $words) === null) {
            return 'expired';
        }
        $at = $run->at($this->step);
        $stopped = $run->status === AiTextStatus::Stopped;
        $run->forceFill(['results' => [...$run->results, ...$results], 'words_charged' => $run->words_charged + $words]);
        if ($run->kind === AiTextRun::EDIT && $results === [] && $at !== null) {
            $job = $run->jobs[$at[0]];
            $runs->countFree($run->subject(), $run->kind, $job['key'], count($job['parts']));
        }

        return $this->moveOn($run, $run->jobsWith($this->step, AiTextRun::DONE, charged: $words), $stopped);
    }

    /** The part gave nothing to use: it says so, and the next one goes on. */
    private function failPart(Tenancy $tenancy, string $code): string
    {
        return $tenancy->enter($this->siteId, function () use ($code): string {
            $run = $this->locked();

            return $run === null || ! $this->takes($run) ? 'gone'
                : $this->moveOn($run, $run->jobsWith($this->step, AiTextRun::FAILED, $code), $run->status === AiTextStatus::Stopped);
        });
    }

    /**
     * Store the run with this part behind it, waiting at its next part or at rest.
     *
     * @param  list<array<string, mixed>>  $jobs
     */
    private function moveOn(AiTextRun $run, array $jobs, bool $stopped): string
    {
        $run->forceFill(['jobs' => $jobs]);
        $next = $stopped ? null : $run->nextStep();
        $rests = $run->restingStatus();
        $run->put([
            'step' => $next ?? $run->step, 'step_started_at' => $next === null ? null : CarbonImmutable::now(),
            'status' => $next === null ? $rests : AiTextStatus::Queued,
            'error_code' => $next === null && $rests === AiTextStatus::Failed ? 'answer' : null,
        ]);

        return $next === null ? 'rests' : 'next';
    }

    /** Queue the part after this one once this one is stored, unless the person did something since. */
    private function queueNext(): void
    {
        $run = AiTextRun::query()->whereKey($this->runId)->first(['id', 'site_id', 'user_id', 'kind', 'run', 'step', 'status']);
        if ($run !== null && $run->run === $this->run && $run->step !== $this->step && $run->status === AiTextStatus::Queued) {
            self::send($run);
        }
    }

    /** Record a call whose texts are not kept: its cost, nothing charged, one more toward the pause. */
    private function unkept(Tenancy $tenancy, AiGateway $ai, AiSlot $slot, string $status, string $code): void
    {
        $ai->failed($slot->task, $this->siteId);
        try {
            $tenancy->enter($this->siteId, fn (): ?int => $ai->settle($slot, $status, 0, $code));
        } catch (Throwable $e) {
            $slot->unsettled();
            report($e);
        }
    }

    /**
     * No part runs any more, for the reason $code; what came in stands and the rest is left. After a fault this
     * part may be stored all the same, with the next one not queued: it is queued here, and one queued twice runs
     * once (isCurrent()).
     */
    private function rest(Tenancy $tenancy, string $code): void
    {
        $tenancy->enter($this->siteId, function () use ($code): void {
            if ($code === 'fault') {
                $this->queueNext();
            }
            $run = $this->locked();
            if ($run === null || ! $this->takes($run)) {
                return;
            }
            $stopped = $run->status === AiTextStatus::Stopped;
            $run->leaveTheRest();
            $run->put([
                'status' => $stopped || $code === 'quota' ? AiTextStatus::Stopped : AiTextStatus::Failed,
                'step_started_at' => null, 'error_code' => $stopped ? null : $code,
            ]);
        });
    }

    private function putBack(Tenancy $tenancy): void
    {
        if (CarbonImmutable::now()->getTimestamp() - $this->since >= self::WAIT_SECONDS) {
            $this->rest($tenancy, 'busy');

            return;
        }
        // a new job rather than release(): a release would count as the one try this job has
        self::dispatch($this->siteId, $this->runId, $this->run, $this->step, $this->since)->delay(random_int(...self::PUT_BACK_SECONDS));
    }

    private function read(): ?AiTextRun
    {
        return AiTextRun::query()->whereKey($this->runId)->first();
    }

    /** The run, its row locked. The draft it is over, if any, is locked first and kept as long as the run (AiPostDraft::keepOn). */
    private function locked(): ?AiTextRun
    {
        $draft = AiTextRun::query()->whereKey($this->runId)->first(['id', 'draft_id', 'draft_ulid']);
        if ($draft?->draft_id !== null) {
            AiPostDraft::keepOn($draft->draft_id, (string) $draft->draft_ulid);
        }

        return AiTextRun::query()->whereKey($this->runId)->lockForUpdate()->first();
    }

    /** Whether the run waits for exactly this job. */
    private function isCurrent(AiTextRun $run): bool
    {
        return $run->run === $this->run && $run->step === $this->step && $run->status->isActive();
    }

    /**
     * Whether the run still takes what this part brings: it waits for it, or the person only pressed «stop» since.
     * A stopped run stays at its step once the part is stored, so the part itself must be one still left.
     */
    private function takes(AiTextRun $run): bool
    {
        if ($this->isCurrent($run)) {
            return true;
        }
        [$job, $part] = $run->at($this->step) ?? [-1, -1];

        return $run->run === $this->run + 1 && $run->step === $this->step && $run->status === AiTextStatus::Stopped && $run->error_code === null
            && ($run->jobs[$job]['parts'][$part]['state'] ?? null) === AiTextRun::LEFT;
    }
}
