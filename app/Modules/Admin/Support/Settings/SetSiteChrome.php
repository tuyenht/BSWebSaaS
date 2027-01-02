<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Cms\Actions\Menus\SettleAreaCodes;
use App\Modules\Cms\Navigation\AreaGroups;
use App\Modules\Cms\Support\ChromeRowUsage;
use App\Modules\Cms\Support\SitePersonName;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\OwnHosts;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Tenancy\Support\MorePhones;
use App\Modules\Theme\Chrome\Rows\ChromeRow;
use App\Modules\Theme\Chrome\Rows\ChromeRows;
use App\Modules\Theme\Chrome\Rows\ItemType;
use App\Modules\Theme\Chrome\Rows\RowOptions;
use App\Modules\Theme\Chrome\Rows\RowsCheck;
use App\Modules\Theme\Chrome\Rows\RowsProblem;
use App\Modules\Theme\Chrome\Rows\RowsRejected;
use App\Modules\Theme\Chrome\StorefrontChrome;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * The one write of the «Đầu trang & chân trang» screen into `storefront.header` and
 * `storefront.footer`. Only what the member changed is written, into the row as it is now (locked),
 * so keys the screen does not show, and keys another save changed meanwhile, stay. The top bar's items
 * are replaced whole, and only while the stored list is still the one the screen opened with; otherwise
 * the save is refused (conflict) and nothing is written. The places in the footer's row are SetPlaces' to write.
 * A footer text is written language by language, so two people saving two languages both keep theirs.
 *
 * Only who may open the screen writes (SiteChromeAccess), whatever calls this. Refusals of a value are
 * SettingsChangeRejected: `field` names the input ("header.mobile_corner",
 * "footer.copyright.start_year", "top_bar.N.text"…).
 *
 * saveRows() writes the header and footer as rows, with the notice above them. Once a part is saved as rows,
 * handle() no longer writes it: what it would change is printed nowhere.
 *
 * @phpstan-import-type Warning from SavedChrome
 *
 * @phpstan-type Seen array{header: string, footer: string, last_line: string, notice: string}
 */
final class SetSiteChrome
{
    private const array KINDS = ['address', 'phone', 'email', 'link'];

    private const array CORNERS = ['call', 'search', 'cart', 'none'];

    /** Footer paths that hold words, per language. */
    private const array FOOTER_TEXTS = ['about', 'legal.license_issuer', 'copyright.holder', 'credit.label'];

    /**
     * What each part of the rows screen is built from: its rows, or the older keys its first rows are made of
     * (RowsFromToday). The places, the search and the `drawer_*` keys are other screens' to save, so a change of
     * them is no conflict.
     */
    private const array SOURCES = [
        'header' => ['rows_version', 'rows', 'phone_row', 'drawer', 'sticky', 'text_size', 'mobile_corner', 'top_bar'],
        'footer' => ['rows_version', 'rows', 'about', 'legal', 'columns_fallback', 'columns_menu_region'],
        'last_line' => ['copyright', 'credit'],
        'notice' => ['on', 'texts', 'until', 'do', 'bg'],
    ];

    /** Who last saved the header or footer on this screen or the rows screen, and in what capacity: kept in the setting itself, and no part of what is compared, copied, set by a content pack or kept as a version (unmarked()). */
    public const string SAVED_AS = 'saved_as';

    /** A list as compared between opening and saving. jsonb does not keep the order of an object's keys. */
    public static function fingerprint(mixed $list): string
    {
        return hash('xxh128', (string) json_encode(self::sorted(Cast::arr($list))));
    }

