<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models\Ai;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One slot of a task's route: task × plan (null = the platform default) × position (1 = primary,
 * 2.. = fallbacks) → model. `params` holds only what is sent to the model (max tokens, image size),
 * never filtered in SQL. Platform table (D6).
 *
 * @property int $id
 * @property string $task
 * @property int|null $plan_id
 * @property int $position
 * @property int $model_id
 * @property array<string, mixed> $params
 * @property int|null $share_pct
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class AiTaskRoute extends Model
{
    /** The values of Shared\Ai\AiTask (PR #1261), as the tables' CHECKs list them. */
    public const array TASKS = ['translate', 'seo_pair', 'label', 'rewrite', 'email_template', 'write_post', 'research', 'image_generate'];

    #[\Override]
    protected $table = 'ai_task_routes';

    #[\Override]
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<AiModel, $this>
     */
    public function model(): BelongsTo
    {
        return $this->belongsTo(AiModel::class, 'model_id');
    }

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return ['params' => 'array', 'position' => 'integer', 'share_pct' => 'integer'];
    }
}
