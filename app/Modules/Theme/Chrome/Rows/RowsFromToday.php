<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Shared\Support\ScriptSigns;
use App\Modules\Theme\Chrome\StorefrontChrome;
use App\Modules\Theme\Components\ButtonLink;
use IntlBreakIterator;

/**
 * The header and footer of a website that has saved no rows, written as the rows that look most like
 * them. What the rows cannot say, or say a little differently, is named in `changes`, each with what was
 * stored there, so that a screen can tell the website before it first saves rows; nothing is cut or left
 * out without one. The rows pass RowsCheck as they are, whatever was stored, and the same website always
 * gets the same ones. What today's header and footer show is asked of StorefrontChrome, which prints them.
 *
 * The keys of the old values stay beside the rows when they are saved: `search` and the `drawer_*` keys,
 * the places, the licence's issuer and `columns_menu_region` are still read. Two keys of the footer are the
 * writer's to see to, or the links of the main menu show nowhere: it must store the `columns_fallback` that
 * `footer` holds beside its rows when the group `g1` stands for those links, and it must remove
 * `places_only` (StorefrontChrome::PLACES_ONLY), which says that the website has no footer of its own.
 * Pure: reads and writes nothing by itself.
 *
 * @phpstan-type Change array{code: string, at: string, was: mixed}
 */
final class RowsFromToday
{
    /** Every code `changes` may hold, and what it says. */
    public const array CHANGES = [
        'language_left_out' => 'Words kept under something that is no language, past the most languages a text may have, or in a language the website does not show and that kept the others from fitting.',
        'words_tidied' => 'Line breaks, spaces, invisible marks or an empty language of a text are not kept: it reads the same.',
        'not_words' => 'Something stored in the place of words that is no text.',
        'header_phone_menu' => 'On a phone the links of the plain header move into the phone menu.',
        'main_phone' => 'The number shown is the hotline, where the other phone number stood, or none.',
        'quote_button' => 'The quote button goes: there is no contact page for it to open.',
        'top_bar_colour' => 'The top bar is as dark as the bar under it, no longer a little lighter.',
        'top_bar_wide' => 'An item shown from a tablet or a part of it up is now shown on computers.',
        'top_bar_gap' => 'An item hidden at some widths is now shown at every width.',
        'top_bar_fixed' => 'The words hold the number or address of today, which no longer follows the company information.',
        'top_bar_no_call' => 'The number cannot be called from a link: its words are shown alone.',
        'top_bar_icon' => 'The small picture before the item is no longer shown.',
        'top_bar_unused' => 'Words, a number or an address stored with the item that it does not show today: the company information stands in their place.',
        'top_bar_address' => 'A link inside the website that is not one of its pages is kept as a whole web address.',
        'top_bar_not_shown' => 'An item that is not shown today either.',
        'top_bar_past_fourth' => 'An item after the four the top bar shows.',
        'top_bar_left_out' => 'An item that no row can hold: too long, without words in the default language, or a link that leads nowhere.',
        'footer_about_added' => 'The short description of the company, which the footer did not show, now stands in it.',
        'footer_about_left_out' => 'The introduction cannot stand in the footer whole in every language, or has no words in the default one.',
        'footer_tagline' => 'The tagline is no longer shown in the footer.',
        'footer_company_colour' => 'The part with the company information is as dark as the rest, no longer a little lighter.',
        'footer_groups_share' => 'More than four groups of links: some share a column.',
        'footer_groups_left_out' => 'Groups of links for which there is no room.',
        'footer_menu_area' => 'The groups of the footer menu, not shown until now, take the place of the links of the main menu.',
        'footer_more_places' => 'Places after the first six, which the footer left out, are shown.',
        'last_line' => 'A part of the last line that cannot be kept as it was.',
        'notice_language' => 'The notice is shown in the words of the default language where it has none.',
        'notice_cut' => 'The notice is longer than a notice may be.',
    ];

    /** The footer's columns of links beside the first one. */
    private const int LINK_COLUMNS = 4;

    /**
     * Where a sentence ends. A full stop counts after a small letter, a word of a script without capitals,
     * two digits or a closing mark, so that «TP.» and «1.» end none; the marks of Chinese, Japanese, Arabic,
     * Hindi, Khmer and Ethiopic end one without a space after them too.
     */
    private const string SENTENCE_END = '~(?<=\p{Ll}\.|[\p{Ll}\p{Lo}\p{M}][\p{Lo}\p{M}]\.|\p{N}\p{N}\.|[)\]"”’»%]\.|[!?…]|[.!?…][)\]"”’»])(?=\s)|(?<=[。．｡！？؟۔।॥።។])(?![。．｡！？؟۔।॥።។!?…」』）)\]"”’»])|(?<=[。．｡！？؟۔।॥።។][」』）)\]"”’»])~u';

