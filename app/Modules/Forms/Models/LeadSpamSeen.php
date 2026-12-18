<?php

declare(strict_types=1);

namespace App\Modules\Forms\Models;

use App\Modules\Tenancy\Concerns\BelongsToSite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * When a member of the website last opened «Thư rác» on «Khách liên hệ», and the website's number of
 * leads the filter had filed there by then (lead_spam_seen, one row per member). Read-only through
 * this model: LeadSpamReview::markSeen() writes it with one upsert.
 *
 * @property int $site_id
 * @property int $user_id
 * @property int $spam_seen_count
 * @property Carbon $spam_seen_at
 */
final class LeadSpamSeen extends Model
{
    use BelongsToSite;

    #[\Override]
    protected $table = 'lead_spam_seen';

    #[\Override]
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'spam_seen_count' => 'integer',
            'spam_seen_at' => 'datetime',
        ];
    }
}
