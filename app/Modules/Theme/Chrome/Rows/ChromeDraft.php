<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Tenancy\Support\AppLinks;
use App\Modules\Tenancy\Support\MainPhone;
use App\Modules\Tenancy\Support\MorePhones;
use App\Modules\Theme\Chrome\StorefrontChrome;

/**
 * A header and footer somebody is still working on, before anything is saved: the rows, the last line, the
 * notice, the company's contact lines changed beside them and the two choices of the phone menu. A part that
 * is not in it (null, []) is the website's own. It comes from a browser, so nothing of it is trusted: each part
 * is read by RowsParser, which leaves out whatever is unknown or misplaced, and no other key of a setting can
 * be given. Who draws it lays it over the stored values with the …Value() methods; nothing here is ever saved.
 * Immutable and pure: no query, no request state.
 */
final readonly class ChromeDraft
{
    /** The longest draft read (bytes): every row full of words in several languages fits well under it. */
    public const int MAX_BYTES = 262_144;

    /** The place of the phone menu among the rows; no row can have this id. */
    public const string DRAWER = '_drawer';

    private const int DEPTH = 12;

    private const int MAX_CONTACT_TEXT = 500;

    /** The contact lines with words of their own in each language. */
    private const array CONTACT_TEXTS = ['phone_label', 'address_line', 'description'];

    /** A save of any of these writes the main number too, as phone and hotline: a website that had one of the two has both from then on. */
    private const array SAVED_WITH_NUMBER = ['phone' => true, 'email' => true, 'address_line' => true, 'description' => true];

    /**
     * @param  array<string, mixed>|null  $header  what RowsParser::header() made of it
     * @param  array<string, mixed>|null  $footer  what RowsParser::footer() made of it, and `columns_fallback`
     * @param  array<string, mixed>|null  $lastLine  copyright and credit, those that were given
     * @param  array<string, mixed>|null  $notice  as given: a language that is not named keeps its stored words
     * @param  array<string, mixed>  $contact  the changed fields, '' = emptied
     * @param  array<string, bool|string>  $menu  drawer_products and drawer_accent
     */
    private function __construct(
        public string $default,
        public ?array $header,
        public ?array $footer,
        public ?array $lastLine,
        public ?array $notice,
        public array $contact,
        public array $menu,
    ) {}

    /** @return self|null null = too long, not JSON, or not a draft */
    public static function fromJson(string $json, string $default): ?self
    {
        $raw = strlen($json) > self::MAX_BYTES ? null : json_decode($json, true, self::DEPTH);

        return is_array($raw) ? self::of($raw, $default) : null;
    }

    /**
     * @param  array<array-key, mixed>  $raw  header, footer, last_line, notice, contact and menu, each optional
     * @return self|null null = a part is not written the way that part is
     */
    public static function of(array $raw, string $default): ?self
    {
        $raw = array_filter($raw, static fn (mixed $part): bool => $part !== []);
        foreach (['header', 'footer', 'last_line', 'notice', 'contact', 'menu'] as $part) {
            $value = $raw[$part] ?? null;
            if ($value !== null && ! (in_array($part, RowSources::SETTINGS, true) ? ChromeRows::saved($value) : is_array($value))) {
                return null;
            }
        }
        $footer = isset($raw['footer']) ? Cast::arr($raw['footer']) : null;
        $line = isset($raw['last_line']) ? Cast::arr($raw['last_line']) : null;

        return new self(
            $default,
            isset($raw['header']) ? RowsParser::header(Cast::arr($raw['header']), $default)['value'] : null,
            $footer === null ? null : RowsParser::footer($footer, $default)['value'] + (($footer['columns_fallback'] ?? null) === 'primary' ? ['columns_fallback' => 'primary'] : []),
            // the year is checked when it is saved; a later one is simply not printed
            $line === null ? null : array_intersect_key(RowsParser::copyright($line, $default, 9999)['value'], $line),
            // a notice with nothing a notice has is the website's own, as an empty one is
            isset($raw['notice']) ? (self::named(Cast::arr($raw['notice']), ['on', 'texts', 'until', 'do', 'bg']) ?: null) : null,
            self::contact(Cast::arr($raw['contact'] ?? null)),
            self::menu(Cast::arr($raw['menu'] ?? null)),
        );
    }

    /**
     * The same draft with other rows in one part.
     *
     * @param  'header'|'footer'  $part
     * @param  array<string, mixed>  $value
     */
    public function with(string $part, array $value): self
    {
        return $part === 'header'
            ? new self($this->default, $value, $this->footer, $this->lastLine, $this->notice, $this->contact, $this->menu)
            : new self($this->default, $this->header, $value, $this->lastLine, $this->notice, $this->contact, $this->menu);
    }

    /** @return array<string, array<string, mixed>> what of() reads the same draft from */
    public function toArray(): array
    {
        return array_filter(
            ['header' => $this->header, 'footer' => $this->footer, 'last_line' => $this->lastLine, 'notice' => $this->notice, 'contact' => $this->contact ?: null, 'menu' => $this->menu ?: null],
            static fn (?array $part): bool => $part !== null,
        );
    }

    /** `storefront.header` as it would be with the draft in it. */
    public function headerValue(mixed $stored): mixed
    {
        // a website without a header of its own does not get one from the choices of a phone menu
        return $this->header === null && ! is_array($stored) ? $stored : [...Cast::arr($stored), ...$this->header ?? [], ...$this->menu];
    }

    /** `storefront.footer` as it would be: the last line counts only for a footer that is or becomes rows. */
    public function footerValue(mixed $stored): mixed
    {
        $footer = [...Cast::arr($stored), ...$this->footer ?? []];
        if ($this->footer !== null) {
            unset($footer[StorefrontChrome::PLACES_ONLY]);
            if (! StorefrontChrome::hasFooter($stored)) {
                $footer['columns_fallback'] = 'primary';
            }
        }
        $line = $this->footer !== null || ChromeRows::saved($stored) ? $this->lastLine : null;

        return $this->footer === null && $line === null ? $stored : [...$footer, ...$line ?? []];
    }

    /** `storefront.notice` as it would be: the switch and a language's words stay as stored where they are not given. */
    public function noticeValue(mixed $stored): mixed
    {
        if ($this->notice === null) {
            return $stored;
        }

        $stored = Cast::arr($stored);

        return RowsParser::notice([
            ...$this->notice,
            'on' => is_bool($this->notice['on'] ?? null) ? $this->notice['on'] : ($stored['on'] ?? null) === true,
            'texts' => [...Cast::arr($stored['texts'] ?? null), ...Cast::arr($this->notice['texts'] ?? null)],
        ], $this->default)['value'];
    }

    /**
     * The business identity (SiteIdentity::for) as it would be in this language.
     *
     * @param  array<string, mixed>|null  $brand
     * @param  array<string, mixed>|null  $inDefault  the same in the default language: words that are equal to it are taken from it
     * @return array<string, mixed>|null
     */
    public function identity(?array $brand, string $locale, ?array $inDefault = null): ?array
    {
        if ($this->contact === []) {
            return $brand;
        }
        $changed = array_intersect_key($this->contact, ['phone' => true, 'email' => true]);
        if (array_intersect_key($this->contact, self::SAVED_WITH_NUMBER) !== []) {
            $shown = static fn (string $field): string => trim(Cast::string($brand[$field] ?? null));
            $changed['phone'] ??= $shown('phone') !== '' ? $shown('phone') : $shown('hotline');
            $changed['hotline'] = MainPhone::hotline($shown('phone'), $shown('hotline'), Cast::string($changed['phone'])) ?? '';
        }
        foreach (self::CONTACT_TEXTS as $field) {
            $words = Cast::arr($this->contact[$field] ?? null);
            $shared = $locale !== $this->default && ($brand[$field] ?? null) === ($inDefault[$field] ?? null);
            $text = $words[$locale] ?? ($shared ? $words[$this->default] ?? null : null);
            if ($text !== null) {
                $changed[$field] = $text === '' && $locale !== $this->default ? $words[$this->default] ?? $inDefault[$field] ?? '' : $text;
            }
        }
        if (isset($this->contact['more_phones'])) {
            $changed['more_phones'] = MorePhones::in($this->contact['more_phones'], $locale, $this->default);
        }
        $apps = array_intersect_key($this->contact, ['app_store' => true, 'google_play' => true]);
        if ($apps !== []) {
            $changed['apps'] = array_filter([...Cast::arr($brand['apps'] ?? null), ...$apps]);
        }
        $next = [...$brand ?? [], ...$changed];
        if (isset($changed['address_line'])) {
            $next['address'] = implode(', ', array_filter([$next['address_line'], $next['ward'] ?? null, $next['province'] ?? null], static fn (mixed $part): bool => is_string($part) && trim($part) !== ''));
        }

        // emptied fields are as missing as those never filled in
        return array_filter($next, static fn (mixed $value, string $field): bool => $value !== '' && $value !== [] || ! array_key_exists($field, [...$changed, 'address' => true]), ARRAY_FILTER_USE_BOTH) ?: null;
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array<string, mixed>
     */
    private static function contact(array $raw): array
    {
        $out = [];
        foreach (['phone', 'email'] as $field) {
            if (is_string($raw[$field] ?? null)) {
                $out[$field] = PlainText::singleLine(mb_substr($raw[$field], 0, self::MAX_CONTACT_TEXT));
            }
        }
        foreach (['app_store', 'google_play'] as $store) {
            if (is_string($raw[$store] ?? null)) {
                $out[$store] = AppLinks::link($raw[$store], $store) ?? '';
            }
        }
        foreach (self::CONTACT_TEXTS as $field) {
            $texts = [];
            foreach (array_slice(Cast::arr($raw[$field] ?? null), 0, RowOptions::LANGUAGES, true) as $locale => $text) {
                if (is_string($text) && preg_match(RowOptions::LOCALE_PATTERN, (string) $locale) === 1) {
                    // no control character, and none that turns the direction of the words after it
                    $text = trim((string) preg_replace('/(?!\n)\p{Cc}|[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', PlainText::breaks(mb_substr($text, 0, self::MAX_CONTACT_TEXT))));
                    $texts[$locale] = PlainText::hasVisible($text) ? $text : '';
                }
            }
            if ($texts !== []) {
                $out[$field] = $texts;
            }
        }
        if (is_array($raw['more_phones'] ?? null)) {
            $out['more_phones'] = array_slice(array_values($raw['more_phones']), 0, MorePhones::MAX);
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array<string, bool|string>
     */
    private static function menu(array $raw): array
    {
        $out = [];
        if (is_bool($raw['drawer_products'] ?? null)) {
            $out['drawer_products'] = $raw['drawer_products'];
        }
        if (is_string($raw['drawer_accent'] ?? null) && in_array($raw['drawer_accent'], StorefrontChrome::DRAWER_ACCENTS, true)) {
            $out['drawer_accent'] = $raw['drawer_accent'];
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private static function named(array $raw, array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $raw)) {
                $out[$field] = $raw[$field];
            }
        }

        return $out;
    }
}
