<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Consent;

use App\Modules\Tenancy\Concerns\BelongsToSite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A snapshot of the consent banner text a website showed in one language (`consent_notices`).
 * Tenant table (site_id + RLS), append-only for the app: written once per (website, locale,
 * version) by ConsentNotices::publish() or publishAll(), never updated, removed only by `consent:prune` once it is
 * past retention, unreferenced and no longer its language's current notice. The browser names a
 * notice by (locale, version), never by id. created_at is the database's own (the app may not write it).
 *
 * @property int $id
 * @property int $site_id
 * @property string $locale
 * @property string $version
 * @property array<string, mixed> $text
 * @property int|null $published_by the account that published it (publishAll()); null for the platform's versions, older texts and a removed account
 * @property Carbon|null $created_at
 */
final class ConsentNotice extends Model
{
    use BelongsToSite;

    #[\Override]
    protected $table = 'consent_notices';

    /** created_at is filled by the database, never by the app (the app's role may not write it). */
    #[\Override]
    public $timestamps = false;

    #[\Override]
    protected $guarded = ['id', 'site_id', 'created_at'];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return ['text' => 'array', 'published_by' => 'integer', 'created_at' => 'datetime'];
    }
}
