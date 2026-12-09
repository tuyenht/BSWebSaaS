<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking;

use App\Modules\Tenancy\Concerns\BelongsToSite;
use Illuminate\Database\Eloquent\Model;

/**
 * One tracking or integration tool of a website (the «Tích hợp & Theo dõi» page). Tenant table
 * (site_id + RLS). SiteIntegrations writes and reads rows; the encrypted token never leaves the
 * server — it is hidden from arrays and JSON, and only SiteIntegrations::secret() decrypts it.
 *
 * @property int $id
 * @property int $site_id
 * @property string $provider a TrackingProviders key
 * @property bool $enabled
 * @property string|null $public_id
 * @property string|null $secret_enc
 * @property string|null $secret_last4
 * @property string|null $load_strategy facade|idle|now, null = the tool's recommended one
 * @property string|null $tag_scope all|campaign, null = the tool's recommended one
 * @property int|null $sample_rate 10|25|50|100, null = the tool's recommended one
 */
final class SiteIntegration extends Model
{
    use BelongsToSite;

    #[\Override]
    protected $table = 'site_integrations';

    #[\Override]
    protected $guarded = ['id', 'site_id'];

    #[\Override]
    protected $hidden = ['secret_enc'];

    #[\Override]
    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'sample_rate' => 'integer'];
    }
}
