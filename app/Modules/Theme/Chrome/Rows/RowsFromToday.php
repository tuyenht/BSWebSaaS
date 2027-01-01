<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Theme\Chrome\StorefrontChrome;
use App\Modules\Theme\Components\ButtonLink;

/**
 * The header and footer of a website that has saved no rows, written as the rows that look most like
 * them. What the rows cannot say, or say a little differently, is named in `changes`, each with what was
 * stored there, so that a screen can tell the website before it first saves rows; nothing is cut or left
 * out without one. The result passes RowsCheck as it is, whatever was stored, and the same website always
 * gets the same one. What today's header and footer show is asked of StorefrontChrome, which prints them.
 *
 * The keys of the old values stay beside the rows when they are saved: `search` and the `drawer_*` keys,
 * the places, the licence's issuer and `columns_menu_region` are still read, and `columns_fallback` is
 * what makes the group `g1` stand for the main menu's links. Pure: reads and writes nothing by itself.
 *
 * @phpstan-type Change array{code: string, at: string, was: mixed}
 */
final class RowsFromToday
{
    /** Every code `changes` may hold, and what it says. */
    public const array CHANGES = [
        'language_left_out' => 'Words kept under something that is no language, or past the most languages a text may have.',
        'header_phone_menu' => 'On a phone the links of the plain header move into the phone menu.',
        'main_phone' => 'The number shown is the hotline, where the other phone number stood.',
        'quote_button' => 'The quote button goes: there is no contact page for it to open.',
        'top_bar_colour' => 'The top bar is as dark as the bar under it, no longer a little lighter.',
        'top_bar_wide' => 'An item shown from a tablet or a part of it up is now shown on computers.',
        'top_bar_gap' => 'An item hidden at some widths is now shown at every width.',
        'top_bar_fixed' => 'The words hold the number or address of today, which no longer follows the company information.',
        'top_bar_no_call' => 'The number cannot be called from a link: its words are shown alone.',
        'top_bar_address' => 'A link inside the website that is not one of its pages is kept as a whole web address.',
        'top_bar_not_shown' => 'An item that is not shown today either.',
        'top_bar_past_fourth' => 'An item after the four the top bar shows.',
        'top_bar_left_out' => 'An item that no row can hold: too long, without words in the default language, or a link that leads nowhere.',
        'footer_about_added' => 'The short description of the company, which the footer did not show, now stands in it.',
        'footer_about_left_out' => 'The introduction cannot be written as texts without cutting it, or has no words in the default language.',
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
     * After what a sentence ends. A full stop counts after a small letter, two digits or a closing mark, so
     * that «TP.» and «1.» end none; Chinese and Japanese put no space after theirs.
     */
    private const string SENTENCE_END = '~(?<=\p{Ll}\.|\p{N}\p{N}\.|[)\]"”’»%]\.|[!?…]|[.!?…][)\]"”’»])(?=\s)|(?<=[。！？])(?![」』）])|(?<=[。！？][」』）])|(?=[\r\n])~u';

    /** @var array<string, int> the number last given, by what the id starts with */
    private array $ids = [];

    /** @var list<Change> */
    private array $changes = [];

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
     * `header` and `footer` are what RowsCheck gives back, `copyright` and `credit` each to be stored whole.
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
        $words = $this->printed([...$item, 'sync' => $wants ? $read['sync'] : false], $at);

        if ($wants && array_filter($words, fn (string $text, string $locale): bool => $text !== $this->companyValue($kind, $locale), ARRAY_FILTER_USE_BOTH) === []) {
            return ['item' => ['t' => $kind], 'changes' => []];
        }

        $held = array_filter($words, fn (string $text, string $locale): bool => str_contains($text, $this->companyValue($kind, $locale) ?? $text), ARRAY_FILTER_USE_BOTH);
        $changes = $wants && $held !== [] ? ['top_bar_fixed'] : [];
        if ($kind === 'address') {
            return ['item' => ['t' => ItemType::Text->value, 'text' => $words], 'changes' => $changes];
        }

        $number = $own ?? trim(Cast::string($item['value'] ?? null));
        $opens = $kind === 'phone' ? ButtonLink::tel($number) : ButtonLink::mail($number, null);
        if ($opens === null) {
            return ['item' => ['t' => ItemType::Text->value, 'text' => $words], 'changes' => $read['href'] === null && $own === null ? $changes : [...$changes, 'top_bar_no_call']];
        }
        // left blank, it is the company's own and follows it
        $do = $kind === 'phone' ? ['k' => 'tel', 'phone' => $number] : ['k' => 'mail', 'email' => $number];

        return ['item' => ['t' => ItemType::Link->value, 'text' => $words, 'do' => $own === null ? $do : ['k' => $do['k']], 'ico' => $kind], 'changes' => $changes];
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
                'text' => $this->printed($item, $at),
                // the top bar opens every link in the same tab
                'do' => $page === null ? ['k' => 'url', 'url' => $url, 'blank' => false] : ['k' => 'page', 'page' => $page],
            ],
            'changes' => $inside ? ['top_bar_address'] : [],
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
     * @return array<string, string>
     */
    private function printed(array $item, string $at): array
    {
        $default = $this->site->default;
        $words = $this->words($item['text'] ?? null, "{$at}.text");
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
            $this->change('quote_button', 'header');
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function footer(mixed $raw): array
    {
        $now = StorefrontChrome::footer($raw, $this->site->default, $this->site->default);
        foreach ([$this->site->default, ...$this->site->languages] as $locale) {
            if ($this->companyText('tagline', $locale) !== '') {
                $this->change('footer_tagline', 'footer', $this->companyText('tagline', $locale));
                break;
            }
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
            $groups = ['g1'];
        }
        $first = $this->firstRow([$logo, ...$about, $this->item('f', ItemType::Social)], $groups);

        $places = max(0, ...array_map(
            fn (string $locale): int => count(StorefrontChrome::branches($raw, $locale, $this->site->default)),
            [$this->site->default, ...$this->site->languages],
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
            return ['g1'];   // the one column that stands in for a footer menu has the code of its place
        }
        $this->change('footer_menu_area', 'footer');

        return $this->site->menus;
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
     * words as they are, in as few texts as hold them. A text without one of the languages would show the
     * default one's words there, so each language is split into the same number.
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
        if ($pieces === []) {
            $this->change('footer_about_left_out', 'footer.about', $raw);
        }

        return array_map(fn (array $text): array => $this->item('f', ItemType::Text, ['text' => $text]), $pieces);
    }

    /**
     * @param  array<string, string>  $words
     * @return list<array<string, string>> the fewest pieces, each with every language; none when more than $room are needed or a sentence would be cut
     */
    private static function pieces(array $words, int $room): array
    {
        $sentences = array_map(static fn (string $text): array => array_values(array_filter(
            preg_split(self::SENTENCE_END, $text) ?: [$text],
            static fn (string $sentence): bool => trim($sentence) !== '',
        )), $words);

        for ($count = 1; $count <= $room; $count++) {
            $shared = array_filter(array_map(static fn (array $list): ?array => self::share($list, $count), $sentences), is_array(...));
            if (count($shared) === count($words)) {
                return array_map(static fn (int $i): array => array_map(static fn (array $list): string => $list[$i], $shared), range(0, $count - 1));
            }
        }

        return [];
    }

    /**
     * @param  list<string>  $sentences
     * @return list<string>|null exactly $count texts that hold every sentence in order, null when there are none
     */
    private static function share(array $sentences, int $count): ?array
    {
        $max = ItemType::Text->words() ?? 0;
        $out = [];
        for ($left = $count; $left > 0; $left--) {
            $text = (string) array_shift($sentences);
            // one sentence at least stays for each text after this one
            while (count($sentences) >= $left && mb_strlen(PlainText::singleLine($text.$sentences[0])) <= $max) {
                $text .= array_shift($sentences);
            }
            $text = PlainText::singleLine($text);
            if (! PlainText::hasVisible($text) || mb_strlen($text) > $max) {
                return null;
            }
            $out[] = $text;
        }

        return $sentences === [] ? $out : null;
    }

    /**
     * @param  array<array-key, mixed>  $footer
     * @return array<string, mixed>
     */
    private function lastLine(array $footer, int $thisYear): array
    {
        $line = array_intersect_key($footer, ['copyright' => true, 'credit' => true]);
        $read = RowsParser::copyright($line, $this->site->default, $thisYear);
        foreach ($read['problems'] as $problem) {
            $was = $line;
            foreach (explode('.', $problem->path) as $field) {
                $was = is_array($was) && array_key_exists($field, $was) ? $was[$field] : $was;
            }
            $this->change('last_line', "footer.{$problem->path}", $was);
        }

        return RowsCheck::copyright($read['value'], $this->site->default, $thisYear);
    }

    /** The notice is the same setting with rows or without: only what it then shows is compared. */
    private function notice(mixed $raw): void
    {
        foreach (array_unique([$this->site->default, ...$this->site->languages]) as $locale) {
            $today = StorefrontChrome::notice($raw, $locale);
            $next = ChromeNotice::of($raw, $locale, $this->site->default, '0000-01-01')?->text;
            if ($today !== $next) {
                $this->change($today === null ? 'notice_language' : 'notice_cut', "notice.texts.{$locale}", $today);
            }
        }
    }

    /** A phone item shows the hotline where there is one; what stood there showed the other number. */
    private function hotline(string $at): void
    {
        $company = $this->companyIn($this->site->default);
        $phone = SafeLink::tel($company['phone'] ?? null);
        $hotline = SafeLink::tel($company['hotline'] ?? null);
        if ($phone !== null && $hotline !== null && $phone !== $hotline) {
            $this->change('main_phone', $at);
        }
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
     * The words of a stored text by language, one plain text being the default language's. What is kept under
     * no language is named.
     *
     * @return array<string, string>
     */
    private function words(mixed $raw, string $at): array
    {
        $default = $this->site->default;
        $raw = is_string($raw) ? [$default => $raw] : Cast::arr($raw);
        $words = [];
        foreach (array_intersect_key($raw, [$default => true]) + $raw as $locale => $text) {
            if (! is_string($text) || ! PlainText::hasVisible($text)) {
                continue;
            }
            $locale = (string) $locale;
            if (preg_match(RowOptions::LOCALE_PATTERN, $locale) !== 1 || count($words) >= RowOptions::LANGUAGES) {
                $this->change('language_left_out', "{$at}.{$locale}", $text);

                continue;
            }
            $words[$locale] = trim($text);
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
