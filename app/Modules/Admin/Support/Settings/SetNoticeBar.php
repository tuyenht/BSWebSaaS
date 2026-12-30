<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\Gate;

/**
 * Sets the notice bar at the top of the website: the site setting `storefront.notice`, `on` (the switch) and
 * `texts` (one line of plain text per language code, at most TEXT_MAX characters; a longer one is refused,
 * choice_invalid, before any write). The row is locked while it changes and only what is given is written: a
 * null switch and a language not named stay as stored (languages the site has switched off included), and an
 * empty text removes its language. Choosing what is already stored writes nothing. A change is audited, and
 * the site profile row is touched so the section's "last saved" line follows.
 *
 * Behind the settings permission; one transaction (SettingsWrite: the site's settings lock first,
 * waited for a few seconds at most, else a busy refusal).
 */
final class SetNoticeBar
{
    public const int TEXT_MAX = 300;

    /**
     * @param  array<string, string>  $texts  language code → text, only the languages to change
     *
     * @throws SettingsChangeRejected
     */
    public function handle(?bool $on, array $texts): void
    {
        Gate::authorize('settings.manage');
        $texts = array_map(PlainText::singleLine(...), $texts);
        foreach ($texts as $locale => $text) {
            if (mb_strlen($text) > self::TEXT_MAX) {
                throw new SettingsChangeRejected('choice_invalid', 'notice.'.$locale);
            }
        }

        SettingsWrite::run('appearance', function () use ($on, $texts): void {
            $row = SiteSetting::query()->where('group_name', 'storefront')->where('key', 'notice')->lockForUpdate()->first();
            $value = Cast::arr($row?->getAttribute('value'));
            $stored = Cast::arr($value['texts'] ?? null);
            $merged = array_filter([...$stored, ...$texts], static fn (mixed $text): bool => $text !== '');
            $wasOn = ($value['on'] ?? null) === true;
            $isOn = $on ?? $wasOn;
            // Strict, key order aside: a loose comparison takes "0901234567" and "901234567" for the same text.
            ksort($merged);
            ksort($stored);
            if ($isOn === $wasOn && $merged === $stored) {
                return;
            }
            SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'notice'], ['value' => [...$value, 'on' => $isOn, 'texts' => $merged]]);
            SiteProfile::query()->first()?->touch();
            Audit::record('settings.notice_bar.changed', ['meta' => ['on' => $isOn, 'languages' => array_keys($texts)]]);
        });
    }
}
