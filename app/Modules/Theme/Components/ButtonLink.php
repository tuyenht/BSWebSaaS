<?php

declare(strict_types=1);

namespace App\Modules\Theme\Components;

use App\Modules\Shared\Support\BuilderPreview;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Tenancy\Context\OwnHosts;
use App\Modules\Theme\Chrome\FloatingContact;
use Closure;

/**
 * What a block button does when pressed ("Khi bấm nút"). A url prop the schema marks `action`
 * (its value names the prop holding the button's label) is a button link: next to it, under
 * `<prop>_do`, the editor stores one typed value {k, …}:
 *   page   {page: entry ulid}            — resolved to the entry's current address at render, so a
 *                                           renamed slug never breaks the button
 *   url    {url: http(s) address, blank: open in a new tab (default yes)}
 *   anchor {anchor: a block's anchor on the same page}
 *   tel    {phone}                       — tel: from the number (FloatingContact's phone rules)
 *   zalo   {phone: a number or a zalo.me link} — zalo.me (FloatingContact's Zalo rules)
 *   mail   {email, subject?}             — mailto:, the subject encoded
 *   file   {media: a media ulid}         — a document of the site's library, resolved at render; a
 *                                           filled `file` (a storage key) is refused, a blank one is
 *                                           let through and names nothing
 * An older body holds a plain address in the prop itself; it keeps working (legacy()). Every
 * button template reads its link through of(): one resolver, and a value that does not resolve
 * gives no link (never `#` or the raw text). A blank required field is allowed at save (the
 * button then has no link); a filled one that is not valid is refused (problem()).
 */
final class ButtonLink
{
    /** Suffix of the prop that holds a button's typed value. */
    public const string SUFFIX = '_do';

    /** The kinds, in the order the editor lists them. */
    public const array KINDS = ['page', 'url', 'anchor', 'tel', 'zalo', 'mail', 'file'];

