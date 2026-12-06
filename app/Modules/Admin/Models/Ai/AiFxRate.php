<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models\Ai;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Dong per US dollar from `effective_from` on (integer). Append-only.
 *
 * @property int $id
 * @property Carbon $effective_from
 * @property int $vnd_per_usd
 * @property int|null $created_by
 * @property Carbon $created_at
 */
final class AiFxRate extends Model
{
    public const UPDATED_AT = null;

    #[\Override]
    protected $table = 'ai_fx_rates';

    #[\Override]
    protected $guarded = ['id'];

    public static function inForce(Carbon $at): ?self
    {
        return self::query()->where('effective_from', '<=', $at)->orderByDesc('effective_from')->first();
    }

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return ['effective_from' => 'datetime', 'vnd_per_usd' => 'integer'];
    }
}
