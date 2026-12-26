<?php

declare(strict_types=1);

namespace App\Modules\Admin\Jobs;

use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Ai\AiPostDraftStatus;
use App\Modules\Admin\Support\Ai\AiSiteVoice;
use App\Modules\Admin\Support\Ai\AiVoiceSamples;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiReserve;
use App\Modules\Shared\Ai\AiSlot;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostBriefLimits;
use App\Modules\Shared\Ai\Writing\PostDigest;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostSteps;
use App\Modules\Shared\Ai\Writing\PostStorageException;
use App\Modules\Shared\Ai\Writing\PostVoice;
use App\Modules\Shared\Ai\Writing\PostWriterException;
use App\Modules\Shared\Ai\Writing\PostWriterFailure;
use App\Modules\Shared\Ai\Writing\VoiceManner;
use App\Modules\Shared\Ai\Writing\WrittenFinish;
use App\Modules\Shared\Ai\Writing\WrittenOutline;
use App\Modules\Shared\Ai\Writing\WrittenSection;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One step of a post AI writes in the background: its outline, one of its rows, or its titles and excerpt
 * (AiPostDraft::$step). Nothing here touches the post itself.
 *
 *  - Made for one run and one step of a draft: when the draft moved on, was started anew or is gone, the job
 *    does nothing, so a job handed out twice writes and charges once.
 *  - Its parts: a short transaction that checks everything again and reads the words left; the slot
 *    (AiGateway::acquire, one step per draft and per website); a second one that holds the words, then marks
 *    the draft as being written; the AI call, with no transaction open; and a last one that locks the draft,
 *    charges and stores the text together. Then the slot goes, and the next step is queued behind whatever
 *    other websites have waiting, so the websites take turns.
 *  - The people of one website take turns too, step by step: while another draft of it waits, the next step
 *    is queued TURN_SECONDS later, longer than a step is put back for, so the one that waits finds the slot.
 *  - The order of locks: the slot, then the draft's row, then the month's row of the word book (settle). The
 *    words are held before the draft's row is locked, never under it.
 *  - A text is kept and charged while its run stands, or when the only thing since is the person's «stop»:
 *    the running row then still lands in the draft, where it is shown. After anything else (started again,
 *    edited, continued, cleared) it is dropped and nothing is charged. A call that keeps nothing is recorded
 *    with its cost and counts toward the website's pause (AiGateway::failed).
 *  - No free slot, or words held elsewhere for a moment: the step is put back for some ten seconds, for
 *    WAIT_SECONDS at most.
 *  - A step no worker took for so long that the draft reads as died (AiPostDraft::isStalled) is given up, neither
 *    written nor charged: a fix over the draft may have started since.
 *  - $tries is 1: a worker killed in the middle leaves the job to be handed out once more after the
 *    connection's retry_after, which ends in failed(). What the steps before wrote stands, and a step that
 *    landed goes on to the next one from there.
 */
final class WritePostStep implements ShouldQueue
{
    use Queueable;

    /** The queue connection (config/queue.php) whose retry_after is longer than $timeout, and its queue. */
    public const string CONNECTION = 'redis-ai';

    public const string QUEUE = 'ai';

    /** How long a step may be put back before it gives up. */
    public const int WAIT_SECONDS = 1800;

    /** The least and the most seconds a step is put back for. */
    private const array PUT_BACK_SECONDS = [8, 13];

    /** How long a next step leaves the slot to another draft of the website: over the most of PUT_BACK_SECONDS, and the queue's own few seconds. */
    private const int TURN_SECONDS = 20;

    public int $tries = 1;

    /** Longer than a slot lasts (AiGateway::lockSeconds), shorter than the connection's retry_after. */
    public int $timeout = 300;

    public bool $failOnTimeout = true;

    /** @param  int  $since  when the step was first queued (a Unix time) */
    public function __construct(
        public readonly int $siteId,
        public readonly int $draftId,
        public readonly int $run,
        public readonly string $step,
        public readonly int $since,
    ) {
        $this->onConnection(self::CONNECTION);
        $this->onQueue(self::QUEUE);
        $this->afterCommit();
    }

    /** Queue the step $draft stands at, once the caller's transaction commits; no worker takes it for $delay seconds. */
    public static function send(AiPostDraft $draft, ?int $delay = null): void
    {
        self::dispatch($draft->site_id, $draft->id, $draft->run, $draft->step, CarbonImmutable::now()->getTimestamp())->delay($delay);
    }

