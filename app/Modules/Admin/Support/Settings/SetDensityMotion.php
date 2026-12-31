<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Theming\ThemeResolver;
use Illuminate\Support\Facades\Gate;

/**
 * Sets the website's density, motion, corners and font pair: the seeds `density` (a ThemeResolver::DENSITY name),
 * `motion`, `corners` (a ThemeResolver::CORNERS name, or the default) and `fonts` (a ThemeResolver::FONT_PAIRS name, or the default) of the site setting
 * `theme.tokens`; a name outside its list is refused, choice_invalid, before any write. `motion` is
 * stored as `off` while the motion is switched off and removed while it is on; `corners` and `fonts` are removed
 * for their default. A null leaves that key as stored. The row is locked while it changes and every other token is kept. Choosing
 * what is already stored writes nothing. The site profile row is touched so the section's "last saved"
 * line follows.
 *
 * Behind the settings permission; one transaction (SettingsWrite: the site's settings lock first,
 * waited for a few seconds at most, else a busy refusal).
 */
final class SetDensityMotion
{
    /**
     * @throws SettingsChangeRejected
     */
    public function handle(?string $density, ?bool $motion, ?string $corners = null, ?string $fonts = null): void
    {
        Gate::authorize('settings.manage');
        if ($density !== null && ! array_key_exists($density, ThemeResolver::DENSITY)) {
            throw new SettingsChangeRejected('choice_invalid', 'density');
        }
        if ($corners !== null && $corners !== ThemeResolver::DEFAULT_CORNERS && ! array_key_exists($corners, ThemeResolver::CORNERS)) {
            throw new SettingsChangeRejected('choice_invalid', 'corners');
        }
        if ($fonts !== null && $fonts !== ThemeResolver::DEFAULT_FONTS && ! array_key_exists($fonts, ThemeResolver::FONT_PAIRS)) {
            throw new SettingsChangeRejected('choice_invalid', 'fonts');
        }

        SettingsWrite::run('appearance', function () use ($density, $motion, $corners, $fonts): void {
            $row = SiteSetting::query()->where('group_name', 'theme')->where('key', 'tokens')->lockForUpdate()->first();
            $value = Cast::arr($row?->getAttribute('value'));
            $next = $value;
            if ($density !== null) {
                $next['density'] = $density;
            }
            if ($corners === ThemeResolver::DEFAULT_CORNERS) {
                unset($next['corners']);
            } elseif ($corners !== null) {
                $next['corners'] = $corners;
            }
            if ($fonts === ThemeResolver::DEFAULT_FONTS) {
                unset($next['fonts']);
            } elseif ($fonts !== null) {
                $next['fonts'] = $fonts;
            }
            if ($motion === false) {
                $next['motion'] = 'off';
            } elseif ($motion === true) {
                unset($next['motion']);
            }
            if ($next === $value) {
                return;
            }
            SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => $next]);
            SiteProfile::query()->first()?->touch();
        });
    }
}
