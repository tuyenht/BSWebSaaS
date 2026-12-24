<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models;

use App\Modules\Tenancy\Concerns\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A limit the website has used 80 % or more of — a use of one is never near — (site_near_limits). Tenant
 * table (site_id + RLS), written by SiteNearLimits only; the console reads it across websites through the
 * database function sites_near_limit() (PlatformOverview::nearLimits()).
 *
 * @property int $id
 * @property int $site_id
 * @property string $feature_key
 * @property int $used
 * @property int $limit_value
 * @property CarbonImmutable $measured_at
 */
final class SiteNearLimit extends Model
{
    use BelongsToSite;

    #[\Override]
    protected $table = 'site_near_limits';

    #[\Override]
    public $timestamps = false;

    #[\Override]
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'used' => 'integer',
            'limit_value' => 'integer',
            'measured_at' => 'immutable_datetime',
        ];
    }
}
