<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Leads;

use App\Modules\Tenancy\Concerns\BelongsToSite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Where one lead came from (`lead_attributions`), written by LeadAttributions when the website's
 * own page the form was sent from carried an ad click id or a campaign tag. Tenant table (site_id +
 * RLS), one row per lead, gone with the lead. created_at is the database's own.
 *
 * @property int $id
 * @property int $site_id
 * @property int $form_submission_id
 * @property string|null $gclid
 * @property string|null $fbclid
 * @property string|null $ttclid
 * @property array<string, string>|null $first_touch
 * @property array<string, string>|null $last_touch utm_source … utm_content and path, only those present
 * @property bool $consent_ads
 * @property string $event_id
 * @property Carbon|null $created_at
 */
final class LeadAttribution extends Model
{
    use BelongsToSite;

    #[\Override]
    protected $table = 'lead_attributions';

    /** created_at is filled by the database. */
    #[\Override]
    public $timestamps = false;

    #[\Override]
    protected $guarded = ['id', 'site_id', 'created_at'];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return [
            'form_submission_id' => 'integer',
            'first_touch' => 'array',
            'last_touch' => 'array',
            'consent_ads' => 'boolean',
            'created_at' => 'datetime',
        ];
    }
}