    public function handle(Tenancy $tenancy, AiGateway $ai, AiWordQuota $quota, AiPostDrafts $drafts): void
    {
        $work = $tenancy->enter($this->siteId, fn (): array|string|null => $this->prepare($ai, $quota, $drafts));
        if ($work === null) {
            return;
        }
        if (is_string($work)) {
            $this->rest($tenancy, $work);

            return;
        }
        $paused = $ai->pausedFor(AiTask::WritePost, $this->siteId);
        if ($paused !== null && $paused > 0) {
            $this->rest($tenancy, 'paused');

            return;
        }
        $slot = $paused === null ? null : $ai->acquire(AiTask::WritePost, $this->siteId, 'draft:'.$this->draftId);
        if ($slot === null) {
            $this->putBack($tenancy);

            return;
        }
        try {
            $outcome = $this->write($tenancy, $ai, $slot, $work);
        } finally {
            $slot->release();
        }
        // after the slot went, so the next step finds it free
        match ($outcome) {
            'busy' => $this->putBack($tenancy),
            'next' => $tenancy->enter($this->siteId, fn () => $this->queueNext()),
            'gone', 'rests' => null,
            default => $this->rest($tenancy, $outcome),
        };
    }

    /** The worker died, ran out of time, or the step broke outside a call: the draft says so and can be continued. */
    public function failed(?Throwable $e = null): void
    {
        try {
            $this->rest(app(Tenancy::class), 'fault');
        } catch (Throwable $error) {
            report($error);
        }
    }

    /**
     * Everything the call needs, read and checked again; the code of what stops it; null when the draft no
     * longer waits for this job.
     *
     * @return array{user: int, units: int, limit: int, brief: PostBrief, outline: PostOutline|null, sections: array<int, WrittenSection>}|string|null
     */
    private function prepare(AiGateway $ai, AiWordQuota $quota, AiPostDrafts $drafts): array|string|null
    {
        // a right taken away stops the next step, also in a worker that lives on: the platform roles it
        // remembers are forgotten here, and the person is read anew below, with no role loaded yet
        app(PlatformAccess::class)->forgetMemo();
        $draft = AiPostDraft::query()->whereKey($this->draftId)->first();
        if ($draft === null || ! $this->isCurrent($draft)) {
            return null;
        }
        $user = User::query()->whereKey($draft->user_id)->first();
        if ($user === null) {
            return 'right';
        }
        $why = $drafts->refusal($user, $draft->entry_id, $draft->locale);
        if ($why !== null) {
            return $why;
        }
        try {
            $brief = $draft->postBrief();
            $outline = $draft->postOutline();
            $sections = $draft->writtenSections();
            $manner = $draft->answeredOutline()->voice ?? [];
        } catch (PostStorageException $e) {
            report($e);

            return 'unreadable';
        }
        $row = $this->row();
        $planned = $outline !== null && $row !== null ? ($outline->rows[$row] ?? null) : null;
        if ($this->step !== 'outline' && ($outline === null || ($row !== null && $planned === null))) {
            return 'unreadable';
        }
        $units = match (true) {
            $this->step === 'outline' => AiPostDrafts::outlineWords(),
            $planned !== null => $planned->words * AiPostDrafts::wordsPerWord(),
            default => 0,
        };
        $state = $quota->state($ai->period());
        if ($state['left'] < $units) {
            return 'quota';
        }

        // read again now: a post gone, off the website or closed to the person since the start is left out, and so are
        // the website's own manner once it is deleted. The posts go with the outline alone, the manner found in them after it.
        $learns = $this->step === 'outline';
        $samples = $learns && $brief->samples !== [] ? app(AiVoiceSamples::class)->texts($user, $brief->language, $brief->samples) : [];
        $site = $brief->siteVoice ? app(AiSiteVoice::class)->current($brief->language) : null;
        // the post's own samples come first: while they are being read, and then on every axis they settled
        $settled = array_map(static fn (VoiceManner $choice): string => $choice->axis(), $manner);
        $voice = new PostVoice(
            samples: $samples,
            manner: $learns ? [] : $manner,
            siteNotes: $site['notes'] ?? [],
            siteManner: $samples !== [] ? [] : array_values(array_filter($site['manner'] ?? [], static fn (VoiceManner $choice): bool => $learns || ! in_array($choice->axis(), $settled, true))),
        );

        return ['user' => $draft->user_id, 'units' => $units, 'limit' => $state['limit'], 'brief' => $brief->withVoice($voice), 'outline' => $outline, 'sections' => $sections];
    }

