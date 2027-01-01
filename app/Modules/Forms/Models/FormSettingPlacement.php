<?php

declare(strict_types=1);

namespace App\Modules\Forms\Models;

use App\Modules\Tenancy\Concerns\BelongsToSite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One form the rows of the website's header or footer show, on every page (a form in a page's own body is
 * a FormPlacement). Tenant table (site_id + RLS FORCE). Written only by Cms ChromeRowUsage, in the save of
 * that settings row, and by `blocks:reconcile-usage`; a form or a settings row deleted for good takes its rows.
 *
 * @property int $id
 * @property int $site_id
 * @property int $form_id
 * @property int $site_setting_id
 * @property Carbon|null $created_at
 */
final class FormSettingPlacement extends Model
{
    use BelongsToSite;

    public const UPDATED_AT = null;

    #[\Override]
    protected $guarded = [];
}