    /**
     * @param  array<string, mixed>  $header  changed keys of sticky, text_size, mobile_corner
     * @param  array<string, mixed>  $footer  changed dotted paths; null removes the key; a text is {locale: words} of the changed languages, '' removes one
     * @param  list<array<string, mixed>>|null  $topBar  the whole new list, null when unchanged
     * @param  string  $seen  fingerprint() of the top bar's list when the screen opened
     *
     * @throws AuthorizationException
     * @throws SettingsChangeRejected
     */
    public function handle(array $header, array $footer, ?array $topBar, string $seen): void
    {
        app(SiteChromeAccess::class)->authorize();
        self::checkHeader($header);
        self::checkFooter($footer);
        if ($header === [] && $footer === [] && $topBar === null) {
            return;
        }

        $default = app(SiteLocale::class)->default();
        SettingsWrite::run('chrome', function () use ($header, $footer, $topBar, $seen, $default): void {
            $parts = [];
            if ($header !== [] || $topBar !== null) {
                $row = self::row('header');
                $value = Cast::arr($row->getAttribute('value'));
                self::refuseRows($value, 'header');
                $next = [...$value, ...$header];
                if ($topBar !== null) {
                    $bar = Cast::arr($value['top_bar'] ?? null);
                    $stored = Cast::arr($bar['items'] ?? null);
                    if (self::fingerprint($stored) !== $seen) {
                        throw new SettingsChangeRejected('conflict', 'top_bar');
                    }
                    self::checkTopBar($topBar, $stored, $default);
                    $next['top_bar'] = [...$bar, 'items' => $topBar];
                }
                if (self::save($row, $value, $next, marked: true)) {
                    $parts[] = 'header';
                }
            }

            if ($footer !== []) {
                $row = self::row('footer');
                $value = Cast::arr($row->getAttribute('value'));
                self::refuseRows($value, 'footer');
                $next = $value;
                foreach ($footer as $path => $new) {
                    if (is_array($new) && in_array($path, self::FOOTER_TEXTS, true)) {
                        $new = SiteChromeDraft::putText(data_get($value, $path), $new, $default);
                    }
                    $next = self::put($next, $path, $new);
                }
                // A footer first saved here keeps showing the main menu's links while its area has no menu.
                if (! StorefrontChrome::hasFooter($row->getAttribute('value')) && $next !== $value) {
                    unset($next[StorefrontChrome::PLACES_ONLY]);
                    $next['columns_fallback'] = 'primary';
                }
                if (self::save($row, $value, $next, marked: true)) {
                    $parts[] = 'footer';
                }
            }

            if ($parts !== []) {
                SiteProfile::query()->first()?->touch();
                Audit::record('settings.chrome.changed', ['meta' => ['parts' => $parts]]);
            }
        });
    }

    /**
     * What the rows screen keeps of the stored values when it opens, one fingerprint for each part, for
     * saveRows() to see whether another save changed what it was built from.
     *
     * @return Seen
     */
    public static function seen(mixed $header, mixed $footer, mixed $notice): array
    {
        $of = static fn (mixed $value, string $part): string => self::fingerprint(array_intersect_key(Cast::arr($value), array_flip(self::SOURCES[$part])));

        return ['header' => $of($header, 'header'), 'footer' => $of($footer, 'footer'), 'last_line' => $of($footer, 'last_line'), 'notice' => $of($notice, 'notice')];
    }

    /**
     * Saves the header, the footer, its last line and the notice as the rows screen has them, each only when
     * given, in one transaction: all of it or nothing. What they replace is kept as a version (ChromeVersions),
     * what they show is marked as used (ChromeRowUsage), and the groups of links they name keep their codes
     * (SettleAreaCodes). Every key that is not theirs stays as stored, the older look's own included; the first
     * footer a website saves keeps the main menu's links for as long as its own area has no menu.
     *
     * @param  array<array-key, mixed>|null  $header  as RowsCheck::header() takes it
     * @param  array<array-key, mixed>|null  $footer  as RowsCheck::footer() takes it, with the `columns_fallback` RowsFromToday may give beside the rows
     * @param  array<array-key, mixed>|null  $lastLine  copyright and credit, each stored whole; only of a footer that is or becomes rows
     * @param  array<array-key, mixed>|null  $notice  on, texts, until, do and bg; a language not named keeps its words, an empty text removes them
     * @param  array<string, string>  $seen  seen() of what the screen was built from
     *
     * @throws AuthorizationException
     * @throws RowsRejected every problem with its place: header.rows.0…, footer.…, last_line.…, notice.…
     * @throws SettingsChangeRejected conflict (`field` is the part another save changed), rows_missing, busy
     */
    public function saveRows(?array $header, ?array $footer, ?array $lastLine, ?array $notice, array $seen): SavedChrome
    {
        app(SiteChromeAccess::class)->authorize();
        $checked = self::checked($header, $footer, $lastLine, $notice);

        return SettingsWrite::run('chrome', function () use ($checked, $notice, $seen): SavedChrome {
            $rows = ['header' => self::row('header'), 'footer' => self::row('footer')];
            $old = array_map(self::stored(...), $rows);
            $now = self::seen($old['header'], $old['footer'], $checked['notice'] === null ? null : self::row('notice')->getAttribute('value'));
            foreach (array_keys(array_filter($checked, is_array(...))) as $part) {
                if (($seen[$part] ?? null) !== $now[$part]) {
                    throw new SettingsChangeRejected('conflict', $part);
                }
            }

            $next = self::merged($old, $checked, StorefrontChrome::hasFooter($rows['footer']->getAttribute('value')));
            $changed = array_keys(array_filter($next, static fn (array $value, string $key): bool => self::sorted($value) !== self::sorted($old[$key]), ARRAY_FILTER_USE_BOTH));
            $warnings = $changed === [] ? [] : $this->write($changed, $rows, $old, $next);

            if ($checked['notice'] !== null) {
                $warnings = [...$warnings, ...self::saveNotice($checked['notice'], $notice ?? [], $now['notice'])];
            }

            return new SavedChrome($warnings);
        });
    }

