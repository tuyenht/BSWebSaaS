<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models\Ai;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The console's AI rollup: per UTC day × channel × key × task × plan × stripe (site_id % 16 — sum the
 * stripes to read a total). Platform table (D6); the app only reads it, ai_usage_settle() writes it.
 *
 * @property int $id
 * @property Carbon $day
 * @property int $channel_id
 * @property int|null $key_id
 * @property string $task
 * @property int|null $plan_id
 * @property int $stripe
 * @property int $calls
 * @property int $failed
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $images
 * @property int $search_calls
 * @property int $cost_micro_usd
 * @property int $words_charged
 * @property int $images_charged
 */
final class AiUsageDaily extends Model
{
    #[\Override]
    protected $table = 'ai_usage_daily';

    #[\Override]
    public $timestamps = false;

    #[\Override]
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'day' => 'date',
            'stripe' => 'integer',
            'calls' => 'integer',
            'failed' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'images' => 'integer',
            'search_calls' => 'integer',
            'cost_micro_usd' => 'integer',
            'words_charged' => 'integer',
            'images_charged' => 'integer',
        ];
    }
}