    /**
     * Hold, call, land. `next` when a step follows, `rests` when none does, `gone` when the draft no longer
     * takes the text, `busy` to be put back, else the code of the fault.
     *
     * @param  array{user: int, units: int, limit: int, brief: PostBrief, outline: PostOutline|null, sections: array<int, WrittenSection>}  $work
     */
    private function write(Tenancy $tenancy, AiGateway $ai, AiSlot $slot, array $work): string
    {
        $held = $tenancy->enter($this->siteId, fn (): string => $this->claim($ai, $slot, $work));
        if ($held !== 'held') {
            return $held;
        }
        $slot->begin();
        try {
            $answer = $this->ask($ai, $slot, $work['brief'], $work['outline'], $work['sections']);
        } catch (Throwable $e) {
            if ($e instanceof PostWriterException && in_array($e->failure, [PostWriterFailure::Off, PostWriterFailure::Refused], true)) {
                report($e);

                return $e->failure === PostWriterFailure::Off ? 'off' : 'refused';   // no call was made
            }
            report($e);
            $this->unkept($tenancy, $ai, $slot, 'failed', $e instanceof PostWriterException ? $e->failure->value : 'no_answer');

            return 'answer';
        }
        try {
            $landed = $tenancy->enter($this->siteId, fn (): string => $this->land($ai, $slot, $answer, $work['units']));
        } catch (Throwable $e) {
            // the transaction that charged was rolled back: the hold is back, and goes with the record
            report($e);
            $slot->unsettled();
            $this->unkept($tenancy, $ai, $slot, 'failed', 'not_stored');

            return 'fault';
        }
        if ($landed === 'gone' || $landed === 'expired') {
            $this->unkept($tenancy, $ai, $slot, 'skipped', $landed);
        }

        return $landed;
    }

    /**
     * Hold the step's words, then mark the draft as being written, if it still waits for this job; `fault` when it
     * waited so long that it reads as died. Whoever starts a fix over the draft compares its state behind the same lock.
     *
     * @param  array{user: int, units: int, limit: int, brief: PostBrief, outline: PostOutline|null, sections: array<int, WrittenSection>}  $work
     */
    private function claim(AiGateway $ai, AiSlot $slot, array $work): string
    {
        $reserved = $ai->reserve($slot, $work['units'], $work['limit'], $work['user']);
        if ($reserved !== AiReserve::Held) {
            // full: the words are there but held by another running part, so waiting helps
            return $reserved === AiReserve::Expiring ? 'quota' : 'busy';
        }
        $draft = $this->locked();
        if ($draft === null || ! $this->isCurrent($draft)) {
            return 'gone';
        }
        if ($draft->isStalled()) {
            return 'fault';
        }
        $draft->put([
            'status' => $this->step === 'outline' ? AiPostDraftStatus::Outlining : AiPostDraftStatus::Writing,
            'step_started_at' => CarbonImmutable::now(),
            'error_code' => null,
        ]);

        return 'held';
    }

    /**
     * @param  array<int, WrittenSection>  $sections
     *
     * @throws PostWriterException
     */
    private function ask(AiGateway $ai, AiSlot $slot, PostBrief $brief, ?PostOutline $outline, array $sections): WrittenOutline|WrittenSection|WrittenFinish
    {
        if ($outline === null || $this->step === 'outline') {
            return $ai->writeOutline($brief, $slot);
        }
        $limits = PostBriefLimits::configured();
        $row = $this->row();
        if ($row === null) {
            return $ai->finishPost($brief, $outline, PostDigest::of($outline, $sections, $limits->digest), $slot);
        }

        return $ai->writeSection(
            $brief, $outline, $row, PostSteps::previous($sections, $row, $limits), $slot,
            PostSteps::digest($outline, $sections, $row, $limits),
            $this->isRewrite() && isset($sections[$row]) ? mb_substr($sections[$row]->text(), 0, $limits->digest) : '',
        );
    }

    /** Charge and store the text in the caller's transaction, both or neither: `next`, `rests`, `gone` or `expired`. */
    private function land(AiGateway $ai, AiSlot $slot, WrittenOutline|WrittenSection|WrittenFinish $answer, int $held): string
    {
        $draft = $this->locked();
        if ($draft === null || ! $this->takes($draft)) {
            return 'gone';
        }
        $words = match (true) {
            $answer instanceof WrittenOutline => $held,
            $answer instanceof WrittenSection => min($held, AiWordQuota::words([$answer->text()]) * AiPostDrafts::wordsPerWord()),
            $answer instanceof WrittenFinish => 0,
        };
        if ($ai->settle($slot, 'ok', $words) === null) {
            return 'expired';
        }
        $stopped = $draft->status === AiPostDraftStatus::Stopped;
        $draft->forceFill(match (true) {
            $answer instanceof WrittenOutline => [
                'outline_written' => ['outline' => $answer->outline->toStorage(), 'to_read' => array_map(static fn (PostFigure $figure): array => $figure->toStorage(), $answer->toRead), ...($answer->voice === [] ? [] : ['voice' => array_column($answer->voice, 'value')])],
                'outline' => $answer->outline->toStorage(),
            ],
            $answer instanceof WrittenSection => ['sections' => array_replace($draft->sections, [(int) $this->row() => $answer->toStorage()])],
            $answer instanceof WrittenFinish => ['finish' => $answer->toStorage()],
        });
        $next = $draft->nextStep();
        $goesOn = $next !== null && ! $stopped && ! $this->isRewrite() && ! $answer instanceof WrittenOutline;
        $draft->put([
            'words_charged' => $draft->words_charged + $words,
            'step' => $next ?? $draft->step,
            'step_started_at' => $goesOn ? CarbonImmutable::now() : null,
            'error_code' => null,
            'status' => match (true) {
                $next === null => AiPostDraftStatus::Done,
                $answer instanceof WrittenOutline => AiPostDraftStatus::Outlined,
                $goesOn => AiPostDraftStatus::Queued,
                default => AiPostDraftStatus::Stopped,
            },
        ]);

        return $goesOn ? 'next' : 'rests';
    }

