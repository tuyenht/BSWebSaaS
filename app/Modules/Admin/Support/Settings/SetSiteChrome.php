<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Tenancy\Context\OwnHosts;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\StorefrontChrome;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * The one write of the «Đầu trang & chân trang» screen into `storefront.header` and
 * `storefront.footer`. Only what the member changed is written, into the row as it is now (locked),
 * so keys the screen does not show, and keys another save changed meanwhile, stay. The two lists
 * (the top bar's items, the branches) are replaced whole, and only while the stored list is still
 * the one the screen opened with; otherwise the save is refused (conflict) and nothing is written.
 * A footer text is written language by language, so two people saving two languages both keep theirs.
 *
 * Only who may open the screen writes (SiteChromeAccess), whatever calls this. Refusals of a value are
 * SettingsChangeRejected: `field` names the input ("header.mobile_corner",
 * "footer.copyright.start_year", "top_bar.N.text", "factories.N.lat"…).
 */
final class SetSiteChrome
{
    private const array KINDS = ['address', 'phone', 'email', 'link'];

    private const array CORNERS = ['call', 'search', 'cart', 'none'];

    /** Footer paths that hold words, per language. */
    private const array FOOTER_TEXTS = ['about', 'legal.license_issuer', 'copyright.holder', 'credit.label'];

    /** A list as compared between opening and saving. jsonb does not keep the order of an object's keys. */
    public static function fingerprint(mixed $list): string
    {
        return hash('xxh128', (string) json_encode(self::sorted(Cast::arr($list))));
    }

    /**
     * @param  array<string, mixed>  $header  changed keys of sticky, text_size, mobile_corner
     * @param  array<string, mixed>  $footer  changed dotted paths; null removes the key; a text is {locale: words} of the changed languages, '' removes one
     * @param  list<array<string, mixed>>|null  $topBar  the whole new list, null when unchanged
     * @param  list<array<string, mixed>>|null  $factories  the whole new list, null when unchanged
     * @param  array{top_bar: string, factories: string}  $seen  fingerprint() of each list when the screen opened
     *
     * @throws AuthorizationException
     * @throws SettingsChangeRejected
     */
    public function handle(array $header, array $footer, ?array $topBar, ?array $factories, array $seen): void
    {
        app(SiteChromeAccess::class)->authorize();
        self::checkHeader($header);
        self::checkFooter($footer);
        if ($header === [] && $footer === [] && $topBar === null && $factories === null) {
            return;
        }

        $default = app(SiteLocale::class)->default();
        SettingsWrite::run('chrome', function () use ($header, $footer, $topBar, $factories, $seen, $default): void {
            $parts = [];
            if ($header !== [] || $topBar !== null) {
                $row = self::row('header');
                $value = Cast::arr($row->getAttribute('value'));
                $next = [...$value, ...$header];
                if ($topBar !== null) {
                    $bar = Cast::arr($value['top_bar'] ?? null);
                    $stored = Cast::arr($bar['items'] ?? null);
                    if (self::fingerprint($stored) !== $seen['top_bar']) {
                        throw new SettingsChangeRejected('conflict', 'top_bar');
                    }
                    self::checkTopBar($topBar, $stored, $default);
                    $next['top_bar'] = [...$bar, 'items' => $topBar];
                }
                if (self::save($row, $value, $next)) {
                    $parts[] = 'header';
                }
            }

            if ($footer !== [] || $factories !== null) {
                $row = self::row('footer');
                $value = Cast::arr($row->getAttribute('value'));
                $next = $value;
                foreach ($footer as $path => $new) {
                    if (is_array($new) && in_array($path, self::FOOTER_TEXTS, true)) {
                        $new = SiteChromeDraft::putText(data_get($value, $path), $new, $default);
                    }
                    $next = self::put($next, $path, $new);
                }
                if ($factories !== null) {
                    if (self::fingerprint($value['factories'] ?? null) !== $seen['factories']) {
                        throw new SettingsChangeRejected('conflict', 'factories');
                    }
                    $next['factories'] = BranchList::stored($factories, $default);
                }
                // A footer first created here keeps showing the main menu's links while its area has no menu.
                if (! $row->exists && $next !== $value) {
                    $next['columns_fallback'] = 'primary';
                }
                if (self::save($row, $value, $next)) {
                    $parts[] = 'footer';
                    if ($factories !== null) {
                        BranchList::syncUsage(Cast::int($row->getKey()), $next['factories']);
                    }
                }
            }

            if ($parts !== []) {
                SiteProfile::query()->first()?->touch();
                Audit::record('settings.chrome.changed', ['meta' => ['parts' => $parts]]);
            }
        });
    }

    private static function row(string $key): SiteSetting
    {
        return SiteSetting::query()->where('group_name', 'storefront')->where('key', $key)->lockForUpdate()->first()
            ?? new SiteSetting(['group_name' => 'storefront', 'key' => $key]);
    }

    /**
     * @param  array<array-key, mixed>  $old
     * @param  array<array-key, mixed>  $next
     */
    private static function save(SiteSetting $row, array $old, array $next): bool
    {
        if (self::sorted($next) === self::sorted($old)) {
            return false;
        }
        $row->setAttribute('value', $next);
        $row->save();

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function put(array $value, string $path, mixed $new): array
    {
        $parts = explode('.', $path, 2);
        $head = $parts[0];
        $rest = $parts[1] ?? null;
        if ($rest !== null) {
            $new = self::put(Cast::arr($value[$head] ?? null), $rest, $new);
            $new = $new === [] ? null : $new;
        }
        if ($new === null) {
            unset($value[$head]);
        } else {
            $value[$head] = $new;
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(static fn (mixed $v): mixed => is_array($v) ? self::sorted($v) : $v, $value);
    }

    /** The year it is where the website is, as the screen and the footer's last line show it. */
    public static function thisYear(): int
    {
        return (int) app(SiteTime::class)->now()->format('Y');
    }

    /** @param  array<string, mixed>  $header */
    private static function checkHeader(array $header): void
    {
        foreach ($header as $key => $value) {
            $ok = match ($key) {
                'sticky', 'text_size' => is_bool($value),
                'mobile_corner' => in_array($value, self::CORNERS, true),
                default => false,
            };
            if (! $ok) {
                throw new SettingsChangeRejected('choice_invalid', "header.{$key}");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $footer
     *
     * @throws SettingsChangeRejected
     */
    public static function checkFooter(array $footer): void
    {
        foreach ($footer as $path => $value) {
            $reason = match (true) {
                in_array($path, self::FOOTER_TEXTS, true) => $value === null || self::isText($value, StorefrontChrome::MAX_FOOTER_TEXT) ? null : 'text_invalid',
                $path === 'legal.show_contact' => is_bool($value) ? null : 'choice_invalid',
                $path === 'copyright.start_year' => $value === null || (is_int($value) && $value >= 1900 && $value <= self::thisYear()) ? null : 'year_invalid',
                $path === 'credit.url' => $value === null || self::isWebLink($value) ? null : 'url_invalid',
                default => 'field_invalid',
            };
            if ($reason !== null) {
                throw new SettingsChangeRejected($reason, "footer.{$path}");
            }
        }
    }

    /**
     * An item the list already holds (moved, or left alone) is not judged again. Words must be there in
     * the website's default language: a page in any other falls back to those alone.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<array-key, mixed>  $stored
     *
     * @throws SettingsChangeRejected
     */
    public static function checkTopBar(array $items, array $stored, string $default): void
    {
        if (count($items) > StorefrontChrome::MAX_TOP_BAR_ITEMS) {
            throw new SettingsChangeRejected('items_too_many', 'top_bar');
        }
        $held = array_map(static fn (mixed $item): string => self::fingerprint($item), $stored);
        foreach ($items as $i => $item) {
            if (in_array(self::fingerprint($item), $held, true)) {
                continue;
            }
            $at = "top_bar.{$i}";
            $kind = $item['kind'] ?? null;
            if (! in_array($kind, self::KINDS, true)) {
                throw new SettingsChangeRejected('choice_invalid', "{$at}.kind");
            }
            $text = $item['text'] ?? null;
            $synced = $kind !== 'link' && ($item['sync'] ?? null) === true;
            if ($text !== null && ! self::isText($text, StorefrontChrome::MAX_TOP_BAR_TEXT)) {
                throw new SettingsChangeRejected('text_invalid', "{$at}.text");
            }
            if (! $synced && ($text === null || trim(implode('', array_filter((array) $text, is_string(...)))) === '')) {
                throw new SettingsChangeRejected('text_required', "{$at}.text");
            }
            if (! $synced && SiteChromeDraft::current($text, $default, $default) === '') {
                throw new SettingsChangeRejected('default_required', "{$at}.text");
            }
            // A synced item may hold no value of its own: the company's is used.
            $value = $item[$kind === 'link' ? 'url' : 'value'] ?? null;
            if ($synced && ($value === null || $value === '')) {
                continue;
            }
            $ok = match ($kind) {
                'phone' => BranchList::isPhone($value),
                'email' => SafeLink::mailto($value) !== null,
                'link' => ($href = SafeLink::href($value)) !== null && str_starts_with(OwnHosts::path($href), '/'),
                default => true,
            };
            if (! $ok) {
                throw new SettingsChangeRejected("{$kind}_invalid", $kind === 'link' ? "{$at}.url" : "{$at}.value");
            }
        }
    }

    /** A plain string, or a {locale: text} map, each at most $max characters. */
    private static function isText(mixed $value, int $max): bool
    {
        if (is_array($value) && array_is_list($value)) {
            return false;
        }
        foreach ((array) $value as $text) {
            if (! is_string($text) || mb_strlen(trim($text)) > $max) {
                return false;
            }
        }

        return is_string($value) || is_array($value);
    }

    private static function isWebLink(mixed $value): bool
    {
        $href = SafeLink::href($value);

        return $href !== null && ! str_starts_with($href, '/');
    }
}
