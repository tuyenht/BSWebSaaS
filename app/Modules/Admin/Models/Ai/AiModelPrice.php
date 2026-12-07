<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A channel's price from `effective_from` on, in micro-USD (bigint, D5). Append-only: the app holds
 * no UPDATE or DELETE right; a change is a new row (a future one schedules a price change).
 *
 * @property int $id
 * @property int $channel_id
 * @property int $input_micro_usd_per_mtok
 * @property int $output_micro_usd_per_mtok
 * @property int $cache_read_micro_usd_per_mtok
 * @property int $cache_write_micro_usd_per_mtok
 * @property int $image_micro_usd
 * @property int $search_micro_usd
 * @property Carbon $effective_from
 * @property int|null $created_by
 * @property Carbon $created_at
 */
final class AiModelPrice extends Model
{
    public const UPDATED_AT = null;

    #[\Override]
    protected $table = 'ai_model_prices';

    #[\Override]
    protected $guarded = ['id'];

    /**
     * The price row of $channelId in force at $at (the newest effective_from at or before it).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeInForce(Builder $query, int $channelId, Carbon $at): Builder
    {
        return $query->where('channel_id', $channelId)->where('effective_from', '<=', $at)
            ->orderByDesc('effective_from')->limit(1);
    }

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
            'input_micro_usd_per_mtok' => 'integer',
            'output_micro_usd_per_mtok' => 'integer',
            'cache_read_micro_usd_per_mtok' => 'integer',
            'cache_write_micro_usd_per_mtok' => 'integer',
            'image_micro_usd' => 'integer',
            'search_micro_usd' => 'integer',
            'effective_from' => 'datetime',
        ];
    }
}
