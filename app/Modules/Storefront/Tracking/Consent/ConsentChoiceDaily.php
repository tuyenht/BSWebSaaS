<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Consent;

use App\Modules\Tenancy\Concerns\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One website day's tally of its visitors' stored consent choices (`consent_choice_daily`): how many
 * accepted, rejected, customized and withdrew on the website's calendar `day`. Tenant table (site_id
 * + RLS). Written only by ConsentChoiceTally (the live count and the rebuild), removed after 90 days
 * by `consent:prune`; holds no visitor data.
 *
 * @property int $id
 * @property int $site_id
 * @property CarbonImmutable $day
 * @property int $accepted
 * @property int $rejected
 * @property int $customized
 * @property int $withdrawn
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class ConsentChoiceDaily extends Model
{
    use BelongsToSite;

    #[\Override]
    protected $table = 'consent_choice_daily';

    #[\Override]
    protected $guarded = ['id', 'site_id'];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return [
            'day' => 'immutable_date', 'accepted' => 'integer', 'rejected' => 'integer', 'customized' => 'integer',
            'withdrawn' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime',
        ];
    }
}