    /** A word that may end a sentence or only be short for something: capitals and a full stop, but for «TP.», which stands before the name of a city. */
    private const string MAY_END = '~(?<=\p{Lu}\p{Lu}\.)(?<!\bTP\.)\z~u';

    /** How bad it is to end a text between two words of a sentence; after a word that may end one it is 1, and at its end 0. */
    private const int MID_SENTENCE = 4;

    /** @var array<string, int> the number last given, by what the id starts with */
    private array $ids = [];

    /** @var list<Change> */
    private array $changes = [];

    /** Whether the footer's rows count on the links of the main menu standing in for a menu of its own. */
    private bool $mainLinks = false;

    /**
     * @param  list<string>  $menus
     * @param  array<string, array<string, mixed>>  $company
     * @param  array<string, string>  $pages
     * @param  array<string, string>  $quote
     */
    private function __construct(
        private readonly SiteFacts $site,
        private readonly array $menus,
        private readonly array $company,
        private readonly array $pages,
        private readonly string $address,
        private readonly array $quote,
    ) {}

    /**
     * `header` and the rows of `footer` are what RowsCheck gives back, `copyright` and `credit` each to be
     * stored whole. `footer` holds `columns_fallback` => `primary` too when its rows need it, which is no part of what RowsCheck reads.
     * In a change `at` is the place in the old values (header.top_bar.items.3), or only which of them it is
     * about, and `was` what stood there.
     *
     * @param  mixed  $header  the stored `storefront.header` value, null when there is none
     * @param  mixed  $footer  the stored `storefront.footer` value
     * @param  mixed  $notice  the stored `storefront.notice` value
     * @param  list<string>  $menus  the areas that have a menu with something in it (primary, handheld…); the groups of the footer's own are in $site
     * @param  int  $thisYear  the year it is where the website is
     * @param  array<string, array<string, mixed>>  $company  the company information in each public language, as the pages get it (SiteIdentity)
     * @param  array<string, string>  $pages  the ulid of the page a top-bar link opens, by the link's address as it is stored
     * @param  string  $address  the website's own address (https://example.com), for a link to what is no page
     * @param  array<string, string>  $quote  the words of the quote button per language (storefront.header_quote)
     * @return array{header: array<string, mixed>, footer: array<string, mixed>, copyright: array<array-key, mixed>, credit: array<array-key, mixed>, changes: list<Change>}
     */
    public static function of(mixed $header, mixed $footer, mixed $notice, SiteFacts $site, array $menus, int $thisYear, array $company = [], array $pages = [], string $address = '', array $quote = []): array
    {
        $today = new self($site, $menus, $company, $pages, rtrim($address, '/'), $quote);
        $rows = [
            'header' => RowsCheck::header(['rows_version' => RowOptions::VERSION, ...$today->header($header)], $site->default),
            'footer' => RowsCheck::footer(['rows_version' => RowOptions::VERSION, 'rows' => $today->footer($footer)], $site->default),
        ];
        if ($today->mainLinks) {
            $rows['footer']['columns_fallback'] = 'primary';
        }
        $line = $today->lastLine(Cast::arr($footer), $thisYear);
        $today->notice($notice);

        return [...$rows, 'copyright' => Cast::arr($line['copyright'] ?? null), 'credit' => Cast::arr($line['credit'] ?? null), 'changes' => $today->changes];
    }

    /** @return array{rows: list<array<string, mixed>>, phone_row: array<string, mixed>, drawer: array{items: list<array<string, mixed>>}} */
    private function header(mixed $raw): array
    {
        $now = StorefrontChrome::header($raw, $this->site->default, $this->site->default);
        $nav = in_array('primary', $this->menus, true) ? [$this->item('h', ItemType::Nav)] : [];
        if ($now === null || ! is_array($raw)) {
            return $this->plainHeader($nav);
        }

        $burger = $nav !== [] || in_array('handheld', $this->menus, true);
        $language = fn (): array => count($this->site->languages) > 1 ? [$this->item('h', ItemType::Language)] : [];
        $search = fn (): array => $this->site->search ? [$this->item('h', ItemType::Search)] : [];

        $rows = [];
        $left = $this->topBar($raw);
        $right = $language();
        if ($now['text_size'] && ! $burger) {
            $right[] = $this->item('h', ItemType::TextSize, ['dev' => 'phone']);   // it stands in the phone menu when there is one
        }
        if ($left !== [] || $right !== []) {
            $rows[] = $this->row('hr', [$left, [], $right]);
            $this->change('top_bar_colour', 'header');
        }

        $quote = $burger ? null : $this->quoteButton();
        $rows[] = $this->row('hr', [
            [$this->item('h', ItemType::Logo)],
            [],
            [...$nav, ...$search(), ...($burger ? [] : [$this->item('h', ItemType::Phone)]), ...($quote === null ? [] : [$quote])],
        ], ['sticky' => $now['sticky']]);

        $corner = $now['mobile_corner'];
        $phone = $burger
            ? [
                [$this->item('h', ItemType::Burger)],
                [$this->item('h', ItemType::Logo)],
                [...($corner === 'none' ? [] : $search()), ...($corner === 'call' ? [$this->item('h', ItemType::Phone)] : [])],
            ]
            : [
                [$this->item('h', ItemType::Logo)],
                [],
                [...$search(), $this->item('h', ItemType::Phone), ...($quote === null ? [] : [$this->item('h', ItemType::Button, ['ref' => $quote['id']])])],
            ];
        $this->hotline('header');

        return [
            'rows' => $rows,
            'phone_row' => ['id' => 'h-phone', 'bg' => 'dark', 'cells' => $phone],
            'drawer' => ['items' => $burger ? [
                ...$language(),
                ...($now['text_size'] ? [$this->item('h', ItemType::TextSize)] : []),
                $this->item('h', ItemType::Phone),
                $this->item('h', ItemType::Social),
            ] : []],
        ];
    }