    /** The library files a "Tải tệp" button may offer (Media::MIME_EXT_LABELS: PDF, Word, Excel). */
    public const array DOCUMENT_MIMES = [
        'application/pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /** Longest mail subject kept. */
    public const int SUBJECT_MAX = 150;

    /**
     * Where the renderer puts a page's or a file's resolved address inside the value. Never
     * stored: problem() refuses a field the kind does not name.
     */
    public const string RESOLVED = 'href';

    /** A ulid as the editor stores it (an entry's or a media row's). */
    public const string ULID_PATTERN = '/\A[0-9A-HJKMNP-TV-Z]{26}\z/i';

    /** The fields each kind holds besides `k`. */
    private const array FIELDS = [
        'page' => ['page'],
        'url' => ['url', 'blank'],
        'anchor' => ['anchor'],
        'tel' => ['phone'],
        'zalo' => ['phone'],
        'mail' => ['email', 'subject'],
        'file' => ['media', 'file'],
    ];

    /** The address a button with no link has in the page builder's frame (unset()). */
    public const string UNSET = '#pb-nolink';

    /** The address there of one that was given a link which does not open: its page is not open to visitors, its file is gone… */
    public const string CLOSED = '#pb-badlink';

    /** The label prop of a button link spec, or null when the spec is not one. */
    public static function labelProp(mixed $spec): ?string
    {
        return is_array($spec) && ($spec['type'] ?? null) === 'url' && is_string($spec['action'] ?? null) ? $spec['action'] : null;
    }

    /**
     * Why a stored value cannot be saved, or null when it can: 'kind' (not an object of a known
     * kind, or a field the kind does not hold) or the kind whose filled value is not valid.
     */
    public static function problem(mixed $do): ?string
    {
        if (! is_array($do) || ! is_string($do['k'] ?? null) || ! isset(self::FIELDS[$do['k']])) {
            return 'kind';
        }
        $kind = $do['k'];
        foreach (array_keys($do) as $field) {
            if ($field !== 'k' && ! in_array($field, self::FIELDS[$kind], true)) {
                return 'kind';
            }
        }
        foreach (self::FIELDS[$kind] as $field) {
            $value = $do[$field] ?? null;
            if ($value !== null && ! ($field === 'blank' ? is_bool($value) : is_string($value))) {
                return $kind;
            }
        }

        $text = static fn (string $field): string => is_string($do[$field] ?? null) ? $do[$field] : '';
        $filled = static fn (string $field): bool => trim($text($field)) !== '';
        $valid = match ($kind) {
            'page' => ! $filled('page') || preg_match(self::ULID_PATTERN, $text('page')) === 1,
            'url' => ! $filled('url') || self::external($text('url')) !== null,
            'anchor' => ! $filled('anchor') || self::anchor($text('anchor')) !== null,
            'tel' => ! $filled('phone') || self::tel($text('phone')) !== null,
            'zalo' => ! $filled('phone') || self::zalo($text('phone')) !== null,
            'mail' => (! $filled('email') || self::mail($text('email'), null) !== null)
                && mb_strlen($text('subject')) <= self::SUBJECT_MAX
                && preg_match('/\p{C}/u', $text('subject')) !== 1,
            // a file is named by its row only, never by its key
            default => ! $filled('file') && (! $filled('media') || preg_match(self::ULID_PATTERN, $text('media')) === 1),
        };

        return $valid ? null : $kind;
    }

    /**
     * Whether a stored value names where the button goes: a known kind, its own field filled and valid. The
     * page or the file it names is looked up when the button is drawn, not here.
     */
    public static function isSet(mixed $do): bool
    {
        $field = is_array($do) && is_string($do['k'] ?? null) ? (self::FIELDS[$do['k']][0] ?? null) : null;

        return $field !== null && is_string($do[$field] ?? null) && trim($do[$field]) !== '' && self::problem($do) === null;
    }

    /**
     * The link a button opens: href, whether it opens in a new tab, whether it is a download. Null
     * when there is none — no label-only `#`, no raw text.
     *
     * @param  array<array-key, mixed>  $props
     * @return array{href: string, blank: bool, download: bool}|null
     */
    public static function of(array $props, string $key): ?array
    {
        $do = $props[$key.self::SUFFIX] ?? null;
        if (is_array($do)) {
            return self::fromValue($do) ?? self::unset($props, $key);
        }

        $href = self::legacy($props[$key] ?? null);

        return $href === null ? self::unset($props, $key) : ['href' => $href, 'blank' => false, 'download' => false];
    }

    /**
     * In the page builder's frame only, the link of a button of the page's own blocks that has its words and leads nowhere:
     * the button is drawn there, marked as one with no link yet or as one whose link does not open (sf-builder-bridge.js),
     * so it can be found and mended. A visitor's page never draws it. Only for a button's own words (`cta_label` of `cta_url`, a tile's `label`): a card or a logo is drawn without a link anyway.
     *
     * @param  array<array-key, mixed>  $props
     * @return array{href: string, blank: bool, download: bool}|null
     */
    public static function unset(array $props, string $key): ?array
    {
        $words = $props[str_ends_with($key, '_url') ? substr($key, 0, -4).'_label' : 'label'] ?? null;
        $drawn = is_string($words) && trim($words) !== '' && ($props['kind'] ?? 'button') === 'button' && BuilderPreview::ownPart();

        return $drawn ? ['href' => self::filled($props, $key) ? self::CLOSED : self::UNSET, 'blank' => false, 'download' => false] : null;
    }

    /**
     * Whether a link was given for the button at $key, one that works or not: its kind's own field holds something, or an
     * older address stands there.
     *
     * @param  array<array-key, mixed>  $props
     */
    private static function filled(array $props, string $key): bool
    {
        $do = $props[$key.self::SUFFIX] ?? null;
        $kind = is_array($do) && is_string($do['k'] ?? null) ? $do['k'] : '';
        $values = is_array($do)
            ? array_map(static fn (string $field): mixed => $do[$field] ?? null, array_diff(self::FIELDS[$kind] ?? [], ['blank', 'subject']))
            : [$props[$key] ?? null];

        return array_any($values, static fn (mixed $value): bool => is_string($value) && trim($value) !== '');
    }

    /**
     * A list block's plain "view all" address that SafeLink::href refuses and the button still opens: a
     * part of the page, a phone or a mail, drawn as legacy() draws it for every button. Null for any other, and
     * for a bare `#`, which leads nowhere.
     */
    public static function viewAllDirect(mixed $raw): ?string
    {
        $value = is_string($raw) ? trim($raw) : '';

        // a part of the page is never an address of one of the site's hostnames: no need to look them up
        return match (true) {
            $value === '#' => null,
            str_starts_with($value, '#') => SafeLink::plain($value),
            preg_match('/\A(tel|mailto):/i', $value) === 1 => self::legacy($value),
            default => null,
        };
    }

    /**
     * @param  array<array-key, mixed>  $do
     * @return array{href: string, blank: bool, download: bool}|null
     */
    public static function fromValue(array $do): ?array
    {
        $resolved = $do[self::RESOLVED] ?? null;
        unset($do[self::RESOLVED]);
        if (self::problem($do) !== null) {
            return null;
        }

        $kind = $do['k'];
        $text = static fn (string $field): string => is_string($do[$field] ?? null) ? $do[$field] : '';
        $href = match ($kind) {
            'page' => is_string($resolved) && SafeLink::isSitePath($resolved) ? $resolved : null,
            'file' => is_string($resolved) ? SafeLink::href($resolved) : null,
            'url' => self::own(self::external($text('url'))),
            'anchor' => self::anchor($text('anchor')),
            'tel' => self::tel($text('phone')),
            'zalo' => self::zalo($text('phone')),
            default => self::mail($text('email'), $text('subject')),
        };

        return $href === null ? null : [
            'href' => $href,
            'blank' => $kind === 'url' && ($do['blank'] ?? true) !== false,
            'download' => $kind === 'file',
        ];
    }

    /**
     * An older plain address, drawn as the templates drew it before typed values: anything
     * SafeLink::plain lets through (a relative path, `www.…`, `#anchor`, `sms:`…). A `tel:` is
     * rebuilt from its digits when it has them; a `mailto:` keeps only a valid address (no `?`, `&`,
     * `%` before the `@`) and its subject, or gives no link.
     */
    public static function legacy(mixed $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        $value = trim($raw);
        $lower = strtolower($value);

        if (str_starts_with($lower, 'tel:')) {
            $tel = SafeLink::tel(rawurldecode(substr($value, 4)));
            if ($tel !== null) {
                return $tel;
            }
        }
        if (str_starts_with($lower, 'mailto:')) {
            [$address, $query] = array_pad(explode('?', substr($value, 7), 2), 2, '');
            parse_str($query, $fields);

            return self::mail(rawurldecode($address), is_string($fields['subject'] ?? null) ? $fields['subject'] : null);
        }

        return self::own(SafeLink::plain($value));
    }

    /**
     * The kind the editor sorts an older plain address into, with its value (the page kind holds the
     * address as `path`, to be matched against the site's pages), as the design's picker reads it.
     *
     * @return array<string, string|bool>
     */
    public static function sortLegacy(string $raw): array
    {
        $value = trim($raw);
        $lower = strtolower($value);

        return match (true) {
            $value === '' => ['k' => 'page'],
            str_starts_with($lower, 'tel:') => ['k' => 'tel', 'phone' => rawurldecode(substr($value, 4))],
            str_starts_with($lower, 'mailto:') => self::sortMail(substr($value, 7)),
            preg_match('~\Ahttps?://(www\.)?zalo\.me/~i', $value) === 1 => ['k' => 'zalo', 'phone' => $value],
            $value[0] === '#' => ['k' => 'anchor', 'anchor' => substr($value, 1)],
            $value[0] === '/' && ! str_starts_with($value, '//') => ['k' => 'page', 'path' => $value],
            default => ['k' => 'url', 'url' => $value, 'blank' => true],
        };
    }

    /**
     * The page ulids and file ulids (`media`) the page's button links name, for one lookup each.
     *
     * @param  array<array-key, mixed>  $props
     * @param  array<array-key, mixed>  $schema
     * @return array{pages: list<string>, media: list<string>}
     */
    public static function refs(array $props, array $schema): array
    {
        $refs = ['pages' => [], 'media' => []];
        self::walk($props, $schema, function (array $do) use (&$refs): array {
            $kind = $do['k'] ?? null;
            $page = $do['page'] ?? null;
            if ($kind === 'page' && is_string($page) && $page !== '') {
                $refs['pages'][] = $page;
            }
            $file = $kind === 'file' ? self::fileRef($do) : null;
            if ($file !== null) {
                $refs['media'][] = $file;
            }

            return $do;
        });

        return array_map(static fn (array $list): array => array_values(array_unique($list)), $refs);
    }

    /**
     * The upper-case row ulid of the library file a stored file value names, null when it names none.
     *
     * @param  array<array-key, mixed>  $do
     */
    public static function fileRef(array $do): ?string
    {
        $media = is_string($do['media'] ?? null) ? strtoupper(trim($do['media'])) : '';

        return $media !== '' ? $media : null;
    }

    /**
     * $props with every page and file button given its resolved address (or none), from the page's
     * one lookup; any address already in the value is dropped first.
     *
     * @param  array<array-key, mixed>  $props
     * @param  array<array-key, mixed>  $schema
     * @param  array<string, string>  $pages  entry ulid => public path
     * @param  array<string, string>  $media  upper-case media ulid => file address
     * @return array<array-key, mixed>
     */
    public static function resolve(array $props, array $schema, array $pages, array $media = []): array
    {
        return self::walk($props, $schema, static function (array $do) use ($pages, $media): array {
            unset($do[self::RESOLVED]);
            $kind = $do['k'] ?? null;
            $found = null;
            if ($kind === 'page') {
                $ref = $do['page'] ?? null;
                $found = is_string($ref) ? ($pages[$ref] ?? null) : null;
            } elseif ($kind === 'file') {
                $ref = self::fileRef($do);
                $found = $ref !== null ? ($media[$ref] ?? null) : null;
            }
            if ($found !== null) {
                $do[self::RESOLVED] = $found;
            }

            return $do;
        });
    }

    /**
     * Apply $fn to every stored button value, through lists of objects like the other schema walks.
     *
     * @param  array<array-key, mixed>  $props
     * @param  array<array-key, mixed>  $schema
     * @param  Closure(array<array-key, mixed>): array<array-key, mixed>  $fn
     * @param  (Closure(string): string)|null  $older  for the plain address of a button saved before the button values
     * @return array<array-key, mixed>
     */
    public static function walk(array $props, array $schema, Closure $fn, ?Closure $older = null): array
    {
        foreach ($schema as $prop => $spec) {
            if (self::labelProp($spec) !== null) {
                $key = $prop.self::SUFFIX;
                if (is_array($props[$key] ?? null)) {
                    $props[$key] = $fn($props[$key]);
                } elseif ($older !== null && is_string($props[$prop] ?? null)) {
                    $props[$prop] = $older($props[$prop]);
                }

                continue;
            }

            $of = is_array($spec) && ($spec['type'] ?? null) === 'list' ? ($spec['of'] ?? null) : null;
            if (! is_array($of) || isset($of['type']) || ! is_array($props[$prop] ?? null)) {
                continue;
            }
            $items = $props[$prop];
            foreach ($items as $i => $item) {
                if (is_array($item)) {
                    $items[$i] = self::walk($item, $of, $fn, $older);
                }
            }
            $props[$prop] = $items;
        }

        return $props;
    }

    /** An http(s) address on another site; a path of this site belongs to the page kind. */
    public static function external(string $url): ?string
    {
        $url = trim($url);

        return str_starts_with($url, '/') ? null : SafeLink::href($url);
    }

    /** An address on one of the site's own hostnames as a path on the site (OwnHosts); anything else as it is. */
    private static function own(?string $href): ?string
    {
        return $href === null ? null : app(OwnHosts::class)->relative($href);
    }

    /** `#anchor` for a valid block anchor. */
    public static function anchor(string $anchor): ?string
    {
        return preg_match(StyleProps::ANCHOR_PATTERN, $anchor) === 1 ? '#'.$anchor : null;
    }

    /**
     * The first phone number of a typed text, which may hold two, a label, a name, an extension or opening
     * hours. A number of Vietnam is known by its length: a mobile 0 and nine digits, a landline 02 and nine,
     * 1800/1900 and six or four; its digits may stand apart. A text that begins with a number of another
     * country gives that one, and any other number ends at «/ , ; |». Nothing known: the text as it is.
     */
    public static function firstNumber(string $text): string
    {
        if (strlen($text) > 400) {
            return $text; // no phone field is this long
        }
        $apart = '[\s.,/()\-–—]*';
        $close = '[\s.()\-–—]*';
        $rest = "(?:2(?:{$apart}\\d){9}|[3-9](?:{$apart}\\d){8})(?!\\d)";
        $known = "(?:(?:\\+|00){$apart})?8{$apart}4{$apart}(?:0{$apart})?{$rest}|0{$apart}{$rest}"
            // six digits by themselves, not two of them from the hours after an eight-digit number
            .'|1[89]00(?:(?:\s*[-–—]\s*\d\d){3}|(?:(?:[\s.]*|[-–—])\d){6})(?!\d|\s*(?:/\s*7(?!\d)|:\d|h(?!\p{L})))'
            ."|1[89]00(?:{$close}\\d){4}(?!\\d)";

        foreach ([
            "\\A[^+\\d]*((?:\\+|00)(?!{$apart}8{$apart}4)\\d(?:{$close}\\d){7,14})(?!\\d)",
            "(?<![\\d+])(?<!\\d\\d[\s.])({$known})",
            "\\A[^\\d]*(\\d(?:{$close}\\d){7,}(?=[^\\d/,;|]*[/,;|]))",
        ] as $number) {
            if (preg_match("~{$number}~u", $text, $found) === 1) {
                return $found[1];
            }
        }

        return $text;
    }

    public static function tel(string $phone): ?string
    {
        $clean = FloatingContact::clean('phone', $phone);

        return $clean === null ? null : FloatingContact::href('phone', $clean);
    }

    public static function zalo(string $phone): ?string
    {
        $clean = FloatingContact::clean('zalo', $phone);

        return $clean === null ? null : FloatingContact::href('zalo', $clean);
    }

    /** mailto: for a valid address, the subject (if any) percent-encoded. */
    public static function mail(string $email, ?string $subject): ?string
    {
        $link = SafeLink::mailto($email);
        if ($link === null) {
            return null;
        }
        $subject = trim((string) $subject);
        if ($subject === '' || mb_strlen($subject) > self::SUBJECT_MAX || preg_match('/\p{C}/u', $subject) === 1) {
            return $link;
        }

        return $link.'?subject='.rawurlencode($subject);
    }

    /**
     * @return array<string, string>
     */
    private static function sortMail(string $rest): array
    {
        [$address, $query] = array_pad(explode('?', $rest, 2), 2, '');
        parse_str($query, $fields);

        return ['k' => 'mail', 'email' => rawurldecode($address), 'subject' => is_string($fields['subject'] ?? null) ? $fields['subject'] : ''];
    }
}
