<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\Gate;

/**
 * Sets the website's brand colour: the seed `primary` of the site setting `theme.tokens`, stored as a
 * lower-case `#rrggbb` (anything else is refused, color_invalid, before any write). The row is locked
 * while it changes and every other token is kept as stored, except `primary-hover`: it was made for
 * the old colour, so it goes when the colour changes. A site without the setting gets one holding only
 * `primary`. Choosing the colour already stored writes nothing. The site profile row is touched so the
 * section's "last saved" line follows.
 *
 * Behind the settings permission; one transaction (SettingsWrite: the site's settings lock first,
 * waited for a few seconds at most, else a busy refusal).
 */
final class SetBrandColor
{
    /**
     * @throws SettingsChangeRejected
     */
    public function handle(string $color): void
    {
        Gate::authorize('settings.manage');
        if (preg_match('/\A#[0-9a-f]{6}\z/i', $color) !== 1) {
            throw new SettingsChangeRejected('color_invalid', 'brand');
        }
        $color = strtolower($color);

        SettingsWrite::run('appearance', function () use ($color): void {
            $row = SiteSetting::query()->where('group_name', 'theme')->where('key', 'tokens')->lockForUpdate()->first();
            $value = Cast::arr($row?->getAttribute('value'));
            if (strtolower(Cast::string($value['primary'] ?? '')) === $color) {
                return;
            }
            unset($value['primary-hover']);
            SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => [...$value, 'primary' => $color]]);
            SiteProfile::query()->first()?->touch();
        });
    }
}
