<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Jobs\EditTextStep;
use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Models\AiTextRun;
use App\Modules\Cms\Support\EntryPassages;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\Checks\Passage;
use App\Modules\Shared\Ai\Editing\CheckRequest;
use App\Modules\Shared\Ai\Editing\EditInstruction;
use App\Modules\Shared\Ai\Editing\EditLimits;
use App\Modules\Shared\Ai\Editing\EditRequestFault;
use App\Modules\Shared\Ai\Editing\EditText;
use App\Modules\Shared\Ai\Writing\PostStorageException;
use App\Modules\Tenancy\Context\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * The one door to what AI does in the background to a text that is there already: a run of jobs over a post, a
 * page or a draft of the panel (start), or the one question of its quality check (check); stopping it, running a
 * job again, keeping a new text or giving the old one back, and taking the kept ones for the form. The calls
 * themselves are Admin\Jobs\EditTextStep, one part each. Nothing here writes to an entry or a draft: what settle()
 * answers for a draft is stored by its caller.
 *
 *  - Price: price() before, `most` in the state. Each part holds its most words before its call and is charged,
 *    in the transaction that stores its texts, for the words of exactly those texts. A text left unchanged, one
 *    that could not be used and a part that failed cost nothing. The new text can be read from then on, so giving
 *    the old one back returns no words, and keep() and take() never charge.
 *  - Whose: a person's own runs only, found by ulid with their id beside it; another person's or another
 *    website's is answered as one that is not there. Starting, going on, every part and taking ask refusal():
 *    AI is on, the website is open, its plan has the feature, the person may edit that entry, and the entry takes
 *    a text now. Reading, stopping, keeping and giving back ask only that the person may still edit it.
 *  - Of a draft of the panel: a run is over the text it was started from. A draft started over is another text (it
 *    has another ulid), and the run of the one before answers `changed`: nothing goes on, is charged or is taken,
 *    and its view says so without its texts. The draft is kept as long as its run (AiPostDraft::keepOn).
 *  - One run of a kind is under way per person and website. One text keeps its newest run of a kind.
 *  - Every change is one transaction under two locks, in the order of AiPostDrafts: one per person and website,
 *    then the run's row (before it the draft's, of a run over one). It names the run the person was looking at; when that went on, nothing is done.
 *  - Answers are codes, never sentences: those of AiEntryRights, and CODES. A View holds raw strings of the
 *    customer and of the AI: whoever prints them escapes them. It holds no number of the database.
 *
 * Runs in the current site's tenant context. Holds no state.
 *
 * @phpstan-import-type Job from AiTextRun
 * @phpstan-import-type Change from AiTextRun
 *
 * @phpstan-type JobView array{key: string, state: string, error: string, most: int, rest: int, charged: int, coming: bool, too_long: list<string>}
 * @phpstan-type ChangeView array{key: string, job: string, added: bool, heading: bool, was: string, now: string, words: int, to_read: list<string>, lost: list<string>, kept: bool}
 * @phpstan-type View array{ulid: string, run: int, kind: string, status: string, error: string, most: int, words_charged: int, jobs: list<JobView>, changes: list<ChangeView>, verdict: array<string, mixed>|null, expires_at: string}
 * @phpstan-type Result array{ok: bool, code: string, job: string|null, run: View|null}
 * @phpstan-type Taken array{ok: bool, code: string, source: AiTextSource, put: list<string>, there: list<string>, left: list<array{key: string, why: string}>}
 */
