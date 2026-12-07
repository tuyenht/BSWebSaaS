<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models\Ai;

use App\Modules\Shared\Concerns\HasUlidColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A model reached through one provider (Claude through Anthropic or through Bedrock): the unit that
 * has a price, an eval history, a circuit breaker and a usage line. Never hard-deleted once used
 * (RESTRICT): retired instead. Platform table (D6).
 *
 * @property int $id
 * @property string $ulid
 * @property int $model_id
 * @property int $provider_id
 * @property string $model_ref
 * @property string $status active|paused|retired
 * @property string|null $transfer_record_ref
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class AiModelChannel extends Model
{
    use HasUlidColumn;

    #[\Override]
    protected $table = 'ai_model_channels';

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
     * @return BelongsTo<AiProvider, $this>
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(AiProvider::class, 'provider_id');
    }

    /**
     * @return HasMany<AiModelPrice, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(AiModelPrice::class, 'channel_id');
    }
}