    /**
     * Keeps rows that lost to another person's save as a version, under the name of who made them; the website
     * stays as it is. What is not given is taken as it is stored.
     *
     * @param  array<array-key, mixed>|null  $header  as saveRows() takes them
     * @param  array<array-key, mixed>|null  $footer
     * @param  array<array-key, mixed>|null  $lastLine
     *
     * @throws AuthorizationException
     * @throws RowsRejected
     * @throws SettingsChangeRejected
     */
    public function keepAsVersion(?array $header, ?array $footer, ?array $lastLine = null): void
    {
        app(SiteChromeAccess::class)->authorize();
        $checked = self::checked($header, $footer, $lastLine, null);
        SettingsWrite::run('chrome', static function () use ($checked): void {
            $footer = self::row('footer');
            $mine = self::merged(['header' => self::stored(self::row('header')), 'footer' => self::stored($footer)], $checked, StorefrontChrome::hasFooter($footer->getAttribute('value')));
            $who = self::whoSaves();
            app(ChromeVersions::class)->record($mine['header'], $mine['footer'], $who['by'], $who['platform']);
        });
    }

    /**
     * The parts given, each as RowsCheck gives it back, every problem of all of them named at once.
     *
     * @param  array<array-key, mixed>|null  $header
     * @param  array<array-key, mixed>|null  $footer
     * @param  array<array-key, mixed>|null  $lastLine
     * @param  array<array-key, mixed>|null  $notice
     * @return array{header: array<string, mixed>|null, footer: array<string, mixed>|null, last_line: array<string, mixed>|null, notice: array<string, mixed>|null}
     *
     * @throws RowsRejected
     */
    private static function checked(?array $header, ?array $footer, ?array $lastLine, ?array $notice): array
    {
        $default = app(SiteLocale::class)->default();
        // stored beside the rows, and no part of them
        $fallback = array_intersect_assoc(['columns_fallback' => 'primary'], array_filter($footer ?? [], is_string(...)));
        $checks = [
            'header' => $header === null ? null : static fn (): array => RowsCheck::header($header, $default),
            'footer' => $footer === null ? null : static fn (): array => [...RowsCheck::footer(array_diff_key($footer, $fallback), $default), ...$fallback],
            // a part that is not given stays as stored; one given empty goes
            'last_line' => $lastLine === null ? null : static fn (): array => array_intersect_key(RowsCheck::copyright($lastLine, $default, self::thisYear()), $lastLine),
            // whether it has the words it needs is judged with the stored ones (SetNoticeBar)
            'notice' => $notice === null ? null : static fn (): array => RowsCheck::notice([...$notice, ...(is_bool($notice['on'] ?? null) ? ['on' => false] : [])], $default),
        ];
        $problems = [];
        $checked = ['header' => null, 'footer' => null, 'last_line' => null, 'notice' => null];
        foreach ($checks as $part => $check) {
            try {
                $checked[$part] = $check === null ? null : $check();
            } catch (RowsRejected $e) {
                array_push($problems, ...$e->under($part)->problems);
            }
        }
        if ($problems !== []) {
            throw new RowsRejected($problems);
        }

        return $checked;
    }