    /**
     * The header of a website that has set none: dark, with the logo and the main menu, and it stays while
     * the page scrolls (.site-header). It has no phone menu of its own: on a phone its links stand in it.
     *
     * @param  list<array<string, mixed>>  $nav
     * @return array{rows: list<array<string, mixed>>, phone_row: array<string, mixed>, drawer: array{items: list<array<string, mixed>>}}
     */
    private function plainHeader(array $nav): array
    {
        if ($nav !== []) {
            $this->change('header_phone_menu', 'header');
        }
        $logo = [$this->item('h', ItemType::Logo)];

        return [
            'rows' => [$this->row('hr', [[$this->item('h', ItemType::Logo)], [], $nav], ['sticky' => true])],
            'phone_row' => ['id' => 'h-phone', 'bg' => 'dark', 'cells' => $nav === [] ? [$logo, [], []] : [[$this->item('h', ItemType::Burger)], $logo, []]],
            'drawer' => ['items' => []],
        ];
    }

    /**
     * The items of the top bar that are shown today, each as a row can hold it.
     *
     * @param  array<array-key, mixed>  $raw
     * @return list<array<string, mixed>>
     */
    private function topBar(array $raw): array
    {
        $out = [];
        $shown = 0;
        $kinds = [];
        foreach (Cast::arr(Cast::arr($raw['top_bar'] ?? null)['items'] ?? null) as $i => $stored) {
            $at = "header.top_bar.items.{$i}";
            $item = Cast::arr($stored);
            $read = $this->read($item, $this->site->default);
            if ($read === null) {
                $elsewhere = array_filter($this->site->languages, fn (string $locale): bool => $this->read($item, $locale) !== null);
                $this->change($elsewhere === [] ? 'top_bar_not_shown' : 'top_bar_left_out', $at, $stored);

                continue;
            }
            if (++$shown > StorefrontChrome::MAX_TOP_BAR_ITEMS) {
                $this->change('top_bar_past_fourth', $at, $stored);

                continue;
            }
            $first = ! isset($kinds[$read['kind']]);
            $kinds[$read['kind']] = true;

            $made = $read['kind'] === 'link' ? $this->ownLink($item, $at) : $this->contact($item, $read, $first, $at);
            if (! $this->fits($made['item'])) {
                $this->change('top_bar_left_out', $at, $stored);

                continue;
            }
            foreach ($made['changes'] as $code) {
                $this->change($code, $at, $stored);
            }
            $out[] = ['id' => $this->id('h'), ...$made['item'], ...$this->screens($read, $at, $stored)];
        }

        return $out;
    }