final readonly class AiTextRuns
{
    /**
     * The codes beside those of AiEntryRights. Of a refusal: one (another run is under way), quota, repeats (asked
     * as often as a day allows; a job is named), site_repeats (the website used up its free calls of that kind for the day),
     * nothing (a job, named, has nothing to do), too_long (what a job, named, is for is longer than one call takes),
     * twice (a job is named twice), refused (the text cannot be stored or asked about), changed (the run went on,
     * there is none, or its draft was started over).
     * Of a run that rests: quota, paused, busy (no turn in time), fault, expired, unreadable, repeats, site_repeats,
     * off, changed (its draft was started over). Of a failed job: answer (no usable answer), refused.
     */
    public const array CODES = ['one', 'quota', 'repeats', 'site_repeats', 'nothing', 'too_long', 'twice', 'refused', 'changed', 'paused', 'busy', 'fault', 'expired', 'unreadable', 'answer'];

    /** The entry types whose text may be edited. */
    private const array TYPES = ['post', 'page'];

    /** Questions about one text a day: the first and three more. */
    private const int CHECKS_A_DAY = 4;

    /** How often a day a job may go over the whole of one text and find nothing: free to the customer, not to the platform. */
    private const int EMPTY_A_DAY = 3;

    /** What one such go counts; a part of it counts its share, so that a long text and a short one use up the same. */
    private const int GO = 1000;

    /** How many calls of a kind a website has a day that charge it nothing, over all its texts and people: questions, or parts that found nothing. */
    private const int FREE_A_DAY = 100;

    /** What is stored of a run, less the text it was started from: that one is read by its steps alone. */
    private const array SHOWN = ['id', 'ulid', 'site_id', 'user_id', 'entry_id', 'draft_id', 'draft_ulid', 'locale', 'kind', 'status', 'run', 'step', 'step_started_at', 'error_code', 'words_charged', 'jobs', 'results', 'expires_at'];

    public function __construct(private AiEntryRights $rights, private AiWordQuota $quota, private EntryPassages $passages) {}

    /** Why $user may not have AI work on the text now, as a code; null when they may. */
    public function refusal(User $user, AiTextSubject $subject, AiTask $task = AiTask::Rewrite): ?string
    {
        return $this->on($user, $subject, fn (?int $entryId, array $types): ?string => $this->rights->refusal($task, $user, $entryId, $subject->locale, $types));
    }

    /**
     * The most each job costs in AI words, by its key; 0 for one that cannot start, with why (`nothing`,
     * `too_long`). `too_long`: the places of the passages a job leaves out, by its key. No query.
     *
     * @param  list<AiTextJob>  $jobs
     * @return array{most: int, jobs: array<string, int>, why: array<string, string>, too_long: array<string, list<string>>}
     */
    public function price(AiTextSource $source, array $jobs, string $locale): array
    {
        $passages = $source->passages($this->passages);
        $most = $why = $tooLong = [];
        foreach (AiTextPlan::of($jobs, $passages, $source->shape, $locale, EditLimits::configured(AiTask::Rewrite)) as $i => $plan) {
            $key = $jobs[$i]->key();
            $most[$key] = array_sum(array_column($plan['parts'], 'held'));
            $why[$key] = $plan['why'];
            $tooLong[$key] = self::placesOf($passages, $plan['too_long']);
        }

        return ['most' => array_sum($most), 'jobs' => $most, 'why' => array_filter($why, static fn (string $code): bool => $code !== ''), 'too_long' => array_filter($tooLong, static fn (array $places): bool => $places !== [])];
    }

    /**
     * Start the jobs on the text as the form holds it now. The run takes the place of the text's run before it:
     * $saw is the state() the person has before them (null: they saw none), so texts paid for are never cleared
     * unseen. $draftWas: the AiPostDrafts::stateOf() the draft $source was read at; one that moved on
     * since answers `changed`, a row that landed after its stop too, which leaves the run as it is.
     *
     * @param  list<AiTextJob>  $jobs
     * @param  mixed  $saw  as the browser sends it
     * @param  array{ulid: string, run: int, status: string, words_charged: int}|null  $draftWas
     * @return Result
     */
    public function start(User $user, AiTextSubject $subject, AiTextSource $source, array $jobs, mixed $saw = null, ?array $draftWas = null): array
    {
        $why = $this->refusal($user, $subject);
        if ($why !== null) {
            return self::refuse($why);
        }
        $passages = $source->passages($this->passages);
        $stored = [];
        foreach (AiTextPlan::of($jobs, $passages, $source->shape, $subject->locale, EditLimits::configured(AiTask::Rewrite)) as $i => $plan) {
            $key = $jobs[$i]->key();
            if ($plan['parts'] === [] || in_array($key, array_column($stored, 'key'), true)) {
                return self::refuse($plan['parts'] === [] ? $plan['why'] : 'twice', job: $key);
            }
            $stored[] = ['key' => $key, 'ask' => $jobs[$i]->toStorage(), 'parts' => array_map(self::waiting(...), $plan['parts']), 'too_long' => self::placesOf($passages, $plan['too_long'])];
        }

        return $stored === [] ? self::refuse('nothing') : $this->begin($user, $subject, AiTextRun::EDIT, $source, $stored, $saw, $draftWas);
    }

    /**
     * Ask which of $questions the text leaves open, which passages stray from them, and whether its call to
     * action is a real one. Free. A text asked about already is not asked about again: its answer stands.
     *
     * @param  list<string>  $questions
     * @param  string  $material  what the customer says of the business
     * @param  mixed  $saw  as in start()
     * @return Result
     */
    public function check(User $user, AiTextSubject $subject, AiTextSource $source, array $questions, string $material = '', mixed $saw = null): array
    {
        $why = $this->refusal($user, $subject, AiTask::Check);
        if ($why !== null) {
            return self::refuse($why);
        }
        $ask = ['questions' => $questions, 'material' => $material];
        $why = self::checkFault($source->passages($this->passages), $ask, $subject->locale);
        if ($why !== null) {
            return self::refuse($why);
        }
        $part = self::waiting(['read' => [], 'change' => [], 'words' => 0, 'held' => 0]);

        return $this->begin($user, $subject, AiTextRun::CHECK, $source, [['key' => AiTextRun::CHECK, 'ask' => $ask, 'parts' => [$part], 'too_long' => []]], $saw);
    }

    /**
     * The person's run over the text, as the screen shows it (a job's `rest`: the most it costs to run it again): one read of the run beside the rights. Null: there
     * is none, or the text is no longer theirs to edit. One over a draft started over since says `changed`.
     *
     * @return View|null
     */
    public function open(User $user, AiTextSubject $subject, string $kind = AiTextRun::EDIT): ?array
    {
        $why = $this->editRefusal($user, $subject);
        $run = $why === null || $why === 'changed' ? $this->find($user, $subject, $kind) : null;

        return $run === null ? null : $this->view($run, gone: $why !== null || $run->draft_ulid !== $subject->draftUlid);
    }

    /**
     * Stop. A part that waits is never asked and costs nothing; the one being asked at that moment still comes in
     * and is charged, unless something else is done with the run first. Its start stays stored, so that the view
     * can say of which job a part may still come in (`coming`).
     *
     * @return Result
     */
    public function stop(User $user, string $ulid, int $run): array
    {
        return $this->change($user, $ulid, $run, function (AiTextRun $row): array {
            if ($row->status->isActive()) {
                $row->leaveTheRest();
                $asked = $row->status === AiTextStatus::Running ? $row->step_started_at : null;
                $row->put(['run' => $row->run + 1, 'status' => AiTextStatus::Stopped, 'step_started_at' => $asked, 'error_code' => null]);
            }

            return $this->ok($row);
        });
    }

    /**
     * Run what failed or was left again: of the job $key, or of every job. What came in stands, a part that found
     * nothing too, so the day's limit of those is not asked here; that of the questions is. No draft is edited while
     * it is being written (`one`).
     *
     * @return Result
     */
    public function again(User $user, string $ulid, int $run, ?string $key = null): array
    {
        return $this->change($user, $ulid, $run, function (AiTextRun $row) use ($user, $key): array {
            $why = $this->refusal($user, $row->subject(), $row->task()) ?? ($row->isBusy() || $this->anotherRuns($user, $row->kind, $row) || self::isOverWriting($row) ? 'one' : null) ?? ($row->kind === AiTextRun::CHECK ? $this->tooOften($row->subject(), $row->kind) : null);
            if ($why !== null) {
                return self::refuse($why, $this->view($row));
            }
            $row->leaveTheRest();
            $most = 0;
            $jobs = $row->jobs;
            foreach ($jobs as $i => $job) {
                foreach ($job['parts'] as $n => $part) {
                    if (($key === null || $job['key'] === $key) && $part['state'] !== AiTextRun::DONE) {
                        $jobs[$i]['parts'][$n] = [...$part, 'state' => AiTextRun::WAITS, 'error' => null];
                        $most += $part['held'];
                    }
                }
            }
            $row->jobs = $jobs;
            $next = $row->nextStep();
            if ($next === null || $this->quota->state()['left'] < $most) {
                return self::refuse($next === null ? 'nothing' : 'quota', $this->view($row->refresh()));
            }
            $row->put(['run' => $row->run + 1, 'step' => $next, 'status' => AiTextStatus::Queued, 'step_started_at' => CarbonImmutable::now(), 'error_code' => null]);
            EditTextStep::send($row);

            return $this->ok($row);
        });
    }

    /**
     * Keep the new text, or give the old one back: $what is the key of one change, or of a job for all of its
     * changes. No word is charged or returned; the same press twice changes nothing.
     *
     * @return Result
     */
    public function keep(User $user, string $ulid, int $run, string $what, bool $kept): array
    {
        return $this->change($user, $ulid, $run, function (AiTextRun $row) use ($what, $kept): array {
            $results = $row->results;
            $found = false;
            foreach ($row->kind === AiTextRun::EDIT ? $results : [] as $i => $change) {
                if ((string) $i === $what || $change['job'] === $what) {
                    $results[$i]['kept'] = $kept;
                    $found = true;
                }
            }
            if (! $found) {
                return self::refuse('nothing', $this->view($row));
            }
            $row->put(['results' => $results]);

            return $this->ok($row);
        });
    }

    /**
     * $form, the text as the form holds it now, with every kept text of the run put in: `put`, what went in;
     * `there`, what it holds already, so taking twice changes nothing (a text given back after it was taken is
     * named here: the form still has it, and only the person takes it out); `left`, what was not touched and why
     * (`changed`: its passage was changed since, else a PassageRefusal). How a passage is found: AiTextPlacing.
     * Nothing is stored, and the run stays, so a form closed without saving loses no text.
     *
     * @return Taken
     */
    public function take(User $user, string $ulid, int $run, AiTextSource $form): array
    {
        $no = static fn (string $code): array => ['ok' => false, 'code' => $code, 'source' => $form, 'put' => [], 'there' => [], 'left' => []];
        $row = $this->own($user, $ulid)->where('kind', AiTextRun::EDIT)->first([...self::SHOWN, 'source']);
        if ($row?->run !== $run) {
            return $no('changed');
        }
        $why = $this->refusal($user, $row->subject()) ?? ($row->isBusy() ? 'one' : null);
        if ($why !== null) {
            return $no($why);
        }
        try {
            $source = AiTextSource::fromStorage($row->source);
        } catch (PostStorageException $e) {
            report($e);

            return $no('unreadable');
        }

        return ['ok' => true, 'code' => '', ...AiTextPlacing::of($this->passages, $source, $form)->put($row->results)];
    }

    /**
     * What the person has over the draft, which the caller has found theirs to edit: the run of each kind as the
     * screen shows it (view) and as it is stored, by kind. One read. One over a draft started over since says
     * `changed` and names no text of that one.
     *
     * @return array<string, array{view: View, row: AiTextRun, gone: bool}>
     */
    public function overDraft(User $user, AiPostDraft $draft): array
    {
        $runs = [];
        foreach (AiTextRun::query()->where('user_id', $user->id)->whereNull('entry_id')->where('draft_id', $draft->id)->where('locale', $draft->locale)->get() as $row) {
            $gone = $row->draft_ulid !== $draft->ulid;
            $runs[$row->kind] = ['view' => $this->view($row, $gone), 'row' => $row, 'gone' => $gone];
        }

        return $runs;
    }

    /**
     * The draft's text $now with the kept texts of its run put in that never went in before, or those of the job $job
     * alone, once more too; with $kept false, those of $job taken back where they still stand. A text that went in is
     * marked so: the draft may be written anew above or below it, and only the person asks for it again. A job named
     * is marked kept or given back, whatever becomes of each text. `put`,
     * the keys of the changes made; `there`, those the text holds already; `left`, those not touched because their
     * passage was changed since, or for another reason (as take()), and with $kept false only such as had gone in. The
     * rows are the caller's to store, in the same transaction and under the draft's own lock: the run's row is locked
     * here, behind it.
     *
     * @param  mixed  $saw  the state() of the run the person looks at
     * @return array{ok: bool, code: string, source: AiTextSource, put: list<string>, there: list<string>, left: list<array{key: string, why: string}>}
     */
    public function settle(User $user, AiPostDraft $draft, AiTextSource $now, mixed $saw, ?string $job = null, bool $kept = true): array
    {
        $no = static fn (string $code): array => ['ok' => false, 'code' => $code, 'source' => $now, 'put' => [], 'there' => [], 'left' => []];
        if (! AiPostDraft::keepOn($draft->id, $draft->ulid)) {
            return $no('changed');
        }
        $row = AiTextRun::query()->where('user_id', $user->id)->where('draft_id', $draft->id)->where('draft_ulid', $draft->ulid)
            ->where('locale', $draft->locale)->where('kind', AiTextRun::EDIT)->lockForUpdate()->first();
        if ($row === null || ! AiPostDrafts::isAt($saw, $this->view($row))) {
            return $no('changed');
        }
        if ($row->isBusy()) {
            return $no('one');
        }
        $results = array_map(static fn (array $change): array => $change['job'] === $job ? [...$change, 'kept' => $kept] : $change, $row->results);
        if ($job === null ? ! $kept : ! in_array($job, array_column($results, 'job'), true)) {
            return $no('nothing');
        }
        try {
            $source = AiTextSource::fromStorage($row->source);
        } catch (PostStorageException $e) {
            report($e);

            return $no('unreadable');
        }
        $placing = AiTextPlacing::of($this->passages, $source, $now);
        $done = $kept ? $placing->put(AiTextPlacing::asked($results, $job)) : $placing->giveBack($source, $results, (string) $job);
        if (isset($done['put'])) {
            foreach ([...$done['put'], ...$done['there']] as $key) {
                $results[(int) $key]['applied'] = true;
            }
        }
        if ($results !== $row->results) {
            $row->put(['results' => $results]);
        }
        if (isset($done['put'])) {
            return ['ok' => true, 'code' => '', ...$done];
        }

        // a text that never went in was let go: its passage did not change after the edit
        $left = array_values(array_filter($done['left'], static fn (string $key): bool => $results[(int) $key]['applied'] ?? false));

        return ['ok' => true, 'code' => '', 'source' => $done['source'], 'put' => $done['back'], 'there' => [], 'left' => array_map(static fn (string $key): array => ['key' => $key, 'why' => 'changed'], $left)];
    }

    /**
     * What tells one state of a run from the next; it may go through the browser and come back as $saw.
     *
     * @param  array{ulid: string, run: int, status: string, words_charged: int, ...}  $view
     * @return array{ulid: string, run: int, status: string, words_charged: int}
     */
    public static function state(array $view): array
    {
        return AiPostDrafts::state($view);
    }

    /**
     * Whether a day's free calls are used up, as a code: `site_repeats` for those of the website, `repeats` for those
     * about the text, `busy` when the count cannot be read. Of a job: its parts that came back with nothing make up
     * EMPTY_A_DAY whole goes, whatever the size of each.
     */
    public function tooOften(AiTextSubject $subject, string $kind, string $job = ''): ?string
    {
        try {
            if (RateLimiter::tooManyAttempts(self::websiteCounter($kind), self::FREE_A_DAY)) {
                return 'site_repeats';
            }

            return RateLimiter::tooManyAttempts(self::counter($subject, $kind, $job), $kind === AiTextRun::CHECK ? self::CHECKS_A_DAY : self::EMPTY_A_DAY * self::GO) ? 'repeats' : null;
        } catch (Throwable $e) {
            report($e);

            return 'busy';
        }
    }

    /** One more free call today, about the text and of the website: a question, or one of the $parts parts of the job $job that came back with nothing. */
    public function countFree(AiTextSubject $subject, string $kind, string $job = '', int $parts = 1): void
    {
        try {
            RateLimiter::increment(self::websiteCounter($kind), 86400);
            RateLimiter::increment(self::counter($subject, $kind, $job), 86400, $kind === AiTextRun::CHECK ? 1 : (int) ceil(self::GO / max(1, $parts)));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  list<Passage>  $passages
     * @param  array<string, mixed>  $ask
     */
    public static function checkRequest(array $passages, array $ask, string $locale): CheckRequest
    {
        $sent = [];
        foreach ($passages as $i => $passage) {
            if (EditText::hasWords($passage->text)) {
                $sent[] = AiTextPlan::sent($i + 1, $passage);
            }
        }
        $job = AiTextJob::fromStorage([...$ask, 'instruction' => EditInstruction::AnswerReader->value]);

        return new CheckRequest($sent, $job->questions ?? [], $locale, $job->material ?? '');
    }

    /**
     * Why the question cannot be asked of the text: `too_long` for one call, `refused` for any other fault; null when
     * it can.
     *
     * @param  list<Passage>  $passages
     * @param  array<string, mixed>  $ask
     */
    public static function checkFault(array $passages, array $ask, string $locale): ?string
    {
        $limits = EditLimits::configured(AiTask::Check);
        $request = self::checkRequest($passages, $ask, $locale);
        $fault = $request->fault($limits);

        return match (true) {
            $fault === null => null,
            $fault === EditRequestFault::TooLong, $fault === EditRequestFault::Passages && count($request->passages) > $limits->passages => 'too_long',
            default => 'refused',
        };
    }

    /**
     * @param  list<Job>  $jobs
     * @param  array{ulid: string, run: int, status: string, words_charged: int}|null  $draftWas
     * @return Result
     */
    private function begin(User $user, AiTextSubject $subject, string $kind, AiTextSource $source, array $jobs, mixed $saw, ?array $draftWas = null): array
    {
        $text = $source->toStorage();
        if (! AiPostDrafts::storable([$text, $jobs])) {
            return self::refuse('refused');
        }

        return $this->alone($user, function () use ($user, $subject, $kind, $text, $jobs, $saw, $draftWas): array {
            // keepsDraft() locks the draft: its state is read behind that lock
            $isKept = self::keepsDraft($subject);
            $draft = $isKept && $draftWas !== null ? AiPostDraft::query()->whereKey($subject->draftId)->first(['id', 'ulid', 'run', 'status', 'words_charged']) : null;
            if (! $isKept || ($draftWas !== null && ! AiPostDrafts::isAt($draftWas, $draft === null ? null : AiPostDrafts::stateOf($draft)))) {
                return self::refuse('changed');
            }
            $row = $this->find($user, $subject, $kind, lock: true);
            $gone = $row !== null && $row->draft_ulid !== $subject->draftUlid;
            $view = $row === null ? null : $this->view($row, $gone);
            if ($row?->isBusy() === true || $this->anotherRuns($user, $kind, $row)) {
                return self::refuse('one', $view);
            }
            if (! AiPostDrafts::isAt($saw, $view)) {
                return self::refuse('changed', $view);
            }
            // compared as stored: JSONB keeps no order of keys
            if ($row !== null && ! $gone && $kind === AiTextRun::CHECK && $row->status === AiTextStatus::Done && $row->source == $text && $row->jobs[0]['ask'] == $jobs[0]['ask']) {
                return $this->ok($row);
            }
            foreach ($jobs as $job) {
                $why = $this->tooOften($subject, $kind, $kind === AiTextRun::EDIT ? $job['key'] : '');
                if ($why !== null) {
                    return self::refuse($why, $view, $job['key']);
                }
            }
            $short = $this->quota->state()['left'] < array_sum(array_map(static fn (array $job): int => array_sum(array_column($job['parts'], 'held')), $jobs));
            if ($short) {
                return self::refuse('quota', $view);
            }
            $next = ($row->run ?? 0) + 1;
            $row ??= new AiTextRun(['site_id' => app(CurrentSite::class)->id(), 'user_id' => $user->id, 'entry_id' => $subject->entryId, 'draft_id' => $subject->draftId, 'locale' => $subject->locale, 'kind' => $kind]);
            $row->put([
                'ulid' => Str::ulid()->toString(), 'draft_ulid' => $subject->draftUlid, 'status' => AiTextStatus::Queued, 'run' => $next, 'step' => 0, 'step_started_at' => CarbonImmutable::now(),
                'error_code' => null, 'words_charged' => 0, 'source' => $text, 'jobs' => $jobs, 'results' => [],
            ]);
            EditTextStep::send($row);

            return $this->ok($row);
        });
    }

    /**
     * $do with the person's own run $ulid, its row locked, while it is still at $run and the text still theirs to edit.
     *
     * @param  callable(AiTextRun): Result  $do
     * @return Result
     */
    private function change(User $user, string $ulid, int $run, callable $do): array
    {
        return $this->alone($user, function () use ($user, $ulid, $run, $do): array {
            $subject = $this->own($user, $ulid)->first(['id', 'entry_id', 'draft_id', 'draft_ulid', 'locale'])?->subject();
            if ($subject === null) {
                return self::refuse('changed');
            }
            $why = $this->editRefusal($user, $subject) ?? (self::keepsDraft($subject) ? null : 'changed');
            if ($why !== null) {
                return self::refuse($why);
            }
            $row = $this->own($user, $ulid)->lockForUpdate()->first();

            return $row?->run === $run ? $do($row) : self::refuse('changed', $row === null ? null : $this->view($row));
        });
    }

    /**
     * $do in one transaction, one at a time per person and website: two tabs never start two runs at once.
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    private function alone(User $user, callable $do): mixed
    {
        return DB::transaction(static function () use ($user, $do): mixed {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['ai-text-runs:'.app(CurrentSite::class)->id().':'.$user->id]);

            return $do();
        });
    }

    /** Whether the text is one that may still have a run: any entry's, or a draft not started over, kept as long as its run and locked before the run's row. */
    private static function keepsDraft(AiTextSubject $subject): bool
    {
        return $subject->draftId === null || AiPostDraft::keepOn($subject->draftId, (string) $subject->draftUlid);
    }

    /** @return Builder<AiTextRun> */
    private function own(User $user, string $ulid): Builder
    {
        return AiTextRun::query()->where('ulid', Str::isUlid($ulid) ? $ulid : '')->where('user_id', $user->id);
    }

    private function find(User $user, AiTextSubject $subject, string $kind, bool $lock = false): ?AiTextRun
    {
        $query = AiTextRun::query()->where('user_id', $user->id)->where('entry_id', $subject->entryId)->where('draft_id', $subject->draftId)
            ->where('locale', $subject->locale)->where('kind', $kind);

        return $lock ? $query->lockForUpdate()->first() : $query->first(self::SHOWN);
    }

    /** Whether another run of the person of this kind is under way on this website. */
    private function anotherRuns(User $user, string $kind, ?AiTextRun $row): bool
    {
        return AiTextRun::query()->where('user_id', $user->id)->where('kind', $kind)->whereIn('status', [AiTextStatus::Queued, AiTextStatus::Running])
            ->when($row !== null, static fn ($query) => $query->whereKeyNot($row?->id))
            ->get(['id', 'kind', 'status', 'step_started_at'])
            ->contains(static fn (AiTextRun $other): bool => $other->isBusy());
    }

    /** Whether the run edits a draft that is being written, or whose stopped row may still come in: the draft is locked by then (keepsDraft). */
    private static function isOverWriting(AiTextRun $row): bool
    {
        $draft = $row->kind === AiTextRun::EDIT && $row->draft_id !== null ? AiPostDraft::query()->whereKey($row->draft_id)->first(['id', 'status', 'step_started_at']) : null;

        return $draft !== null && ($draft->isBusy() || $draft->isLanding());
    }

    /** Whether the person may still see and settle what was made of the text: its own rights only. */
    private function editRefusal(User $user, AiTextSubject $subject): ?string
    {
        return $this->on($user, $subject, fn (?int $entryId, array $types): ?string => $this->rights->editRefusal($user, $entryId, $types));
    }

    /**
     * $ask about the entry the text belongs to: of a draft, the post it is for, which may not be saved yet;
     * `changed` when that is a yes and the draft was started over.
     *
     * @param  callable(int|null, list<string>): ?string  $ask
     */
    private function on(User $user, AiTextSubject $subject, callable $ask): ?string
    {
        if ($subject->draftId === null) {
            return $ask($subject->entryId, self::TYPES);
        }
        $draft = AiPostDraft::query()->whereKey($subject->draftId)->where('user_id', $user->id)->where('locale', $subject->locale)->first(['id', 'ulid', 'entry_id']);

        return $draft === null ? 'right' : $ask($draft->entry_id, ['post']) ?? ($draft->ulid === $subject->draftUlid ? null : 'changed');
    }

    /**
     * @param  bool  $gone  the draft it was over was started over: it says so, without the texts of that one
     * @return View
     */
    private function view(AiTextRun $row, bool $gone = false): array
    {
        $dead = $gone || $row->isStalled();
        $isEdit = $row->kind === AiTextRun::EDIT;
        $results = $row->results;
        $coming = ! $gone && $row->isLanding() ? ($row->at($row->step)[0] ?? null) : null;
        $jobs = [];
        foreach ($row->jobs as $i => $job) {
            $states = array_column($job['parts'], 'state');
            $errors = array_values(array_filter(array_column($job['parts'], 'error')));
            $has = array_any($isEdit ? $results : [], static fn (array $change): bool => $change['job'] === $job['key']);
            $jobs[] = [
                'key' => $job['key'],
                // what the job is as a whole: what is still to come first, then what went wrong
                'state' => match (true) {
                    in_array(AiTextRun::WAITS, $states, true) => $dead ? AiTextRun::LEFT : AiTextRun::WAITS,
                    in_array(AiTextRun::LEFT, $states, true) => AiTextRun::LEFT,
                    in_array(AiTextRun::FAILED, $states, true) => AiTextRun::FAILED,
                    $isEdit && ! $has => 'nothing',
                    default => AiTextRun::DONE,
                },
                'error' => $errors[0] ?? '',
                'most' => array_sum(array_column($job['parts'], 'held')),
                'rest' => array_sum(array_column(array_filter($job['parts'], static fn (array $part): bool => $part['state'] !== AiTextRun::DONE), 'held')),
                'charged' => array_sum(array_column($job['parts'], 'charged')),
                'coming' => $i === $coming,
                'too_long' => $job['too_long'],
            ];
        }
        $changes = [];
        foreach ($isEdit && ! $gone ? $results : [] as $key => $change) {
            $changes[] = [
                'key' => (string) $key, 'job' => $change['job'], 'added' => $change['action'] !== 'replace', 'heading' => $change['heading'],
                'was' => $change['was'], 'now' => $change['now'], 'words' => $change['words'], 'to_read' => $change['to_read'], 'lost' => $change['lost'], 'kept' => $change['kept'],
            ];
        }

        return [
            'ulid' => $row->ulid, 'run' => $row->run, 'kind' => $row->kind,
            'status' => ($dead ? AiTextStatus::Failed : $row->status)->value, 'error' => $gone ? 'changed' : ($dead ? 'fault' : (string) $row->error_code),
            'most' => array_sum(array_column($jobs, 'most')), 'words_charged' => $row->words_charged,
            'jobs' => $jobs, 'changes' => $changes, 'verdict' => $isEdit || $gone ? null : ($results[0] ?? null), 'expires_at' => $row->expires_at->toIso8601String(),
        ];
    }

    /**
     * @param  list<Passage>  $passages
     * @param  list<int>  $numbers
     * @return list<string>
     */
    private static function placesOf(array $passages, array $numbers): array
    {
        return array_map(static fn (int $number): string => $passages[$number - 1]->place, $numbers);
    }

    /**
     * @param  array{read: list<int>, change: list<int>, words: int, held: int}  $part
     * @return array{read: list<int>, change: list<int>, words: int, held: int, state: string, error: string|null, charged: int}
     */
    private static function waiting(array $part): array
    {
        return [...$part, 'state' => AiTextRun::WAITS, 'error' => null, 'charged' => 0];
    }

    private static function counter(AiTextSubject $subject, string $kind, string $job): string
    {
        return "ai-text-{$kind}-free:".app(CurrentSite::class)->id().':'.$subject->key().($job === '' ? '' : ':'.$job);
    }

    private static function websiteCounter(string $kind): string
    {
        return "ai-text-{$kind}-free-site:".app(CurrentSite::class)->id();
    }

    /** @return Result */
    private function ok(AiTextRun $row): array
    {
        return ['ok' => true, 'code' => '', 'job' => null, 'run' => $this->view($row)];
    }

    /**
     * @param  View|null  $run
     * @return Result
     */
    private static function refuse(string $code, ?array $run = null, ?string $job = null): array
    {
        return ['ok' => false, 'code' => $code, 'job' => $job, 'run' => $run];
    }
}