    /**
     * The two settings as they will be stored.
     *
     * @param  array{header: array<array-key, mixed>, footer: array<array-key, mixed>}  $old
     * @param  array{header: array<string, mixed>|null, footer: array<string, mixed>|null, last_line: array<string, mixed>|null, ...}  $checked
     * @param  bool  $hasFooter  whether the website has saved a footer of its own before
     * @return array{header: array<array-key, mixed>, footer: array<array-key, mixed>}
     *
     * @throws SettingsChangeRejected
     */
    private static function merged(array $old, array $checked, bool $hasFooter): array
    {
        $footer = [...$old['footer'], ...$checked['footer'] ?? []];
        if ($checked['footer'] !== null) {
            unset($footer[StorefrontChrome::PLACES_ONLY]);
            if (! $hasFooter) {
                $footer['columns_fallback'] = 'primary';
            }
        }
        if ($checked['last_line'] !== null) {
            // a last line alone would turn the plain footer of a website into the rich one
            if (! isset($footer['rows_version'])) {
                throw new SettingsChangeRejected('rows_missing', 'last_line');
            }
            $footer = array_filter([...$footer, ...$checked['last_line']], static fn (mixed $value, int|string $key): bool => $value !== [] || ! in_array($key, self::SOURCES['last_line'], true), ARRAY_FILTER_USE_BOTH);
        }

        return ['header' => [...$old['header'], ...$checked['header'] ?? []], 'footer' => $footer];
    }

    /**
     * @param  non-empty-list<'header'|'footer'>  $changed
     * @param  array{header: SiteSetting, footer: SiteSetting}  $rows
     * @param  array{header: array<array-key, mixed>, footer: array<array-key, mixed>}  $old
     * @param  array{header: array<array-key, mixed>, footer: array<array-key, mixed>}  $next
     * @return list<Warning>
     *
     * @throws RowsRejected
     */
    private function write(array $changed, array $rows, array $old, array $next): array
    {
        $locales = app(SiteLocale::class);
        $default = $locales->default();
        $public = array_values(array_unique([$default, ...$locales->public()]));
        $items = [];
        foreach ($changed as $part) {
            $items[$part] = [...ChromeTargets::items($next[$part]), ...self::policies($next[$part])];
        }

        // the header's groups of links are those of the footer's menu too
        $footer = StorefrontChrome::footer($next['footer'], $default, $default);
        $names = array_filter(array_merge(...array_values($items)), static fn (array $item): bool => ($item['t'] ?? null) === ItemType::Menu->value);
        $groups = $names === [] && ! in_array('footer', $changed, true) ? [] : app(SettleAreaCodes::class)->handle($footer['region'] ?? 'footer', $public, $default);
        // a hidden group keeps its code, so a pick of it is not gone; it shows nothing, which a warning says
        $shown = $names === [] ? [] : app(AreaGroups::class)->of($footer['region'] ?? 'footer', $public, $default);
        if (($footer['columns_fallback'] ?? null) === 'primary') {
            // the main menu's links stand in as the one column of a footer that shows no group, in each language by itself
            $held = $names === [] ? $groups : $shown;
            $main = $names === [] ? [] : app(AreaGroups::class)->of('primary', $public, $default);
            foreach ($public as $locale) {
                if (($held[$locale] ?? []) === []) {
                    // it shows only where the main menu has links of its own; the pick is kept either way
                    $shown[$locale] = ($main[$locale] ?? []) === [] ? [] : ['g1'];
                    $groups[$locale] = array_values(array_unique([...$groups[$locale] ?? [], 'g1']));
                }
            }
        }
        $places = array_map(Cast::string(...), array_column(array_filter(StorefrontChrome::keyed(Cast::arr($next['footer']['factories'] ?? null)), is_array(...)), 'key'));

        $problems = [];
        foreach ($items as $part => $named) {
            $held = [...ChromeTargets::items($old[$part]), ...self::policies($old[$part])];
            foreach (app(ChromeTargets::class)->gone($named, $held, array_values(array_unique(array_merge(...array_values($groups)))), $places) as $problem) {
                // the last line is a part of its own on the screen
                $line = str_starts_with($problem->path, 'copyright.');
                $problems[] = new RowsProblem($problem->fault, $line ? 'last_line.copyright.links' : "{$part}.{$problem->path}");
            }
        }
        if ($problems !== []) {
            throw new RowsRejected($problems);
        }

        if ($rows['header']->exists || $rows['footer']->exists) {
            $was = self::whoSaved($rows);
            app(ChromeVersions::class)->record($old['header'], $old['footer'], $was['by'], $was['platform'], $was['at']);
        }
        foreach ($changed as $part) {
            $rows[$part]->setAttribute('value', self::marked($next[$part]));
            $rows[$part]->save();
            app(ChromeRowUsage::class)->sync($rows[$part]);
        }
        SiteProfile::query()->first()?->touch();
        Audit::record('settings.chrome.changed', ['meta' => ['parts' => $changed, 'rows' => true]]);

        $warnings = [];
        foreach ($items as $part => $named) {
            array_push($warnings, ...self::warnings($part, $next[$part], $named, $shown, $public, $default));
        }

        return $warnings;
    }