    /**
     * A phone, email or address of the top bar: the company's own item while it shows just that, else its
     * words, which call or write to the company's number or address when that is what they do today.
     *
     * @param  array<array-key, mixed>  $item
     * @param  array{kind: string, text: string, href: string|null, from: string, below: string|null, sync: bool|null}  $read
     * @return array{item: array<string, mixed>, changes: list<key-of<self::CHANGES>>}
     */
    private function contact(array $item, array $read, bool $first, string $at): array
    {
        $kind = $read['kind'];
        $wants = $read['sync'] ?? $first;
        $own = $wants ? $this->companyValue($kind, $this->site->default) : null;
        $stored = $this->words($item['text'] ?? null, "{$at}.text");
        $words = $this->printed([...$item, 'sync' => $wants ? $read['sync'] : false], $stored);

        if ($wants && array_filter($words, fn (string $text, string $locale): bool => $text !== $this->companyValue($kind, $locale), ARRAY_FILTER_USE_BOTH) === []) {
            $unused = array_filter($stored, fn (string $text, string $locale): bool => $text !== $this->companyValue($kind, $locale), ARRAY_FILTER_USE_BOTH) !== [];

            return ['item' => ['t' => $kind], 'changes' => $unused || self::holdsMore($item, $kind, $own) ? ['top_bar_unused'] : []];
        }

        $held = array_filter($words, fn (string $text, string $locale): bool => str_contains($text, $this->companyValue($kind, $locale) ?? $text), ARRAY_FILTER_USE_BOTH);
        $changes = $wants && $held !== [] ? ['top_bar_fixed'] : [];
        if ($kind === 'address') {
            return ['item' => ['t' => ItemType::Text->value, 'text' => $words], 'changes' => [...$changes, 'top_bar_icon']];
        }

        $number = $own ?? trim(Cast::string($item['value'] ?? null));
        $opens = $kind === 'phone' ? ButtonLink::tel($number) : ButtonLink::mail($number, null);
        if ($opens === null) {
            return ['item' => ['t' => ItemType::Text->value, 'text' => $words], 'changes' => [...$changes, ...($read['href'] === null && $own === null ? [] : ['top_bar_no_call']), 'top_bar_icon']];
        }
        if ($changes === [] && self::holdsMore($item, $kind, $number)) {
            $changes = ['top_bar_unused'];
        }
        // left blank, it is the company's own and follows it
        $do = $kind === 'phone' ? ['k' => 'tel', 'phone' => $number] : ['k' => 'mail', 'email' => $number];

        return ['item' => ['t' => ItemType::Link->value, 'text' => $words, 'do' => $own === null ? $do : ['k' => $do['k']], 'ico' => $kind], 'changes' => $changes];
    }

