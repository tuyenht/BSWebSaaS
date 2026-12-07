<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models\Ai;

use App\Modules\Shared\Concerns\HasUlidColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One `ai:eval` result of a channel for a task: score in basis points (8500 = 85), cost, latency, who
 * ran and who approved it. Platform table (D6).
 *
 * @property int $id
 * @property string $ulid
 * @property string $task
 * @property int $channel_id
 * @property string $dataset_ref
 * @property int $samples
 * @property int $score_bp
 * @property int $cost_micro_usd
 * @property int|null $latency_p50_ms
 * @property int|null $latency_p95_ms
 * @property int|null $run_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class AiEvalRun extends Model
{
    use HasUlidColumn;

    #[\Override]
    protected $table = 'ai_eval_runs';

    #[\Override]
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<AiModelChannel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(AiModelChannel::class, 'channel_id');
    }

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'samples' => 'integer',
            'score_bp' => 'integer',
            'cost_micro_usd' => 'integer',
            'latency_p50_ms' => 'integer',
            'latency_p95_ms' => 'integer',
            'approved_at' => 'datetime',
        ];
    }
}
