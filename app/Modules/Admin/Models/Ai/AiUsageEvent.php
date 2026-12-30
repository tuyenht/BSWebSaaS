<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models\Ai;

use App\Modules\Tenancy\Concerns\BelongsToSite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One AI attempt of a website, or of the platform itself (counts only: no prompt, answer or customer
 * name). Tenant table (site_id + RLS), one table per UTC month, kept 13 months. An attempt of the platform
 * has no website and no customer (both null), no plan, book or units: no website reads it, and neither does
 * this model; the console reads it through the ai_usage_log_* functions. Read-only for the app: written only
 * by ai_usage_settle() and, for the platform, ai_usage_settle_platform()
 * (Admin\Support\Ai\AiUsageLedger::settle, settlePlatform). Never addressed from outside: a list
 * pages by (created_at, id). `input_tokens` counts all the input tokens; `cache_read_tokens` and
 * `cache_write_tokens` are the part of them read from and written to the prompt cache (ai_usage_daily
 * keeps only the total, in its `input_tokens`).
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $site_id null, with tenant_id: an attempt of the platform itself
 * @property int|null $tenant_id
 * @property int|null $plan_id
 * @property string $request_ulid
 * @property int $attempt
 * @property int|null $part
 * @property string $task
 * @property int $channel_id
 * @property int|null $key_id
 * @property string $status ok|failed|refused|fallback|skipped
 * @property string|null $error_code
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $cache_read_tokens
 * @property int $cache_write_tokens
 * @property int $images
 * @property int $search_calls
 * @property int $cost_micro_usd
 * @property string|null $book words|images
 * @property int $units_charged
 * @property int|null $latency_ms
 * @property int|null $user_id
 * @property Carbon $created_at
 */
final class AiUsageEvent extends Model
{
    use BelongsToSite;

    public const UPDATED_AT = null;

    #[\Override]
    protected $table = 'ai_usage_events';

    #[\Override]
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'attempt' => 'integer',
            'part' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cache_read_tokens' => 'integer',
            'cache_write_tokens' => 'integer',
            'images' => 'integer',
            'search_calls' => 'integer',
            'cost_micro_usd' => 'integer',
            'units_charged' => 'integer',
            'latency_ms' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
