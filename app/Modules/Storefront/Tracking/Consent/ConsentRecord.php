<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Consent;

use App\Modules\Tenancy\Concerns\BelongsToSite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One consent choice of one visitor of a website (`consent_records`), written by POST /_consent
 * (RecordConsent). Tenant table (site_id + RLS), append-only for the app: never updated, removed
 * only by `consent:prune` 36 months after it was made. Holds no IP and no user agent; visitor_key is
 * a random string the website's script made, treated as personal data. created_at is the
 * database's own (the app may not write it).
 *
 * @property int $id
 * @property int $site_id
 * @property string $visitor_key
 * @property int $notice_id
 * @property array{analytics: bool, ads: bool, functional: bool} $choices
 * @property bool $gpc
 * @property string $source banner|settings|withdraw|gpc
 * @property Carbon|null $created_at
 */
final class ConsentRecord extends Model
{
    use BelongsToSite;

    /** The groups a visitor chooses; «necessary» is always on and never stored. */
    public const array GROUPS = ['analytics', 'ads', 'functional'];

    /** What made the choice: the banner, the settings link, a withdrawal, the browser's GPC signal. */
    public const array SOURCES = ['banner', 'settings', 'withdraw', 'gpc'];

    #[\Override]
    protected $table = 'consent_records';

    /** created_at is filled by the database, never by the app (the app's role may not write it). */
    #[\Override]
    public $timestamps = false;

    #[\Override]
    protected $guarded = ['id', 'site_id', 'created_at'];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return ['choices' => 'array', 'gpc' => 'boolean', 'notice_id' => 'integer', 'created_at' => 'datetime'];
    }
}