    /** Queue the step after this one once it stands in the draft, unless the person did something since. */
    private function queueNext(): void
    {
        $draft = AiPostDraft::query()->whereKey($this->draftId)->first();
        if ($draft !== null && $draft->run === $this->run && $draft->step !== $this->step && $draft->status === AiPostDraftStatus::Queued) {
            self::send($draft, $this->othersWait() ? self::TURN_SECONDS : null);
        }
    }

    /** Whether another draft of the website waits for its turn; one whose step died does not. */
    private function othersWait(): bool
    {
        return AiPostDraft::query()->whereKeyNot($this->draftId)
            ->whereIn('status', [AiPostDraftStatus::OutlineQueued, AiPostDraftStatus::Queued])
            ->get(['id', 'status', 'step_started_at'])
            ->contains(static fn (AiPostDraft $other): bool => ! $other->isStalled());
    }

    /** Record a call whose text is not kept: its cost, nothing charged, one more toward the pause. */
    private function unkept(Tenancy $tenancy, AiGateway $ai, AiSlot $slot, string $status, string $code): void
    {
        $ai->failed(AiTask::WritePost, $this->siteId);
        try {
            $tenancy->enter($this->siteId, fn (): ?int => $ai->settle($slot, $status, 0, $code));
        } catch (Throwable $e) {
            $slot->unsettled();
            report($e);
        }
    }

    /**
     * No step runs any more, for the reason $code; what is written stays. A whole post (a row written anew failed) is done.
     * After a fault this step's text may stand all the same, with the next step not queued: it is queued here.
     * One queued twice runs once (isCurrent(), and one step per draft at a time).
     */
    private function rest(Tenancy $tenancy, string $code): void
    {
        $tenancy->enter($this->siteId, function () use ($code): void {
            if ($code === 'fault') {
                $this->queueNext();
            }
            $draft = $this->locked();
            if ($draft === null || ! $this->takes($draft)) {
                return;
            }
            $stopped = $draft->status === AiPostDraftStatus::Stopped;
            try {
                $next = $draft->nextStep();
            } catch (PostStorageException) {
                $next = $draft->step;
            }
            $draft->put([
                'status' => match (true) {
                    $next === null => AiPostDraftStatus::Done,
                    $stopped || $code === 'quota' => AiPostDraftStatus::Stopped,
                    default => AiPostDraftStatus::Failed,
                },
                'step' => $next ?? $draft->step,
                'step_started_at' => null,
                'error_code' => $stopped ? null : $code,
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
        self::dispatch($this->siteId, $this->draftId, $this->run, $this->step, $this->since)->delay(random_int(...self::PUT_BACK_SECONDS));
    }

    private function locked(): ?AiPostDraft
    {
        return AiPostDraft::query()->whereKey($this->draftId)->lockForUpdate()->first();
    }

    /** Whether the draft waits for exactly this job. */
    private function isCurrent(AiPostDraft $draft): bool
    {
        return $draft->run === $this->run && $draft->step === $this->step && $draft->status->isActive();
    }

    /** Whether the draft still takes this step's text: it waits for it, or the person only pressed «stop» since. */
    private function takes(AiPostDraft $draft): bool
    {
        return $this->isCurrent($draft)
            || ($draft->run === $this->run + 1 && $draft->step === $this->step && $draft->status === AiPostDraftStatus::Stopped && $draft->error_code === null);
    }

    /** The row (from 0) this step writes; null for the outline and the titles. */
    private function row(): ?int
    {
        $at = strpos($this->step, ':');

        return $at === false ? null : (int) substr($this->step, $at + 1);
    }

    private function isRewrite(): bool
    {
        return str_starts_with($this->step, 'again:');
    }
}
