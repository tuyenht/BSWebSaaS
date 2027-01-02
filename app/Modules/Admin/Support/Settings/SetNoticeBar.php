<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\Rows\RowsCheck;
use App\Modules\Theme\Chrome\Rows\RowsFault;
use App\Modules\Theme\Chrome\Rows\RowsProblem;
use App\Modules\Theme\Chrome\Rows\RowsRejected;
use Illuminate\Support\Facades\Gate;

/**
 * Sets the notice bar at the top of the website: the site setting `storefront.notice`, `on` (the switch) and
 * `texts` (one line of plain text per language code, at most TEXT_MAX characters; a longer one is refused,
 * choice_invalid, before any write). The row is locked while it changes and only what is given is written: a
 * null switch and a language not named stay as stored (languages the site has switched off included), and an
 * empty text removes its language. Choosing what is already stored writes nothing. A change is audited, and
 * the site profile row is touched so the section's "last saved" line follows.
 *
 * A notice above rows may also have a last day, something it opens and a background (`until`, `do`, `bg`).
 * A call that carries them writes all three, one that is null or absent going back to its default, and has
 * what it gives judged by RowsCheck, with the words the notice ends up with in the default language; a language
 * it does not name is not judged. A call without them leaves them as they are.
 *
 * Behind the settings permission; one transaction (SettingsWrite: the site's settings lock first,
 * waited for a few seconds at most, else a busy refusal).
 */
final class SetNoticeBar
{
    public const int TEXT_MAX = 300;

    /** What only the notice above rows has. */
    private const array OPTIONS = ['until' => null, 'do' => null, 'bg' => null];

    public function __construct(private readonly ChromeTargets $targets) {}

    /**
     * @param  array<string, string>  $texts  language code → text, only the languages to change
     * @param  array<string, mixed>|null  $options  until, do and bg; null = the call is not about them
     * @param  string|null  $seen  SetSiteChrome::seen()['notice'] when the screen opened: the save is refused (conflict) once another changed the notice; null = not asked
     * @return array{on: bool, texts: array<array-key, mixed>} the switch and the words as they are stored from now on
     *
     * @throws SettingsChangeRejected
     * @throws RowsRejected only with $options
     */
    public function handle(?bool $on, array $texts, ?array $options = null, ?string $seen = null): array
    {
        Gate::authorize('settings.manage');
        $texts = array_map(PlainText::singleLine(...), $texts);
        foreach ($options === null ? $texts : [] as $locale => $text) {
            if (mb_strlen($text) > self::TEXT_MAX) {
                throw new SettingsChangeRejected('choice_invalid', 'notice.'.$locale);
            }
        }

        return SettingsWrite::run('appearance', function () use ($on, $texts, $options, $seen): array {
            $row = SiteSetting::query()->where('group_name', 'storefront')->where('key', 'notice')->lockForUpdate()->first();
            $value = Cast::arr($row?->getAttribute('value'));
            if ($seen !== null && $seen !== SetSiteChrome::seen(null, null, $value)['notice']) {
                throw new SettingsChangeRejected('conflict', 'notice');
            }
            $stored = Cast::arr($value['texts'] ?? null);
            $merged = array_filter([...$stored, ...$texts], static fn (mixed $text): bool => $text !== '');
            $wasOn = ($value['on'] ?? null) === true;
            $isOn = $on ?? $wasOn;
            // Strict, key order aside: a loose comparison takes "0901234567" and "901234567" for the same text.
            ksort($merged);
            ksort($stored);
            $held = array_intersect_key($value, self::OPTIONS);
            $chosen = $options === null ? $held : $this->judged($isOn, $merged, array_intersect_key($merged, $texts), $options, $held);
            if ($isOn === $wasOn && $merged === $stored && SetSiteChrome::fingerprint($chosen) === SetSiteChrome::fingerprint($held)) {
                return ['on' => $isOn, 'texts' => $merged];
            }
            SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'notice'], ['value' => [...array_diff_key($value, self::OPTIONS), 'on' => $isOn, 'texts' => $merged, ...$chosen]]);
            SiteProfile::query()->first()?->touch();
            Audit::record('settings.notice_bar.changed', ['meta' => ['on' => $isOn, 'languages' => array_keys($texts)]]);

            return ['on' => $isOn, 'texts' => $merged];
        });
    }

    /**
     * @param  array<array-key, mixed>  $texts  the words of every language, as they will be stored
     * @param  array<array-key, mixed>  $given  those of the languages the call names
     * @param  array<string, mixed>  $options
     * @param  array<array-key, mixed>  $held  the options stored now
     * @return array<string, mixed> the options to store
     *
     * @throws RowsRejected
     */
    private function judged(bool $on, array $texts, array $given, array $options, array $held): array
    {
        $default = app(SiteLocale::class)->default();
        $checked = $problems = [];
        try {
            // judged as if it were off: the words it needs may be stored ones, asked for below
            $checked = RowsCheck::notice([...$options, 'on' => false, 'texts' => $given], $default);
        } catch (RowsRejected $e) {
            $problems = $e->problems;
        }
        if ($on && ! PlainText::hasVisible(Cast::string($texts[$default] ?? null))) {
            $problems[] = new RowsProblem(RowsFault::NoWords, "texts.{$default}");
        }
        if ($problems !== []) {
            throw new RowsRejected($problems);
        }
        $gone = $this->targets->gone(['' => ['do' => $checked['do'] ?? null]], [['do' => $held['do'] ?? null]]);
        if ($gone !== []) {
            throw new RowsRejected($gone);
        }

        return array_intersect_key($checked, self::OPTIONS);
    }
}
