<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models;

use App\Modules\Admin\Jobs\EditTextStep;
use App\Modules\Admin\Support\Ai\AiTextStatus;
use App\Modules\Admin\Support\Ai\AiTextSubject;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Tenancy\Concerns\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * What AI does to one text for one person (ai_text_runs). Changed only by Admin\Support\Ai\AiTextRuns and
 * Admin\Jobs\EditTextStep, always through put(). Its jobs are worked through part by part; a part waits, is
 * done, failed, or is left (the run rested before its turn). A change `applied` went into a draft once
 * (AiTextRuns::settle); without the mark it never did.
 *
 * @phpstan-type Part array{read: list<int>, change: list<int>, words: int, held: int, state: string, error: string|null, charged: int}
 * @phpstan-type Job array{key: string, ask: array<string, mixed>, parts: list<Part>, too_long: list<string>}
 * @phpstan-type Change array{job: string, action: string, place: string, mark: string, text: string, markup: bool, heading: bool, was: string, now: string, words: int, to_read: list<string>, lost: list<string>, kept: bool, applied?: bool}
 *
 * @property int $id
 * @property string $ulid
 * @property int $site_id
 * @property int $user_id
 * @property int|null $entry_id
 * @property int|null $draft_id
 * @property string|null $draft_ulid the draft's when the run was started: another one now, and the text is gone
 * @property string $locale
 * @property string $kind
 * @property AiTextStatus $status
 * @property int $run
 * @property int $step
 * @property CarbonImmutable|null $step_started_at
 * @property string|null $error_code
 * @property int $words_charged
 * @property array<string, mixed> $source
 * @property list<Job> $jobs
 * @property list<Change> $results an edit's new texts; of a check, one array of what was found (AiTextRuns::view)
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property CarbonImmutable $expires_at
 */
final class AiTextRun extends Model
{
    use BelongsToSite;

    public const string EDIT = 'edit';

    public const string CHECK = 'check';

    public const string WAITS = 'waits';

    public const string DONE = 'done';

    public const string FAILED = 'failed';

    public const string LEFT = 'left';

    /** Days a run is kept after its last change. */
    public const int KEEP_DAYS = 7;

    #[\Override]
    protected $table = 'ai_text_runs';

    #[\Override]
    protected $guarded = [];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return [
            'status' => AiTextStatus::class,
            'step_started_at' => 'immutable_datetime',
            'source' => 'array',
            'jobs' => 'array',
            'results' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }

    /**
     * Store $values and keep the run KEEP_DAYS more days. A database error is thrown on without its statement:
     * its message would carry the customer's texts into the log and the table of failed jobs.
     *
     * @param  array<string, mixed>  $values
     */
    public function put(array $values): void
    {
        try {
            $this->forceFill([...$values, 'expires_at' => CarbonImmutable::now()->addDays(self::KEEP_DAYS)])->save();
        } catch (QueryException $e) {
            throw new RuntimeException('An AI run over a text could not be stored (SQLSTATE '.$e->getCode().').');
        }
    }

    public function task(): AiTask
    {
        return $this->kind === self::CHECK ? AiTask::Check : AiTask::Rewrite;
    }

    public function subject(): AiTextSubject
    {
        return $this->entry_id !== null ? AiTextSubject::entry($this->entry_id, $this->locale) : AiTextSubject::draft((int) $this->draft_id, (string) $this->draft_ulid, $this->locale);
    }

    /**
     * Where part $step (counted from 0 over all jobs) stands: its job and its place there; null for none.
     *
     * @return array{int, int}|null
     */
    public function at(int $step): ?array
    {
        foreach ($this->jobs as $job => $one) {
            if ($step < count($one['parts'])) {
                return $step < 0 ? null : [$job, $step];
            }
            $step -= count($one['parts']);
        }

        return null;
    }

    /** The first part that waits; null when none does. */
    public function nextStep(): ?int
    {
        $step = array_search(self::WAITS, $this->states(), true);

        return $step === false ? null : $step;
    }

    /**
     * The jobs with part $step in another state.
     *
     * @return list<Job>
     */
    public function jobsWith(int $step, string $state, ?string $error = null, int $charged = 0): array
    {
        [$in, $at] = $this->at($step) ?? [-1, -1];

        return array_map(static fn (array $job, int $i): array => $i !== $in ? $job : [...$job, 'parts' => array_map(
            static fn (array $part, int $n): array => $n !== $at ? $part : [...$part, 'state' => $state, 'error' => $error, 'charged' => $charged],
            $job['parts'], array_keys($job['parts']),
        )], $this->jobs, array_keys($this->jobs));
    }

    /** No part goes on by itself any more: those that wait are left where they are. */
    public function leaveTheRest(): void
    {
        $this->jobs = array_map(static fn (array $job): array => [...$job, 'parts' => array_map(
            static fn (array $part): array => $part['state'] === self::WAITS ? [...$part, 'state' => self::LEFT] : $part, $job['parts'],
        )], $this->jobs);
    }

    /** What a run with no part waiting is: stopped while some are left, failed when none succeeded, else done. */
    public function restingStatus(): AiTextStatus
    {
        $states = $this->states();

        return match (true) {
            in_array(self::LEFT, $states, true) => AiTextStatus::Stopped,
            in_array(self::DONE, $states, true) => AiTextStatus::Done,
            default => AiTextStatus::Failed,
        };
    }

    /**
     * Whether the part under way died: it runs longer than its slot can last (AiGateway::lockSeconds), or waits
     * longer than a step is put back for.
     */
    public function isStalled(): bool
    {
        if (! $this->status->isActive()) {
            return false;
        }
        $seconds = AiGateway::lockSeconds($this->task()) + ($this->status === AiTextStatus::Queued ? EditTextStep::WAIT_SECONDS : 0);

        return $this->step_started_at === null || $this->step_started_at->isBefore(CarbonImmutable::now()->subSeconds($seconds));
    }

    /**
     * Whether the part that was being asked when the person stopped may still come in and be charged: its start
     * stays in step_started_at until it is stored or given up, and it runs no longer than its slot lasts.
     */
    public function isLanding(): bool
    {
        return $this->status === AiTextStatus::Stopped && $this->step_started_at !== null
            && ! $this->step_started_at->isBefore(CarbonImmutable::now()->subSeconds(AiGateway::lockSeconds($this->task())));
    }

    /** Whether a part waits or runs, and has not died. */
    public function isBusy(): bool
    {
        return $this->status->isActive() && ! $this->isStalled();
    }

    /** @return list<string> */
    private function states(): array
    {
        return array_merge(...array_map(static fn (array $job): array => array_column($job['parts'], 'state'), $this->jobs));
    }
}
