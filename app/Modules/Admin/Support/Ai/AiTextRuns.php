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
use App\Modules\Shared\Ai\Checks\PassageChange;
use App\Modules\Shared\Ai\Editing\CheckRequest;
use App\Modules\Shared\Ai\Editing\EditInstruction;
use App\Modules\Shared\Ai\Editing\EditLimits;
use App\Modules\Shared\Ai\Editing\EditText;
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
 * themselves are Admin\Jobs\EditTextStep, one part each. Nothing here writes to an entry or a draft.
 *
 *  - Price: price() before, `most` in the state. Each part holds its most words before its call and is charged,
 *    in the transaction that stores its texts, for the words of exactly those texts. A text left unchanged, one
 *    that could not be used and a part that failed cost nothing. The new text can be read from then on, so giving
 *    the old one back returns no words, and keep() and take() never charge.
 *  - Whose: a person's own runs only, found by ulid with their id beside it; another person's or another
 *    website's is answered as one that is not there. Starting, going on, every part and taking ask refusal():
 *    AI is on, the website is open, its plan has the feature, the person may edit that entry, and the entry takes
 *    a text now. Reading, stopping, keeping and giving back ask only that the person may still edit it.
 *  - One run of a kind is under way per person and website. One text keeps its newest run of a kind.
 *  - Every change is one transaction under two locks, in the order of AiPostDrafts: one per person and website,
 *    then the run's row. It names the run the person was looking at; when that went on, nothing is done.
 *  - Answers are codes, never sentences: those of AiEntryRights, and CODES. A View holds raw strings of the
 *    customer and of the AI: whoever prints them escapes them. It holds no number of the database.
 *
 * Runs in the current site's tenant context. Holds no state.
 *
 * @phpstan-import-type Job from AiTextRun
 * @phpstan-import-type Change from AiTextRun
 *
 * @phpstan-type JobView array{key: string, state: string, error: string, most: int, charged: int}
 * @phpstan-type ChangeView array{key: string, job: string, added: bool, heading: bool, was: string, now: string, words: int, to_read: list<string>, lost: list<string>, kept: bool}
 * @phpstan-type View array{ulid: string, run: int, kind: string, status: string, error: string, most: int, words_charged: int, jobs: list<JobView>, changes: list<ChangeView>, verdict: array<string, mixed>|null, expires_at: string}
 * @phpstan-type Result array{ok: bool, code: string, job: string|null, run: View|null}
 * @phpstan-type Taken array{ok: bool, code: string, source: AiTextSource, put: list<string>, there: list<string>, left: list<array{key: string, why: string}>}
 */
