<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models;

use App\Modules\Admin\Jobs\WritePostStep;
use App\Modules\Admin\Support\Ai\AiPostDraftStatus;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostSteps;
use App\Modules\Shared\Ai\Writing\PostStorageException;
use App\Modules\Shared\Ai\Writing\StoredValue;
use App\Modules\Shared\Ai\Writing\VoiceManner;
use App\Modules\Shared\Ai\Writing\WrittenFinish;
use App\Modules\Shared\Ai\Writing\WrittenOutline;
use App\Modules\Shared\Ai\Writing\WrittenSection;
use App\Modules\Tenancy\Concerns\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * A post AI is writing for one person (ai_post_drafts). Changed only by Admin\Support\Ai\AiPostDrafts and
 * Admin\Jobs\WritePostStep, always through put(). The stored texts are read through the methods below, which
 * throw PostStorageException when they stand in another shape than the running code writes.
 *
 * @property int $id
 * @property string $ulid
 * @property int $site_id
 * @property int $user_id
 * @property int|null $entry_id
 * @property string $locale
 * @property AiPostDraftStatus $status
 * @property int $run
 * @property string $step
 * @property CarbonImmutable|null $step_started_at
 * @property string|null $error_code
 * @property int $words_charged
 * @property array<string, mixed> $brief
 * @property array<string, mixed>|null $outline_written
 * @property array<string, mixed>|null $outline
 * @property array<int, mixed> $sections
 * @property array<string, mixed>|null $finish
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property CarbonImmutable $expires_at
 */
final class AiPostDraft extends Model
{
    use BelongsToSite;

    /** Days a draft is kept after its last change. */
    public const int KEEP_DAYS = 7;

    #[\Override]
    protected $table = 'ai_post_drafts';

    #[\Override]
    protected $guarded = [];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return [
            'status' => AiPostDraftStatus::class,
            'step_started_at' => 'immutable_datetime',
            'brief' => 'array',
            'outline_written' => 'array',
            'outline' => 'array',
            'sections' => 'array',
            'finish' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }

    /**
     * Store $values and keep the draft KEEP_DAYS more days. A database error is thrown on without its
     * statement: its message would carry the customer's texts into the log and the table of failed jobs.
     *
     * @param  array<string, mixed>  $values
     */
    public function put(array $values): void
    {
        try {
            $this->forceFill([...$values, 'expires_at' => CarbonImmutable::now()->addDays(self::KEEP_DAYS)])->save();
        } catch (QueryException $e) {
            throw new RuntimeException('An AI post draft could not be stored (SQLSTATE '.$e->getCode().').');
        }
    }

    /**
     * Keep the draft $id KEEP_DAYS more days, its row locked until the caller's transaction ends, while it is still
     * $ulid: false when it was started over or is gone. What is made from a draft goes with it (ON DELETE CASCADE),
     * so whoever changes such a row calls this first, in the order in which a delete locks the two.
     */
    public static function keepOn(int $id, string $ulid): bool
    {
        return self::query()->whereKey($id)->where('ulid', $ulid)->toBase()->update(['expires_at' => CarbonImmutable::now()->addDays(self::KEEP_DAYS)]) === 1;
    }

    /** @throws PostStorageException */
    public function postBrief(): PostBrief
    {
        return PostBrief::fromStorage($this->brief);
    }

    /**
     * The outline as the AI answered it, with the figures to be read again; null before it did. A manner this code
     * does not know is left out, and never makes the outline unreadable.
     *
     * @throws PostStorageException
     */
    public function answeredOutline(): ?WrittenOutline
    {
        if ($this->outline_written === null) {
            return null;
        }
        // written only when a manner was found: an outline without one keeps the shape it always had
        $voice = $this->outline_written['voice'] ?? [];
        $fields = StoredValue::fields(array_diff_key($this->outline_written, ['voice' => true]), 'the answered outline', ['outline', 'to_read']);

        return new WrittenOutline(PostOutline::fromStorage($fields['outline']), StoredValue::list($fields['to_read'], 'the figures to read', PostFigure::fromStorage(...)), VoiceManner::read($voice, $this->locale));
    }

    /**
     * The outline to write from; null before there is one.
     *
     * @throws PostStorageException
     */
    public function postOutline(): ?PostOutline
    {
        return $this->outline === null ? null : PostOutline::fromStorage($this->outline);
    }

    /**
     * @return array<int, WrittenSection> the rows written, by row (from 0)
     *
     * @throws PostStorageException
     */
    public function writtenSections(): array
    {
        return array_map(WrittenSection::fromStorage(...), $this->sections);
    }

    /** @throws PostStorageException */
    public function writtenFinish(): ?WrittenFinish
    {
        return $this->finish === null ? null : WrittenFinish::fromStorage($this->finish);
    }

    /**
     * The next step still to do, in the order a post is written (PostSteps); null when it is all there.
     *
     * @throws PostStorageException
     */
    public function nextStep(): ?string
    {
        $outline = $this->postOutline();
        if ($outline === null) {
            return 'outline';
        }
        foreach (PostSteps::order($outline) as $row) {
            if (! isset($this->sections[$row])) {
                return 'row:'.$row;
            }
        }

        return $this->finish === null ? 'finish' : null;
    }

    /**
     * Whether the step under way died: it runs longer than its slot can last (AiGateway::lockSeconds), or
     * waits longer than a step is put back for.
     */
    public function isStalled(): bool
    {
        $seconds = match (true) {
            $this->status->isRunning() => AiGateway::lockSeconds(AiTask::WritePost),
            $this->status->isActive() => WritePostStep::WAIT_SECONDS + AiGateway::lockSeconds(AiTask::WritePost),
            default => null,
        };

        return $seconds !== null && ($this->step_started_at === null || $this->step_started_at->isBefore(CarbonImmutable::now()->subSeconds($seconds)));
    }

    /**
     * Whether the step that was being written when the person stopped may still come in and be charged: its start
     * stays in step_started_at until it is stored or given up, and it runs no longer than its slot lasts.
     */
    public function isLanding(): bool
    {
        return $this->status === AiPostDraftStatus::Stopped && $this->step_started_at !== null
            && ! $this->step_started_at->isBefore(CarbonImmutable::now()->subSeconds(AiGateway::lockSeconds(AiTask::WritePost)));
    }

    /** Whether a step waits or runs, and has not died. */
    public function isBusy(): bool
    {
        return $this->status->isActive() && ! $this->isStalled();
    }
}