    /**
     * The group of links beside the copyright, as an item that names one.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<string, array<array-key, mixed>>
     */
    private static function policies(array $value): array
    {
        $links = Cast::arr($value['copyright'] ?? null)['links'] ?? null;

        return $links === null ? [] : ['copyright.links' => ['t' => ItemType::Menu->value, 'pick' => $links]];
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  array<string, array<array-key, mixed>>  $items
     * @param  array<string, list<string>>  $groups
     * @param  list<string>  $languages
     * @return list<Warning>
     */
    private static function warnings(string $part, array $value, array $items, array $groups, array $languages, string $default): array
    {
        $phones = null;
        $hidden = self::hidden($part === 'header' ? ChromeRows::header($value, $default, $default) : ChromeRows::footer($value, $default, $default));
        $out = [];
        foreach ($items as $place => $item) {
            $at = (str_starts_with($place, 'copyright.') ? 'last_line' : $part).".{$place}";
            $pick = Cast::string($item['pick'] ?? null);
            if (in_array($item['id'] ?? null, $hidden, true)) {
                $out[] = ['code' => 'item_on_no_screen', 'at' => $at, 'languages' => []];
            }
            if (($missing = self::missing($item['text'] ?? null, $languages)) !== []) {
                $out[] = ['code' => 'words_missing', 'at' => "{$at}.text", 'languages' => $missing];
            }
            if ($pick !== '' && ($item['t'] ?? null) === ItemType::Menu->value) {
                $without = array_values(array_filter($languages, static fn (string $locale): bool => ! in_array($pick, $groups[$locale] ?? [], true)));
                if ($without !== []) {
                    $out[] = ['code' => 'group_missing', 'at' => $at, 'languages' => $without];
                }
            }
            if ($pick !== '' && ($item['t'] ?? null) === ItemType::Phone->value && ! in_array($pick, MorePhones::RESERVED_KEYS, true)) {
                $phones ??= array_column(MorePhones::from(SiteProfile::query()->first()?->getAttribute('more_phones')), 'key');
                if (! in_array($pick, $phones, true)) {
                    $out[] = ['code' => 'phone_gone', 'at' => $at, 'languages' => []];
                }
            }
        }
        foreach ($part === 'footer' ? ['copyright' => 'holder', 'credit' => 'label'] : [] as $key => $field) {
            if (($missing = self::missing(Cast::arr($value[$key] ?? null)[$field] ?? null, $languages)) !== []) {
                $out[] = ['code' => 'words_missing', 'at' => "last_line.{$key}.{$field}", 'languages' => $missing];
            }
        }

        return $out;
    }

    /** @return list<string> the ids of the items no screen shows */
    private static function hidden(?ChromeRows $drawn): array
    {
        $ids = [];
        foreach ([...($drawn->rows ?? []), ...array_filter([$drawn?->phoneRow], static fn (?ChromeRow $row): bool => $row !== null)] as $row) {
            foreach (array_merge(...$row->cells) as $item) {
                if (! RowOptions::meet($row->dev, $item->dev)) {
                    $ids[] = $item->id;
                }
            }
        }

        return $ids;
    }

    /**
     * @param  list<string>  $languages
     * @return list<string> those a text per language has no words in; none for one text for all
     */
    private static function missing(mixed $words, array $languages): array
    {
        return is_array($words) ? array_values(array_filter($languages, static fn (string $locale): bool => Cast::string($words[$locale] ?? null) === '')) : [];
    }

    /**
     * @param  array<string, mixed>  $checked
     * @param  array<array-key, mixed>  $given
     * @return list<Warning>
     *
     * @throws RowsRejected
     */
    private static function saveNotice(array $checked, array $given, string $seen): array
    {
        $texts = [];
        foreach (array_keys(Cast::arr($given['texts'] ?? null)) as $locale) {
            $texts[(string) $locale] = Cast::string(Cast::arr($checked['texts'] ?? null)[$locale] ?? null);
        }
        $on = is_bool($given['on'] ?? null) ? $given['on'] : null;
        try {
            $now = app(SetNoticeBar::class)->handle($on, $texts, array_diff_key($checked, ['on' => true, 'texts' => true]), $seen);
        } catch (RowsRejected $e) {
            throw $e->under('notice');
        }
        $locales = app(SiteLocale::class);
        $missing = $now['on'] ? self::missing($now['texts'], array_values(array_unique([$locales->default(), ...$locales->public()]))) : [];

        return $missing === [] ? [] : [['code' => 'words_missing', 'at' => 'notice.texts', 'languages' => $missing]];
    }

    /** @return array{by: int|null, platform: bool|null} the one at the keyboard; in a support session the platform's staff, whoever they stand for */
    private static function whoSaves(): array
    {
        $user = Auth::user();

        return $user instanceof User
            ? ['by' => $user->id, 'platform' => SitePersonName::actorFacts($user, app(CurrentSite::class)->id())['by_platform']]
            : ['by' => null, 'platform' => null];
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed> the value with the mark of who saves it now
     */
    private static function marked(array $value): array
    {
        return [...$value, self::SAVED_AS => [...self::whoSaves(), 'at' => now()->toIso8601String()]];
    }

    /**
     * Who saved what stands in the two settings now: the newer of their two saves. A setting's own mark says it,
     * whatever other screens saved into it since. One without a mark has a time (`updated_at`) but nobody: its
     * `updated_by` may be whoever last changed one switch of another screen, or a member a support session acted
     * as. A footer that is places only is another screen's save: it does not speak
     * for a header. Nobody, when the account marked is not one of this database.
     *
     * @param  array{header: SiteSetting, footer: SiteSetting}  $rows
     * @return array{by: int|null, platform: bool|null, at: Carbon|null}
     */
    private static function whoSaved(array $rows): array
    {
        $saves = [];
        foreach ($rows as $part => $row) {
            if (! $row->exists || ($part === 'footer' && $rows['header']->exists && ! StorefrontChrome::hasFooter($row->getAttribute('value')))) {
                continue;
            }
            $at = $row->getAttribute('updated_at');
            $save = ['by' => null, 'platform' => null, 'at' => $at instanceof Carbon ? $at : null, 'marked' => false];
            $mark = Cast::arr(Cast::arr($row->getAttribute('value'))[self::SAVED_AS] ?? null);
            if (array_key_exists('by', $mark)) {
                $save = [
                    'by' => is_int($mark['by']) ? $mark['by'] : null, 'platform' => is_bool($mark['platform'] ?? null) ? $mark['platform'] : null,
                    'at' => self::time($mark['at'] ?? null) ?? $save['at'], 'marked' => true,
                ];
            }
            $saves[] = $save;
        }
        usort($saves, static fn (array $a, array $b): int => [$b['at'], $b['marked']] <=> [$a['at'], $a['marked']]);
        $last = $saves[0] ?? ['by' => null, 'platform' => null, 'at' => null, 'marked' => false];
        $known = $last['by'] === null || User::query()->whereKey($last['by'])->exists();

        return ['by' => $known ? $last['by'] : null, 'platform' => $last['platform'], 'at' => $last['at']];
    }

    /** The time of a mark, null when it cannot be read. */
    private static function time(mixed $at): ?Carbon
    {
        return is_string($at) && Carbon::hasFormat($at, DateTimeInterface::ATOM) ? Carbon::createFromFormat(DateTimeInterface::ATOM, $at)?->utc() : null;
    }

    /** @return array<array-key, mixed> the setting's value without the mark of who saved it */
    private static function stored(SiteSetting $row): array
    {
        return self::unmarked(Cast::arr($row->getAttribute('value')));
    }

    /**
     * A header or footer value without the mark of who saved it: for whatever compares it, or writes over it in nobody's name.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    public static function unmarked(array $value): array
    {
        return array_diff_key($value, [self::SAVED_AS => true]);
    }

    /**
     * @param  array<array-key, mixed>  $value
     *
     * @throws SettingsChangeRejected
     */
    private static function refuseRows(array $value, string $part): void
    {
        if (isset($value['rows_version'])) {
            throw new SettingsChangeRejected('rows_saved', $part);
        }
    }

    /** The setting's row, locked until the save ends; a new one where there is none. */
    public static function row(string $key): SiteSetting
    {
        return SiteSetting::query()->where('group_name', 'storefront')->where('key', $key)->lockForUpdate()->first()
            ?? new SiteSetting(['group_name' => 'storefront', 'key' => $key]);
    }

    /**
     * Whether anything differed, and so was written.
     *
     * @param  array<array-key, mixed>  $old
     * @param  array<array-key, mixed>  $next
     * @param  bool  $marked  whether this is a save of the header or footer itself, which says whose they are
     */
    public static function save(SiteSetting $row, array $old, array $next, bool $marked = false): bool
    {
        if (self::sorted($next) === self::sorted($old)) {
            return false;
        }
        $row->setAttribute('value', $marked ? self::marked($next) : $next);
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