final readonly class AiTextRuns
{
    /**
     * The codes beside those of AiEntryRights. Of a refusal: one (another run is under way), quota, repeats (asked
     * as often as a day allows), nothing (a job, named, has nothing to do or does not fit), twice (a job is named
     * twice), refused (the text cannot be stored or asked about), changed (the run went on, or there is none).
     * Of a run that rests: quota, paused, busy (no turn in time), fault, expired, unreadable, repeats, off. Of a
     * failed job: answer (no usable answer), refused.
     */
    public const array CODES = ['one', 'quota', 'repeats', 'nothing', 'twice', 'refused', 'changed', 'paused', 'busy', 'fault', 'expired', 'unreadable', 'answer'];

    /** The entry types whose text may be edited. */
    private const array TYPES = ['post', 'page'];

    /** Questions about one text a day: the first and three more. */
    private const int CHECKS_A_DAY = 4;

    /** Jobs over one text a day that came back with nothing: free to the customer, not to the platform. */
    private const int EMPTY_A_DAY = 3;

    /** What is stored of a run, less the text it was started from: that one is read by its steps alone. */
    private const array SHOWN = ['id', 'ulid', 'site_id', 'user_id', 'entry_id', 'draft_id', 'locale', 'kind', 'status', 'run', 'step', 'step_started_at', 'error_code', 'words_charged', 'jobs', 'results', 'expires_at'];

    public function __construct(private AiEntryRights $rights, private AiWordQuota $quota, private EntryPassages $passages) {}

    /** Why $user may not have AI work on the text now, as a code; null when they may. */
    public function refusal(User $user, AiTextSubject $subject, AiTask $task = AiTask::Rewrite): ?string
    {
        return $this->on($user, $subject, fn (?int $entryId, array $types): ?string => $this->rights->refusal($task, $user, $entryId, $subject->locale, $types));
    }

    /**
     * The most each job costs in AI words, by its key; 0 for one with nothing to do. No query.
     *
     * @param  list<AiTextJob>  $jobs
     * @return array{most: int, jobs: array<string, int>}
     */
    public function price(AiTextSource $source, array $jobs, string $locale): array
    {
        $most = [];
        foreach (AiTextPlan::of($jobs, $source->passages($this->passages), $source->shape, $locale, EditLimits::configured(AiTask::Rewrite)) as $i => $parts) {
            $most[$jobs[$i]->key()] = array_sum(array_column($parts, 'held'));
        }

        return ['most' => array_sum($most), 'jobs' => $most];
    }

    /**
     * Start the jobs on the text as the form holds it now. The run takes the place of the text's run before it:
     * $saw is the state() the person has before them (null: they saw none), so texts paid for are never cleared
     * unseen.
     *
     * @param  list<AiTextJob>  $jobs
     * @param  mixed  $saw  as the browser sends it
     * @return Result
     */
    public function start(User $user, AiTextSubject $subject, AiTextSource $source, array $jobs, mixed $saw = null): array
    {
        $why = $this->refusal($user, $subject);
        if ($why !== null) {
            return self::refuse($why);
        }
        $stored = [];
        foreach (AiTextPlan::of($jobs, $source->passages($this->passages), $source->shape, $subject->locale, EditLimits::configured(AiTask::Rewrite)) as $i => $parts) {
            $key = $jobs[$i]->key();
            if ($parts === [] || in_array($key, array_column($stored, 'key'), true)) {
                return self::refuse($parts === [] ? 'nothing' : 'twice', job: $key);
            }
            $stored[] = ['key' => $key, 'ask' => $jobs[$i]->toStorage(), 'parts' => array_map(self::waiting(...), $parts)];
        }

        return $stored === [] ? self::refuse('nothing') : $this->begin($user, $subject, AiTextRun::EDIT, $source, $stored, $saw);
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
        if (self::checkRequest($source->passages($this->passages), $ask, $subject->locale)->fault(EditLimits::configured(AiTask::Check)) !== null) {
            return self::refuse('refused');
        }
        $part = self::waiting(['read' => [], 'change' => [], 'words' => 0, 'held' => 0]);

        return $this->begin($user, $subject, AiTextRun::CHECK, $source, [['key' => AiTextRun::CHECK, 'ask' => $ask, 'parts' => [$part]]], $saw);
    }

    /**
     * The person's run over the text, as the screen shows it: one read of the run beside the rights. Null: there
     * is none, or the text is no longer theirs to edit.
     *
     * @return View|null
     */
    public function open(User $user, AiTextSubject $subject, string $kind = AiTextRun::EDIT): ?array
    {
        $run = $this->editRefusal($user, $subject) === null ? $this->find($user, $subject, $kind) : null;

        return $run === null ? null : $this->view($run);
    }

    /**
     * Stop. A part that waits is never asked and costs nothing; the one being asked at that moment still comes in
     * and is charged, unless something else is done with the run first.
     *
     * @return Result
     */
    public function stop(User $user, string $ulid, int $run): array
    {
        return $this->change($user, $ulid, $run, function (AiTextRun $row): array {
            if ($row->status->isActive()) {
                $row->leaveTheRest();
                $row->put(['run' => $row->run + 1, 'status' => AiTextStatus::Stopped, 'step_started_at' => null, 'error_code' => null]);
            }

            return $this->ok($row);
        });
    }

    /**
     * Run what failed or was left again: of the job $key, or of every job. What came in stands.
     *
     * @return Result
     */
    public function again(User $user, string $ulid, int $run, ?string $key = null): array
    {
        return $this->change($user, $ulid, $run, function (AiTextRun $row) use ($user, $key): array {
            $why = $this->refusal($user, $row->subject(), $row->task()) ?? ($row->isBusy() || $this->anotherRuns($user, $row->kind, $row) ? 'one' : null) ?? $this->tooOften($row->subject(), $row->kind);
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
     * `there`, what it holds already, so taking twice changes nothing; `left`, what was not touched and why
     * (`changed`: its passage was changed since, else a PassageRefusal). A passage that only moved is found by
     * its mark. Nothing is stored, and the run stays, so a form closed without saving loses no text.
     *
     * @return Taken
     */
    public function take(User $user, string $ulid, int $run, AiTextSource $form): array
    {
        $no = static fn (string $code): array => ['ok' => false, 'code' => $code, 'source' => $form, 'put' => [], 'there' => [], 'left' => []];
        $row = $this->own($user, $ulid)->where('kind', AiTextRun::EDIT)->first(self::SHOWN);
        if ($row?->run !== $run) {
            return $no('changed');
        }
        $why = $this->refusal($user, $row->subject()) ?? ($row->isBusy() ? 'one' : null);
        if ($why !== null) {
            return $no($why);
        }
        $now = $form->passages($this->passages);
        $lines = self::lines($now);
        $changes = $keys = $there = $left = [];
        foreach (self::inOrder($row->results) as $key => $change) {
            $at = self::whereIs($now, $change['place'], $change['mark']);
            $news = self::linesOf($change['now']);
            $adds = $change['action'] !== 'replace';
            $behind = $at === null ? $lines : ($adds ? self::lines(array_slice($now, $at + 1, 2 * count($row->results) + count($news))) : []);
            if (array_diff($news, $behind) === []) {
                $there[] = (string) $key;
            } elseif ($at === null) {
                $left[] = ['key' => (string) $key, 'why' => 'changed'];
            } else {
                $changes[] = $adds
                    ? PassageChange::insertAfter($now[$at]->place, $change['mark'], $change['text'], $change['markup'])
                    : PassageChange::replace($now[$at]->place, $change['mark'], $change['text'], $change['markup']);
                $keys[] = (string) $key;
            }
        }
        [$source, $result] = $form->change($this->passages, $changes);
        foreach ($result->refused as $refused) {
            $left[] = ['key' => $keys[$refused['change']], 'why' => $refused['why']->value];
            unset($keys[$refused['change']]);
        }

        return ['ok' => true, 'code' => '', 'source' => $source, 'put' => array_values($keys), 'there' => $there, 'left' => $left];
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

    /** Whether a day's free calls about the text are used up, as a code; `busy` when the count cannot be read. */
    public function tooOften(AiTextSubject $subject, string $kind): ?string
    {
        try {
            return RateLimiter::tooManyAttempts(self::counter($subject, $kind), $kind === AiTextRun::CHECK ? self::CHECKS_A_DAY : self::EMPTY_A_DAY) ? 'repeats' : null;
        } catch (Throwable $e) {
            report($e);

            return 'busy';
        }
    }

    /** One more free call about the text today: a question, or a job that came back with nothing. */
    public function countFree(AiTextSubject $subject, string $kind): void
    {
        try {
            RateLimiter::hit(self::counter($subject, $kind), 86400);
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
     * @param  list<Job>  $jobs
     * @return Result
     */
    private function begin(User $user, AiTextSubject $subject, string $kind, AiTextSource $source, array $jobs, mixed $saw): array
    {
        $text = $source->toStorage();
        if (! self::storable([$text, $jobs])) {
            return self::refuse('refused');
        }

        return $this->alone($user, function () use ($user, $subject, $kind, $text, $jobs, $saw): array {
            $row = $this->find($user, $subject, $kind, lock: true);
            $view = $row === null ? null : $this->view($row);
            if ($row?->isBusy() === true || $this->anotherRuns($user, $kind, $row)) {
                return self::refuse('one', $view);
            }
            if (! AiPostDrafts::isAt($saw, $view)) {
                return self::refuse('changed', $view);
            }
            // compared as stored: JSONB keeps no order of keys
            if ($row !== null && $kind === AiTextRun::CHECK && $row->status === AiTextStatus::Done && $row->source == $text && $row->jobs[0]['ask'] == $jobs[0]['ask']) {
                return $this->ok($row);
            }
            $why = $this->tooOften($subject, $kind)
                ?? ($this->quota->state()['left'] < array_sum(array_map(static fn (array $job): int => array_sum(array_column($job['parts'], 'held')), $jobs)) ? 'quota' : null);
            if ($why !== null) {
                return self::refuse($why, $view);
            }
            $next = ($row->run ?? 0) + 1;
            $row ??= new AiTextRun(['site_id' => app(CurrentSite::class)->id(), 'user_id' => $user->id, 'entry_id' => $subject->entryId, 'draft_id' => $subject->draftId, 'locale' => $subject->locale, 'kind' => $kind]);
            $row->put([
                'ulid' => Str::ulid()->toString(), 'status' => AiTextStatus::Queued, 'run' => $next, 'step' => 0, 'step_started_at' => CarbonImmutable::now(),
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
            $row = $this->own($user, $ulid)->lockForUpdate()->first();
            if ($row === null) {
                return self::refuse('changed');
            }
            $why = $this->editRefusal($user, $row->subject());

            return match (true) {
                $why !== null => self::refuse($why),
                $row->run !== $run => self::refuse('changed', $this->view($row)),
                default => $do($row),
            };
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

    /** Whether the person may still see and settle what was made of the text: its own rights only. */
    private function editRefusal(User $user, AiTextSubject $subject): ?string
    {
        return $this->on($user, $subject, fn (?int $entryId, array $types): ?string => $this->rights->editRefusal($user, $entryId, $types));
    }

    /**
     * $ask about the entry the text belongs to: of a draft, the post it is for, which may not be saved yet.
     *
     * @param  callable(int|null, list<string>): ?string  $ask
     */
    private function on(User $user, AiTextSubject $subject, callable $ask): ?string
    {
        if ($subject->draftId === null) {
            return $ask($subject->entryId, self::TYPES);
        }
        $draft = AiPostDraft::query()->whereKey($subject->draftId)->where('user_id', $user->id)->where('locale', $subject->locale)->first(['id', 'entry_id']);

        return $draft === null ? 'right' : $ask($draft->entry_id, ['post']);
    }

    /** @return View */
    private function view(AiTextRun $row): array
    {
        $stalled = $row->isStalled();
        $isEdit = $row->kind === AiTextRun::EDIT;
        $results = $row->results;
        $jobs = [];
        foreach ($row->jobs as $job) {
            $states = array_column($job['parts'], 'state');
            $errors = array_values(array_filter(array_column($job['parts'], 'error')));
            $has = array_any($isEdit ? $results : [], static fn (array $change): bool => $change['job'] === $job['key']);
            $jobs[] = [
                'key' => $job['key'],
                // what the job is as a whole: what is still to come first, then what went wrong
                'state' => match (true) {
                    in_array(AiTextRun::WAITS, $states, true) => $stalled ? AiTextRun::LEFT : AiTextRun::WAITS,
                    in_array(AiTextRun::LEFT, $states, true) => AiTextRun::LEFT,
                    in_array(AiTextRun::FAILED, $states, true) => AiTextRun::FAILED,
                    $isEdit && ! $has => 'nothing',
                    default => AiTextRun::DONE,
                },
                'error' => $errors[0] ?? '',
                'most' => array_sum(array_column($job['parts'], 'held')),
                'charged' => array_sum(array_column($job['parts'], 'charged')),
            ];
        }
        $changes = [];
        foreach ($isEdit ? $results : [] as $key => $change) {
            $changes[] = [
                'key' => (string) $key, 'job' => $change['job'], 'added' => $change['action'] !== 'replace', 'heading' => $change['heading'],
                'was' => $change['was'], 'now' => $change['now'], 'words' => $change['words'], 'to_read' => $change['to_read'], 'lost' => $change['lost'], 'kept' => $change['kept'],
            ];
        }

        return [
            'ulid' => $row->ulid, 'run' => $row->run, 'kind' => $row->kind,
            'status' => ($stalled ? AiTextStatus::Failed : $row->status)->value, 'error' => $stalled ? 'fault' : (string) $row->error_code,
            'most' => array_sum(array_column($jobs, 'most')), 'words_charged' => $row->words_charged,
            'jobs' => $jobs, 'changes' => $changes, 'verdict' => $isEdit ? null : ($results[0] ?? null), 'expires_at' => $row->expires_at->toIso8601String(),
        ];
    }

    /**
     * The kept changes, those behind one passage in the order they are read: an answer, a part, the ending, and
     * last the heading of what follows.
     *
     * @param  list<Change>  $results
     * @return array<int, Change>
     */
    private static function inOrder(array $results): array
    {
        $kept = array_filter($results, static fn (array $change): bool => $change['kept']);
        $order = [EditInstruction::Sections->value => 1, EditInstruction::Outro->value => 2, EditInstruction::Headings->value => 3];
        uksort($kept, static fn (int $a, int $b): int => [$order[$kept[$a]['job']] ?? 0, $a] <=> [$order[$kept[$b]['job']] ?? 0, $b]);

        return $kept;
    }

    /**
     * Where the passage read as $place and $mark stands now: there, or the only place with that mark.
     *
     * @param  list<Passage>  $now
     */
    private static function whereIs(array $now, string $place, string $mark): ?int
    {
        $found = array_keys(array_filter($now, static fn (Passage $passage): bool => $passage->mark === $mark));
        foreach ($found as $at) {
            if ($now[$at]->place === $place) {
                return $at;
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * @param  array<array-key, Passage>  $passages
     * @return list<string>
     */
    private static function lines(array $passages): array
    {
        return array_merge([], ...array_map(static fn (Passage $passage): array => self::linesOf($passage->text), array_values($passages)));
    }

    /** @return list<string> */
    private static function linesOf(string $text): array
    {
        return array_values(array_filter(array_map(static fn (string $line): string => EditText::tidy($line, false), explode("\n", $text)), static fn (string $line): bool => $line !== ''));
    }

    /**
     * @param  array{read: list<int>, change: list<int>, words: int, held: int}  $part
     * @return array{read: list<int>, change: list<int>, words: int, held: int, state: string, error: string|null, charged: int}
     */
    private static function waiting(array $part): array
    {
        return [...$part, 'state' => AiTextRun::WAITS, 'error' => null, 'charged' => 0];
    }

    private static function counter(AiTextSubject $subject, string $kind): string
    {
        return "ai-text-{$kind}-free:".app(CurrentSite::class)->id().':'.$subject->key();
    }

    /** Whether PostgreSQL can store the texts: JSONB takes no NUL character, and only UTF-8. */
    private static function storable(mixed $texts): bool
    {
        $json = json_encode($texts);

        return $json !== false && ! str_contains($json, '\u0000');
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