    /**
     * Whether an item of the company's kinds is stored with more than its words and the number or address it opens.
     *
     * @param  array<array-key, mixed>  $item
     */
    private static function holdsMore(array $item, string $kind, ?string $opens): bool
    {
        $value = $item['value'] ?? '';
        $link = static fn (mixed $value): ?string => $kind === 'phone' ? SafeLink::tel($value) : SafeLink::mailto($value);
        $same = $value === '' || ($kind !== 'address' && is_string($value) && (trim($value) === $opens
            || ($link($value) !== null && $link($value) === $link($opens) && ($kind !== 'phone' || preg_match('/\p{L}/u', $value) !== 1))));
        $known = ['kind' => true, 'text' => true, 'value' => true, 'sync' => true, 'from' => true, 'phone_only_below' => true];

        return ! $same || array_filter(array_diff_key($item, $known), static fn (mixed $more): bool => $more !== null) !== [];
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @return array{item: array<string, mixed>, changes: list<key-of<self::CHANGES>>}
     */
    private function ownLink(array $item, string $at): array
    {
        $url = trim(Cast::string($item['url'] ?? null));
        $page = $this->pages[$url] ?? null;
        $inside = $page === null && str_starts_with($url, '/');
        if ($inside) {
            $url = $this->address.preg_replace_callback('/[^\x21-\x7E]+/', static fn (array $found): string => rawurlencode($found[0]), $url);
        }

        return [
            'item' => [
                't' => ItemType::Link->value,
                'text' => $this->printed($item, $this->words($item['text'] ?? null, "{$at}.text")),
                // the top bar opens every link in the same tab
                'do' => $page === null ? ['k' => 'url', 'url' => $url, 'blank' => false] : ['k' => 'page', 'page' => $page],
            ],
            'changes' => [...($inside ? ['top_bar_address'] : []), 'top_bar_icon'],
        ];
    }

    /**
     * @param  array{from: string, below: string|null, ...}  $read
     * @return array{dev?: string}
     */
    private function screens(array $read, string $at, mixed $stored): array
    {
        if ($read['from'] === 'xs') {
            return [];
        }
        if ($read['below'] === null) {
            $this->change('top_bar_wide', $at, $stored);

            return ['dev' => 'desk'];
        }
        $widths = ['sm' => 1, 'md' => 2, 'lg' => 3];
        if (($widths[$read['from']] ?? 0) > ($widths[$read['below']] ?? 0)) {
            $this->change('top_bar_gap', $at, $stored);
        }

        return [];
    }

    /**
     * The one item as today's header reads it in a language, null when it is not shown there.
     *
     * @param  array<array-key, mixed>  $item
     * @return array{kind: string, text: string, href: string|null, from: string, below: string|null, sync: bool|null}|null
     */
    private function read(array $item, string $locale): ?array
    {
        return StorefrontChrome::header(['top_bar' => ['items' => [$item]]], $locale, $this->site->default)['top_bar'][0] ?? null;
    }

    /**
     * What today's top bar prints of the item in each language, uncut: the default language, those it has
     * words in, and those where the company's own value makes it different.
     *
     * @param  array<array-key, mixed>  $item
     * @param  array<string, string>  $words  its own, by language
     * @return array<string, string>
     */
    private function printed(array $item, array $words): array
    {
        $default = $this->site->default;
        $out = [];
        foreach (array_unique([$default, ...$this->site->languages, ...array_keys($words)]) as $locale) {
            $bar = StorefrontChrome::withBusiness(['top_bar' => [$this->read($item, $locale)]], $this->companyIn($locale));
            $text = Cast::string(Cast::arr(array_values(Cast::arr($bar['top_bar'] ?? null))[0] ?? null)['text'] ?? null);
            $own = $words[$locale] ?? $words[$default] ?? '';
            if ($text === mb_substr($own, 0, StorefrontChrome::MAX_TOP_BAR_TEXT)) {
                $text = $own;
            }
            $text = PlainText::singleLine($text);
            if ($text !== '' && ($locale === $default || isset($words[$locale]) || $text !== ($out[$default] ?? null))) {
                $out[$locale] = $text;
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null the quote button of a header without any menu; null when it has no page to open */
    private function quoteButton(): ?array
    {
        $button = ['t' => ItemType::Button->value, 'text' => $this->quote, 'do' => ['k' => 'page', 'page' => $this->site->contactPage]];
        if ($this->site->contactPage !== null && $this->fits($button)) {
            return ['id' => $this->id('h'), ...$button];
        }
        // without the page it calls the phone, and without a phone it is not there
        if ($this->site->contactPage !== null || SafeLink::tel($this->companyIn($this->site->default)['phone'] ?? null) !== null) {
            $this->change('quote_button', 'header', $this->quote);
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function footer(mixed $raw): array
    {
        $now = StorefrontChrome::footer($raw, $this->site->default, $this->site->default);
        $taglines = [];
        foreach ($this->languages() as $locale) {
            if ($this->companyText('tagline', $locale) !== '') {
                $taglines[$locale] = $this->companyIn($locale)['tagline'] ?? null;
            }
        }
        if ($taglines !== []) {
            $this->change('footer_tagline', 'footer', $taglines);
        }
        $seal = $this->site->tradeSeal ? [$this->item('f', ItemType::TradeSeal)] : [];
        $logo = $this->item('f', ItemType::Logo);

        if ($now === null || ! is_array($raw)) {
            $this->hotline('footer');

            return [$this->firstRow([$logo, $this->companyLines(true), ...$seal], $this->plainGroups())];
        }

        $about = $this->introduction($raw['about'] ?? null, RowOptions::CELL_ITEMS - 2);
        $groups = $this->site->menus;
        if ($groups === [] && $now['columns_fallback'] === 'primary' && in_array('primary', $this->menus, true)) {
            $groups = $this->mainMenu();
        }
        $first = $this->firstRow([$logo, ...$about, $this->item('f', ItemType::Social)], $groups);

        $places = max(0, ...array_map(
            fn (string $locale): int => count(StorefrontChrome::branches($raw, $locale, $this->site->default)),
            $this->languages(),
        ));
        if ($places > StorefrontChrome::MAX_FACTORIES) {
            $this->change('footer_more_places', 'footer.factories', $raw['factories'] ?? null);
        }
        $this->change('footer_company_colour', 'footer');

        return [$first, $this->row('fr', [[
            $this->companyLines($now['show_contact']),
            ...$seal,
            ...($places > 0 ? [$this->item('f', ItemType::Branch, ['sty' => 'card'])] : []),
        ]])];
    }

    /** @return list<string> the groups of links of a footer that lists those of the main menu */
    private function plainGroups(): array
    {
        if (! in_array('primary', $this->menus, true)) {
            return [];
        }
        if ($this->site->menus === []) {
            return $this->mainMenu();
        }
        $this->change('footer_menu_area', 'footer');

        return $this->site->menus;
    }

    /** @return list<string> the one column that stands in for a footer menu, which has the code of its place */
    private function mainMenu(): array
    {
        $this->mainLinks = true;

        return ['g1'];
    }

    /** @return array<string, mixed> */
    private function companyLines(bool $reach): array
    {
        return $this->item('f', ItemType::Contact, ['show' => $reach ? ['name', 'lic', 'address', 'phone', 'email', 'hours'] : ['name', 'lic', 'hours']]);
    }

    /**
     * The first cell, and the groups of links in the order of the menu, one column each while there are four at most.
     *
     * @param  list<array<string, mixed>>  $first
     * @param  list<string>  $groups
     * @return array<string, mixed>
     */
    private function firstRow(array $first, array $groups): array
    {
        $room = self::LINK_COLUMNS * RowOptions::CELL_ITEMS;
        if (count($groups) > $room) {
            $this->change('footer_groups_left_out', 'footer', array_slice($groups, $room));
            $groups = array_slice($groups, 0, $room);
        }
        if (count($groups) > self::LINK_COLUMNS) {
            $this->change('footer_groups_share', 'footer');
        }

        $cells = [$first];
        for ($left = min(self::LINK_COLUMNS, count($groups)); $left > 0; $left--) {
            $column = array_splice($groups, 0, (int) ceil(count($groups) / $left));
            $cells[] = array_map(fn (string $code): array => $this->item('f', ItemType::Menu, ['pick' => $code]), $column);
        }

        return $this->row('fr', $cells, count($cells) > 1 ? ['w' => 'first'] : []);
    }

    /**
     * The introduction: the short description's own item while both say the same in every language, else the
     * words as they are, in as few texts as hold them without ending one inside a sentence where that can be
     * helped. A text without one of the languages would show the default one's words there, so each language
     * is split into the same number.
     *
     * @return list<array<string, mixed>>
     */
    private function introduction(mixed $raw, int $room): array
    {
        $default = $this->site->default;
        $words = $this->words($raw, 'footer.about');
        $locales = array_unique([$default, ...$this->site->languages, ...array_keys($words)]);
        $described = array_filter($locales, fn (string $locale): bool => $this->companyText('description', $locale) !== '');
        $differs = array_filter($locales, fn (string $locale): bool => PlainText::singleLine($words[$locale] ?? $words[$default] ?? '') !== $this->companyText('description', $locale));
        if ($words === [] || $differs === []) {
            if ($words === [] && $described !== []) {
                $this->change('footer_about_added', 'footer.about');
            }

            return [$this->item('f', ItemType::About)];
        }

        $pieces = isset($words[$default]) ? self::pieces($words, $room) : [];
        $shown = array_intersect_key($words, array_flip($this->languages()));
        if ($pieces === [] && isset($words[$default]) && $shown !== $words) {
            $pieces = self::pieces($shown, $room);
            foreach ($pieces === [] ? [] : array_diff_key($words, $shown) as $locale => $text) {
                $this->change('language_left_out', "footer.about.{$locale}", $text);
            }
        }
        if ($pieces === []) {
            $this->change('footer_about_left_out', 'footer.about', $raw);
        }

        return array_map(fn (array $text): array => $this->item('f', ItemType::Text, ['text' => $text]), $pieces);
    }

    /**
     * @param  array<string, string>  $words
     * @return list<array<string, string>> the pieces, each with every language; none when more than $room are needed, or more than a language has words
     */
    private static function pieces(array $words, int $room): array
    {
        $splits = array_map(static fn (string $text): array => self::splits($text, $room), $words);
        $chosen = 0;
        $least = PHP_INT_MAX;
        for ($count = 1; $count <= $room; $count++) {
            $cost = 0;
            foreach ($splits as $split) {
                $cost = $cost === null || ! isset($split[$count]) ? null : $cost + $split[$count]['cost'];
            }
            if ($cost !== null && $cost < $least) {
                [$chosen, $least] = [$count, $cost];
            }
        }
        $pieces = [];
        for ($i = 0; $i < $chosen; $i++) {
            $pieces[] = array_map(static fn (array $split): string => $split[$chosen]['texts'][$i], $splits);
        }

        return $pieces;
    }

    /**
     * The best way to split a text into each number of pieces it can be split into: every word is in one, in
     * order, and as few pieces as possible end inside a sentence. Of two ways as good, the earlier pieces are the longer ones.
     *
     * @return array<int, array{cost: int, texts: list<string>}> by the number of pieces, at most $room
     */
    private static function splits(string $text, int $room): array
    {
        $max = ItemType::Text->words() ?? 0;
        if (mb_strlen(PlainText::singleLine($text)) > $room * ($max + 1)) {
            return [];
        }
        $words = self::wordsOf($text);
        $lengths = array_map(static fn (array $word): int => mb_strlen($word['text']), $words);
        $visible = array_map(static fn (array $word): bool => PlainText::hasVisible($word['text']), $words);

        $out = [];
        $cost = [[0 => 0]];   // by the number of pieces and of the words in them
        $start = [];          // the word the last of those pieces starts with
        for ($count = 1; $count <= $room; $count++) {
            $cost[$count] = [];
            for ($end = $count; $end <= count($words); $end++) {
                $length = 0;
                $seen = false;
                for ($from = $end - 1; $from >= 0; $from--) {
                    $length += $lengths[$from];
                    $seen = $seen || $visible[$from];
                    // the space before its first word is not part of a piece
                    if ($length - (str_starts_with($words[$from]['text'], ' ') ? 1 : 0) > $max) {
                        break;
                    }
                    if ($seen && isset($cost[$count - 1][$from])) {
                        $sum = $cost[$count - 1][$from] + ($from === 0 ? 0 : $words[$from - 1]['cost']);
                        if ($sum < ($cost[$count][$end] ?? PHP_INT_MAX)) {
                            $cost[$count][$end] = $sum;
                            $start[$count][$end] = $from;
                        }
                    }
                }
            }
            if (isset($cost[$count][count($words)])) {
                $texts = [];
                for ($piece = $count, $end = count($words); $piece > 0; $piece--) {
                    $from = $start[$piece][$end];
                    array_unshift($texts, trim(implode('', array_column(array_slice($words, $from, $end - $from), 'text'))));
                    $end = $from;
                }
                $out[$count] = ['cost' => $cost[$count][count($words)], 'texts' => $texts];
            }
        }

        return $out;
    }

    /**
     * The words of a text on one line, each with the space before it, and what it costs to end a piece after
     * it. In a script that puts no space between its words (Chinese, Thai) they are those of ICU's dictionary,
     * where a line may end after them. Put together they are the whole text.
     *
     * @return list<array{text: string, cost: int}>
     */
    private static function wordsOf(string $text): array
    {
        $out = [];
        foreach (self::cut('~\R~u', $text) as $line) {
            $space = $out === [] ? '' : ' ';   // the line break
            foreach (self::cut(self::SENTENCE_END, PlainText::singleLine($line)) as $sentence) {
                $words = array_merge(...array_map(self::unspaced(...), self::cut('~(?= )~u', $sentence)));
                foreach ($words as $i => $word) {
                    $out[] = ['text' => $space.$word, 'cost' => match (true) {
                        $i === count($words) - 1 => 0,
                        preg_match(self::MAY_END, $word) === 1 => 1,
                        default => self::MID_SENTENCE,
                    }];
                    $space = '';
                }
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function unspaced(string $word): array
    {
        $letters = ltrim($word, ' ');
        // Only these scripts leave words unspaced: a word of any other is one word, whatever ICU would allow in it.
        $unspaced = '['.ScriptSigns::HAN.ScriptSigns::KATAKANA.'\p{sc:Hiragana}\p{sc:Thai}\p{sc:Lao}\p{sc:Khmer}\p{sc:Myanmar}]';
        // A Korean word may carry Chinese characters or marks. Korean is spaced, so it stays whole.
        // (`sc=`: the letters of the script only, not the punctuation it shares with Chinese and Japanese.)
        if (preg_match('/'.$unspaced.'/u', $letters) !== 1 || preg_match('/\p{sc=Hangul}/u', $letters) === 1) {
            return [$word];
        }
        $words = IntlBreakIterator::createWordInstance('en');
        $lines = IntlBreakIterator::createLineInstance('en');
        if ($words === null || $lines === null) {
            return [$word];
        }
        $words->setText($letters);
        $lines->setText($letters);
        $out = [];
        $from = 0;
        // both count in bytes
        for ($end = $words->next(); $end !== IntlBreakIterator::DONE; $end = $words->next()) {
            $beside = $end === strlen($letters)
                || preg_match('/'.$unspaced.'$/u', substr($letters, 0, $end)) === 1
                || preg_match('/^'.$unspaced.'/u', substr($letters, $end)) === 1;
            if ($beside && $lines->isBoundary($end)) {
                $out[] = ($from === 0 ? substr($word, 0, strlen($word) - strlen($letters)) : '').substr($letters, $from, $end - $from);
                $from = $end;
            }
        }
        if ($from < strlen($letters)) {
            $out[] = ($from === 0 ? substr($word, 0, strlen($word) - strlen($letters)) : '').substr($letters, $from);
        }

        return $out;
    }

    /** @return list<string> the parts of a text, none of them empty; the whole when it cannot be read as UTF-8 */
    private static function cut(string $pattern, string $text): array
    {
        $parts = preg_split($pattern, $text, -1, PREG_SPLIT_NO_EMPTY);

        return $parts === false ? [$text] : $parts;
    }

    /**
     * The copyright and the credit, centred as they are today. The two are stored whole, in the place of what
     * was there, so whatever they do not hold to the letter is named.
     *
     * @param  array<array-key, mixed>  $footer
     * @return array<string, mixed>
     */
    private function lastLine(array $footer, int $thisYear): array
    {
        $line = array_intersect_key($footer, ['copyright' => true, 'credit' => true]);
        $read = RowsParser::copyright($line, $this->site->default, $thisYear)['value'];
        // its colour and its group of links are not read today
        $read['copyright'] = [...array_intersect_key(Cast::arr($read['copyright'] ?? null), ['holder' => true, 'start_year' => true]), 'align' => 'c'];
        $value = RowsCheck::copyright($read, $this->site->default, $thisYear);
        $this->compare($line, $value, 'footer');

        return $value;
    }

    /** Names each part of a stored value that the new one does not hold as it was; null and an empty list hold nothing. */
    private function compare(mixed $was, mixed $now, string $at): void
    {
        if ($was === $now || $was === null || $was === []) {
            return;
        }
        if (is_array($was)) {
            foreach ($was as $field => $part) {
                $this->compare($part, is_array($now) ? ($now[$field] ?? null) : null, "{$at}.{$field}");
            }

            return;
        }
        $this->change(is_string($was) && PlainText::singleLine($was) === ($now ?? '') ? 'words_tidied' : 'last_line', $at, $was);
    }

    /** The notice is the same setting with rows or without: only what it then shows is compared. */
    private function notice(mixed $raw): void
    {
        foreach ($this->languages() as $locale) {
            $today = StorefrontChrome::notice($raw, $locale);
            $next = ChromeNotice::of($raw, $locale, $this->site->default, '0000-01-01')?->text;
            if ($today !== $next) {
                $this->change($today === null ? 'notice_language' : 'notice_cut', "notice.texts.{$locale}", $today);
            }
        }
    }

    /** A phone item shows the hotline where there is one; what stood there showed the other number, or nothing without it. */
    private function hotline(string $at): void
    {
        foreach ($this->languages() as $locale) {
            $company = $this->companyIn($locale);
            $hotline = SafeLink::tel($company['hotline'] ?? null);
            if ($hotline !== null && $hotline !== SafeLink::tel($company['phone'] ?? null)) {
                $this->change('main_phone', $at, $company['phone'] ?? null);

                return;
            }
        }
    }

    /** @return list<string> the public languages, the default one first */
    private function languages(): array
    {
        return array_values(array_unique([$this->site->default, ...$this->site->languages]));
    }

    /** @return array<string, mixed>|null */
    private function companyIn(string $locale): ?array
    {
        return $this->company[$locale] ?? $this->company[$this->site->default] ?? null;
    }

    private function companyText(string $field, string $locale): string
    {
        $text = PlainText::singleLine(Cast::string($this->companyIn($locale)[$field] ?? null));

        return PlainText::hasVisible($text) ? $text : '';
    }

    /** The company's own phone, email or address as the top bar takes it, null when it has none that works. */
    private function companyValue(string $kind, string $locale): ?string
    {
        $value = $this->companyText($kind === 'phone' && isset($this->companyIn($locale)['hotline']) ? 'hotline' : $kind, $locale);
        $works = match ($kind) {
            'phone' => SafeLink::tel($value) !== null,
            'email' => SafeLink::mailto($value) !== null,
            default => $value !== '',
        };

        return $works ? $value : null;
    }

    /**
     * The words of a stored text by language, one plain text being the default language's. What is not among
     * them, or will not stay to the letter on one line, is named.
     *
     * @return array<string, string>
     */
    private function words(mixed $raw, string $at): array
    {
        $default = $this->site->default;
        $one = is_string($raw);
        if ($raw !== null && ! $one && ! is_array($raw)) {
            $this->change('not_words', $at, $raw);
        }
        $raw = $one ? [$default => $raw] : Cast::arr($raw);
        $words = [];
        foreach (array_intersect_key($raw, [$default => true]) + $raw as $locale => $text) {
            $locale = (string) $locale;
            $place = $one ? $at : "{$at}.{$locale}";
            if (! is_string($text)) {
                if ($text !== null && $text !== []) {
                    $this->change('not_words', $place, $text);
                }

                continue;
            }
            $visible = PlainText::hasVisible($text);
            if ($visible && (preg_match(RowOptions::LOCALE_PATTERN, $locale) !== 1 || count($words) >= RowOptions::LANGUAGES)) {
                $this->change('language_left_out', $place, $text);

                continue;
            }
            if (! $visible || PlainText::singleLine($text) !== $text) {
                $this->change('words_tidied', $place, $text);
            }
            if ($visible) {
                $words[$locale] = trim($text);
            }
        }

        return $words;
    }

    /**
     * Whether a header row can hold the item as it is.
     *
     * @param  array<string, mixed>  $item
     */
    private function fits(array $item): bool
    {
        return RowsParser::header([
            'rows_version' => RowOptions::VERSION,
            'rows' => [['id' => 'r', 'cells' => [[['id' => 'i', ...$item]], [], []]]],
            'phone_row' => ['id' => 'p', 'cells' => [[], [], []]],
            'drawer' => ['items' => []],
        ], $this->site->default)['problems'] === [];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function item(string $start, ItemType $type, array $fields = []): array
    {
        return ['id' => $this->id($start), 't' => $type->value, ...$fields];
    }

    /**
     * @param  list<list<array<string, mixed>>>  $cells
     * @param  array<string, mixed>  $look
     * @return array<string, mixed>
     */
    private function row(string $start, array $cells, array $look = []): array
    {
        return ['id' => $this->id($start), 'bg' => 'dark', ...$look, 'cells' => $cells];
    }

    private function id(string $start): string
    {
        $this->ids[$start] = ($this->ids[$start] ?? 0) + 1;

        return $start.$this->ids[$start];
    }

    /** @param  key-of<self::CHANGES>  $code */
    private function change(string $code, string $at, mixed $was = null): void
    {
        $this->changes[] = ['code' => $code, 'at' => $at, 'was' => $was];
    }
}
