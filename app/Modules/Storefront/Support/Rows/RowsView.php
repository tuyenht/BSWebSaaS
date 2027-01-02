<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support\Rows;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Support\ContactPhone;
use App\Modules\Theme\Chrome\BranchMap;
use App\Modules\Theme\Chrome\Printing\Arrangement;
use App\Modules\Theme\Chrome\Printing\RowItems;
use App\Modules\Theme\Chrome\Printing\RowTones;
use App\Modules\Theme\Chrome\Rows\ChromeItem;
use App\Modules\Theme\Chrome\Rows\ChromeRow;
use App\Modules\Theme\Chrome\Rows\ChromeRows;
use App\Modules\Theme\Chrome\Rows\ItemType;
use App\Modules\Theme\Chrome\SitePlaces;
use App\Modules\Theme\Chrome\StorefrontChrome;
use App\Modules\Theme\Components\ButtonLink;
use ArrayObject;
use DateTimeImmutable;

/**
 * The saved rows turned into what the partials print (theme::partials.rows.footer): each row with its
 * colours and columns, each item with the partial that draws it and the data it is drawn from. An item
 * the website has nothing for is left out, then an empty cell, then an empty row, so a visitor never
 * meets a gap. Pure: everything is given to it (RowsData has looked up what the items point at).
 *
 * @phpstan-import-type Place from SitePlaces
 *
 * @phpstan-type PrintedItem array{view: string, dev: string, data: array<string, mixed>, mark?: string}
 * @phpstan-type PrintedCell array{dev: string, span: bool, strip: bool, items: list<PrintedItem>, mark?: string}
 * @phpstan-type PrintedRow array{style: string, dark: bool, height: string, dev: string, titles: string, layout: string, bar: bool, cells: list<PrintedCell>, mark?: string}
 */
final readonly class RowsView
{
    /** One of these alone in each of two or three equal cells makes a bar: the cells sit on one line, the last at the far end. */
    private const array BAR = [
        ItemType::Logo, ItemType::Phone, ItemType::Email, ItemType::Text, ItemType::Button, ItemType::Link, ItemType::Social,
        ItemType::Hours, ItemType::Address, ItemType::Language, ItemType::Form, ItemType::App, ItemType::TradeSeal,
    ];

    /** @var ArrayObject<string, string> the codes already drawn, by link: a page asks for each once */
    private ArrayObject $codes;

    /**
     * @param  array<string, mixed>  $brand  the business identity with its images, in the page's language
     * @param  array<string, string>  $roles  the website's colours (ThemeResolver::cssVariables)
     * @param  list<Place>  $places  SitePlaces::of('allhq')
     * @param  array<array-key, mixed>  $menus  the footer menu's groups of links
     * @param  list<array<string, mixed>>  $languages  StorefrontChrome::languages()
     * @param  string|null  $issuer  who issued the licence, for a profile that does not say
     * @param  bool  $marked  each row, cell and item names its place (RowMark): the admin's preview of a draft, never a visitor's page; nothing of it is kept in the cache
     */
    public function __construct(
        private RowsData $data,
        private array $brand,
        private array $roles,
        private string $locale,
        private array $places = [],
        private array $menus = [],
        private array $languages = [],
        private ?string $issuer = null,
        private bool $marked = false,
    ) {
        /** @var ArrayObject<string, string> $codes */
        $codes = new ArrayObject;
        $this->codes = $codes;
    }

    /**
     * The footer's rows, the page scripts they need, and its last line: how it is set, whom it names and
     * what it still has to say: the company's name and number, and the mark of the Ministry of Industry
     * and Trade, each left out only where an item every visitor sees already shows it.
     *
     * @return array{rows: list<PrintedRow>, scripts: array<string, true>, last: array{style: string, align: string, legal: list<string>, links: array<string, mixed>|null, holder: string|null, owner: string|null, from: int|null, credit: array{label: string, url: string|null}|null, seal: string|null, mark?: string}}
     */
    public function footer(ChromeRows $rows): array
    {
        $printed = [];
        foreach ($rows->rows as $row) {
            $one = $this->row($row);
            if ($one !== null) {
                $printed[] = $one;
            }
        }
        $legal = array_values(array_filter([$this->company(), $this->number()], static fn (?string $line): bool => $line !== null));

        $line = $rows->copyright;

        return ['rows' => $printed, 'scripts' => $this->data->blocks->scripts + ($this->hasMap($rows) ? ['branchMapScript' => true] : []), 'last' => [
            'style' => RowTones::style($line->bg ?? 'dark', $this->roles),
            'align' => $line->align ?? 'l',
            'legal' => $this->showsCompany($rows) ? [] : $legal,
            'links' => $line === null || $line->links === '' ? null : $this->policies($line->links),
            'holder' => $line->holder ?? self::text($this->brand['name'] ?? null),
            // the small footer says nothing else of the company: its legal name, unless a holder was saved
            'owner' => $line->holder ?? $this->company(),
            'from' => $line?->startYear,
            'credit' => $line?->creditLabel === null ? null : ['label' => $line->creditLabel, 'url' => $line->creditUrl],
            'seal' => $this->everywhere($rows, ItemType::TradeSeal) === [] ? $this->seal() : null,
            ...RowMark::of($this->marked, RowMark::LAST),
        ]];
    }

    /** @return PrintedRow|null */
    private function row(ChromeRow $row): ?array
    {
        $dark = RowTones::for($row->bg, $this->roles)['dark'];
        // whether a cell has others beside it, and is the last of them, counts only the cells with something to show
        $filled = array_keys(array_filter($row->cells, fn (array $cell): bool => $this->cell($row, $cell, $dark, false, false) !== []));
        $shared = count($filled) > 1;
        $cells = [];
        foreach ($row->cells as $place => $stored) {
            $items = $this->cell($row, $stored, $dark, $shared, $shared && $place === end($filled));
            if ($items !== []) {
                $devs = array_unique(array_column($items, 'dev'));
                $cells[] = ['dev' => count($devs) === 1 ? $devs[0] : 'all', 'strip' => array_filter($items, static fn (array $item): bool => $item['type'] !== ItemType::Image) === [], 'items' => $items, 'place' => $place];
            }
        }
        if ($cells === []) {
            return null;
        }

        $marked = $this->marked;
        $desk = array_keys(array_filter($cells, static fn (array $cell): bool => $cell['dev'] !== 'phone'));
        $small = array_keys(array_filter($cells, static fn (array $cell): bool => $cell['dev'] !== 'desk'));
        // the chosen widths are for the columns as they were set up: with one missing, the rest are equal
        $wide = count($desk) === count($row->cells) ? $row->columns : 'eq';
        $tabletWide = count($small) === count($row->cells) ? $row->columns : 'eq';
        $three = count($small) === 3 && $tabletWide === 'eq';
        $tablet = $three ? 3 : min(2, count($small));
        // an odd cell out on a tablet: the first one takes the whole line
        $span = ! $three && count($small) > 1 && count($small) % 2 === 1 ? $small[0] : null;
        $bar = $desk === $small && in_array(count($desk), [2, 3], true) && $row->columns === 'eq'
            && array_filter($cells, static fn (array $cell): bool => count($cell['items']) !== 1 || ! in_array($cell['items'][0]['type'], self::BAR, true)) === [];

        return [
            'style' => RowTones::style($row->bg, $this->roles),
            'dark' => $dark,
            'height' => $row->height,
            'dev' => match (true) {
                $row->dev !== 'all' => $row->dev,
                $desk === [] => 'phone',
                $small === [] => 'desk',
                default => 'all',
            },
            'titles' => $row->titles,
            'layout' => '--rw-dc:'.self::columns(count($desk), count($desk), $wide).';--rw-tc:'.self::columns($tablet, count($small), $tabletWide)
                .';--rw-da:'.(count($desk) === 1 ? 'center' : 'start').';--rw-ta:'.(count($small) === 1 ? 'center' : 'start'),
            'bar' => $bar,
            'cells' => array_map(static fn (array $cell, int $i): array => [
                'dev' => $cell['dev'], 'span' => $i === $span, 'strip' => $cell['strip'],
                'items' => array_map(static fn (array $item): array => ['view' => $item['view'], 'dev' => $item['dev'], 'data' => $item['data'], ...RowMark::of($marked, $row->id, $cell['place'], $item['id'])], $cell['items']),
                ...RowMark::of($marked, $row->id, $cell['place']),
            ], $cells, array_keys($cells)),
            ...RowMark::of($marked, $row->id),
        ];
    }

    /** The columns of a grid: equal ones, or the first or last twice as wide while every cell has its own. */
    private static function columns(int $columns, int $cells, string $wide): string
    {
        $one = 'minmax(0,1fr)';
        if ($columns < 2) {
            return $one;
        }
        $rest = 'repeat('.($columns - 1).','.$one.')';

        return match (true) {
            $columns === $cells && $wide === 'first' => 'minmax(0,2fr) '.$rest,
            $columns === $cells && $wide === 'last' => $rest.' minmax(0,2fr)',
            default => 'repeat('.$columns.','.$one.')',
        };
    }

    /**
     * The items of one cell that have something to show. A title goes when everything it stood above went.
     *
     * @param  list<ChromeItem>  $stored
     * @param  bool  $narrow  the cell shares its row with others
     * @param  bool  $end  it is the last of them: a list opened in it opens toward the left
     * @return list<array{type: ItemType, id: string, view: string, dev: string, data: array<string, mixed>}>
     */
    private function cell(ChromeRow $row, array $stored, bool $dark, bool $narrow, bool $end): array
    {
        $items = [];
        $title = null;   // where the last title stands, while nothing under it has been printed
        $lost = false;
        foreach ($stored as $item) {
            $shown = RowsNeeds::shown($row, $item);
            if ($item->type === ItemType::Title && ! $shown) {
                continue;   // on no screen: nothing of the title before it was lost
            }
            if ($item->type === ItemType::Title && $title !== null && $lost) {
                unset($items[$title]);
            }
            $data = $shown ? $this->item($item, $row->bg, $dark, $narrow, $end) : null;
            if ($data === null) {
                $lost = true;

                continue;
            }
            $items[] = ['type' => $item->type, 'id' => $item->id, 'view' => 'theme::partials.rows.items.'.$item->type->value, 'dev' => $item->dev, 'data' => $data];
            $title = $item->type === ItemType::Title ? array_key_last($items) : null;
            $lost = false;
        }
        if ($title !== null && $lost) {
            unset($items[$title]);
        }

        return array_values($items);
    }

    /**
     * The same website with its logo as a header not made of rows prints it: one logo, straight on that header's
     * dark ground, never on a plate.
     */
    public function withOneLogo(): self
    {
        $logos = Cast::arr($this->brand['logos'] ?? null);
        $src = self::text($this->brand['logo'] ?? null);
        $logo = $logos['logo'] ?? ($src === null ? null : ['src' => $src]);

        return new self($this->data, [...$this->brand, 'logos' => ['logo' => $logo, 'logo_dark' => $logo]], $this->roles, $this->locale, $this->places, $this->menus, $this->languages, $this->issuer, $this->marked);
    }

    /** The company's main number, never a further one in its place; null when it has none that can be dialled. */
    public function mainNumber(): ?string
    {
        return RowItems::phones([['number' => $this->brand['hotline'] ?? null], ['number' => $this->brand['phone'] ?? null]])[0]['number'] ?? null;
    }

    /**
     * What one item is drawn from, null when the website has nothing for it. A kind not listed here is
     * not printed.
     *
     * @return array<string, mixed>|null
     */
    public function item(ChromeItem $item, string $bg, bool $dark, bool $narrow, bool $end): ?array
    {
        return match ($item->type) {
            ItemType::Logo => $this->logo($item, $dark),
            ItemType::Title, ItemType::Text => ['rwText' => $item->text],
            ItemType::About => self::filled('rwText', self::text($this->brand['description'] ?? null)),
            ItemType::Contact => self::filled('rwLines', $this->contact($item->lines)),
            ItemType::Branch => $this->places($item, $narrow),
            ItemType::Map => $this->map($item, $bg),
            ItemType::Block, ItemType::Form => $this->block($item, $bg, $narrow),
            ItemType::Phone => $this->phones($item, $end),
            ItemType::App => $this->apps($end),
            ItemType::Email => $this->email(),
            ItemType::Address => self::filled('rwText', self::text($this->brand['address'] ?? null)),
            ItemType::Hours => self::filled('rwText', $this->hours()),
            ItemType::Social => $this->social($item),
            ItemType::Menu => $this->menu($item),
            ItemType::Link, ItemType::Button => $this->link($item),
            ItemType::Language => $this->languages === [] ? null : ['languages' => $this->languages, 'rwLook' => $item->style ?? 'auto', 'rwSpot' => 'wide', 'rwEnd' => $end],
            ItemType::Image => $this->picture($item),
            ItemType::TradeSeal => self::filled('rwSeal', $this->seal()),
            default => null,
        };
    }

    /** @return array<string, mixed>|null */
    private function logo(ChromeItem $item, bool $dark): ?array
    {
        return RowItems::logo($this->brand, $dark) === null && self::text($this->brand['name'] ?? null) === null
            ? null
            : ['rwBrand' => $this->brand, 'rwDark' => $dark, 'rwSize' => $item->size, 'rwLazy' => true];
    }

    /**
     * The company's lines, in the order they were chosen. The licence sentence begins with the business
     * number, so the number has no line of its own beside it.
     *
     * @param  list<string>  $chosen
     * @return list<array{name: bool, label: string|null, text: string, href: string|null}>
     */
    private function contact(array $chosen): array
    {
        $line = static fn (?string $text, ?string $label = null, ?string $href = null, bool $name = false): array => $text === null ? [] : [['name' => $name, 'label' => $label, 'text' => $text, 'href' => $href]];
        $lines = [];
        foreach ($chosen as $kind) {
            array_push($lines, ...match ($kind) {
                'name' => $line($this->company(), name: true),
                'no' => in_array('lic', $chosen, true) ? [] : $line($this->number()),
                'rep' => $line(self::text($this->brand['representative'] ?? null), Cast::string(__('storefront.representative'))),
                'lic' => $line($this->licence()),
                'address' => $line(self::text($this->brand['address'] ?? null)),
                'phone' => $this->numberLines($this->main(), $line),
                'more' => $this->numberLines(array_values(array_filter($this->numbers(), static fn (array $number): bool => $number['key'] !== 'main')), $line),
                'email' => $line(self::text($this->brand['email'] ?? null), Cast::string(__('storefront.contact_email')), SafeLink::mailto($this->brand['email'] ?? null)),
                'hours' => $line($this->hours(), Cast::string(__('storefront.hours_label'))),
                default => [],
            });
        }

        return $lines;
    }

    /**
     * @template TLine
     *
     * @param  list<array{key: string, label: string|null, number: string, href: string}>  $numbers
     * @param  callable(string, string, string): list<TLine>  $line
     * @return list<TLine>
     */
    private function numberLines(array $numbers, callable $line): array
    {
        return array_merge(...array_map(static fn (array $number): array => $line($number['number'], $number['label'] ?? Cast::string(__('storefront.contact_phone')), $number['href']), $numbers));
    }

    /**
     * The numbers as a visitor reads them in a list: one written twice, also once with 0 and once with +84 or
     * 0084, stands there once, as first written.
     *
     * @return list<array{key: string, label: string|null, number: string, href: string}>
     */
    private function numbers(): array
    {
        $numbers = [];
        foreach ($this->saved() as $number) {
            $numbers[ContactPhone::normalize($number['number'], '84') ?? $number['href']] ??= $number;
        }

        return array_values($numbers);
    }

    /**
     * The website's phone numbers that can be dialled, the main one first, then the further ones in their
     * order, each with the key an item picks it by. The one place the rows read them from.
     *
     * @return list<array{key: string, label: string|null, number: string, href: string}>
     */
    private function saved(): array
    {
        $numbers = [];
        // a hotline that cannot be dialled leaves the place to the phone
        foreach (array_slice(RowItems::phones([['number' => $this->brand['hotline'] ?? null], ['number' => $this->brand['phone'] ?? null]]), 0, 1) as $main) {
            $numbers[] = ['key' => 'main', ...$main, 'label' => self::text($this->brand['phone_label'] ?? null)];
        }
        foreach (Cast::arr($this->brand['more_phones'] ?? null) as $entry) {
            $entry = Cast::arr($entry);
            $key = self::text($entry['key'] ?? null);
            if ($key === null) {
                continue;
            }
            foreach (RowItems::phones([$entry]) as $further) {
                $numbers[] = ['key' => $key, ...$further];
            }
        }

        return $numbers;
    }

    /**
     * The company's main number, never a further one in its place.
     *
     * @return list<array{key: string, label: string|null, number: string, href: string}> one, or none
     */
    private function main(): array
    {
        return $this->keyed('main');
    }

    /** @return list<array{key: string, label: string|null, number: string, href: string}> the number with this key: one, or none */
    private function keyed(string $key): array
    {
        return array_slice(array_values(array_filter($this->saved(), static fn (array $number): bool => $number['key'] === $key)), 0, 1);
    }

    /** @return array<string, mixed>|null */
    private function phones(ChromeItem $item, bool $end): ?array
    {
        // a picked number that is gone gives way to the main one, so the place never loses its call
        $numbers = $item->pick === 'all' ? $this->numbers() : ($this->keyed($item->pick) ?: $this->main());

        return $numbers === [] ? null : ['rwPhones' => $numbers, 'rwLook' => $item->style ?? 'auto', 'rwHeader' => false, 'rwEnd' => $end];
    }

    /**
     * The business's own app: each store it has a link for, under the store's name, which no language
     * translates. As given here the code stands under its link; RowsHeader says otherwise for a header row.
     *
     * @return array<string, mixed>|null
     */
    private function apps(bool $end): ?array
    {
        $links = Cast::arr($this->brand['apps'] ?? null);
        $apps = [];
        foreach (['app_store' => 'App Store', 'google_play' => 'Google Play'] as $store => $name) {
            $href = self::text($links[$store] ?? null);
            if ($href !== null) {
                $apps[] = ['name' => $name, 'href' => $href, 'qr' => $this->codes[$href] ??= AppQr::svg($href, keep: ! $this->marked)];
            }
        }

        return $apps === [] ? null : ['rwApps' => $apps, 'rwHeader' => false, 'rwEnd' => $end];
    }

    /** @return array<string, mixed>|null */
    private function email(): ?array
    {
        $href = SafeLink::mailto($this->brand['email'] ?? null);

        return $href === null ? null : ['rwText' => $this->brand['email'], 'rwHref' => $href];
    }

    /**
     * The places an item points at: the headquarters, which is the company's own address, and the branches.
     *
     * @return list<Place>
     */
    private function picked(ChromeItem $item): array
    {
        $places = match ($item->pick) {
            'allhq' => $this->places,
            'all' => array_filter($this->places, static fn (array $place): bool => $place['key'] !== SitePlaces::HEAD_OFFICE),
            default => array_filter($this->places, static fn (array $place): bool => $place['key'] === $item->pick),
        };

        // the headquarters are reached by the main number
        return array_map(fn (array $place): array => $place['key'] === SitePlaces::HEAD_OFFICE ? [...$place, 'phone' => $this->main()[0]['number'] ?? null] : $place, array_values($places));
    }

    /** @return array<string, mixed>|null the map with its chooser; a place nobody can find on a map is not in it */
    private function map(ChromeItem $item, string $bg): ?array
    {
        $places = BranchMap::mapped($this->picked($item), $this->locale);

        return $places === [] ? null : ['rwPlaces' => $places, 'rwCall' => $this->main()[0]['href'] ?? null, 'rwGround' => $bg === 'light' ? '' : ' sf-rw__ground'];
    }

    private function hasMap(ChromeRows $rows): bool
    {
        foreach ($rows->rows as $row) {
            foreach (array_merge(...$row->cells) as $item) {
                if ($item->type === ItemType::Map && RowsNeeds::shown($row, $item) && $this->map($item, $row->bg) !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A shared block or a form, already drawn (RowsBlocks). On a light row it stands as on a page. On any other
     * it takes the row's colours through the colour set a section of that kind has, else the page's light ground.
     *
     * @return array<string, mixed>|null
     */
    private function block(ChromeItem $item, string $bg, bool $narrow): ?array
    {
        $html = $this->data->blocks->html[$item->id] ?? null;

        return $html === null ? null : ['rwHtml' => $html, 'rwNarrow' => $narrow, 'rwGround' => match (true) {
            $bg === 'light' => '',
            ! ($this->data->blocks->follows[$item->id] ?? false) => ' sf-rw__ground',
            default => ' sf-s sf-rw__set sf-s--sch-'.match ($bg) {
                'dark' => 'dark',
                'brand', 'second' => 'brand',
                default => 'soft',
            },
        }];
    }

    /** @return array<string, mixed>|null */
    private function places(ChromeItem $item, bool $narrow): ?array
    {
        $places = RowItems::places($this->picked($item), $this->locale);

        return $places === [] ? null : ['rwPlaces' => $places, 'rwNarrow' => $narrow, 'rwLook' => $item->style === 'line' ? 'line' : 'card'];
    }

    /** @return array<string, mixed>|null */
    private function social(ChromeItem $item): ?array
    {
        $pages = StorefrontChrome::socials($this->brand['social_links'] ?? null);
        if ($pages === [] || ($item->style === 'card' && ! in_array('facebook', array_column($pages, 'network'), true))) {
            return null;
        }

        return ['rwSocials' => $pages, 'rwName' => self::text($this->brand['name'] ?? null), 'rwLook' => $item->style ?? 'icon'];
    }

    /** @return array<string, mixed>|null one group of links, its own name the heading over them */
    private function menu(ChromeItem $item): ?array
    {
        $found = $this->group($item->pick);
        if ($found === null) {
            return null;
        }
        $look = Arrangement::links(count($found['rwLinks']), false, $item->style ?? 'auto');

        return $found['rwLinks'] === [] && ($look === 'row' || ($found['rwGroup']['url'] ?? '#') === '#') ? null : [...$found, 'rwLook' => $look];
    }

    /** @return array<string, mixed>|null the links of the last line, side by side; the group gone or without links = none */
    private function policies(string $code): ?array
    {
        $found = $this->group($code);

        return $found === null || $found['rwLinks'] === [] ? null : [...$found, 'rwLook' => 'row'];
    }

    /** @return array{rwGroup: array<array-key, mixed>, rwLinks: list<mixed>}|null one group of the footer menu and its links that lead somewhere */
    private function group(string $code): ?array
    {
        foreach (array_values($this->menus) as $place => $group) {
            $group = Cast::arr($group);
            // the one column that stands in for a footer without a menu of its own has no code
            if (($group['code'] ?? 'g'.($place + 1)) === $code) {
                return ['rwGroup' => $group, 'rwLinks' => array_values(array_filter(Cast::arr($group['children'] ?? null), static fn (mixed $link): bool => is_array($link) && ($link['url'] ?? '#') !== '#'))];
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function link(ChromeItem $item): ?array
    {
        $target = $item->do === null ? null : $this->target($item->do);

        return $target === null ? null : ['rwText' => $item->text, 'rwTo' => $target, 'rwIcon' => $item->icon, 'rwLook' => $item->style ?? 'solid'];
    }

    /**
     * Where a button, a link or a picture leads; null when its page or file is gone, or the company has
     * no number or address for it.
     *
     * @param  array<string, mixed>  $do
     * @return array{href: string, blank: bool, download: bool, external: bool}|null
     */
    private function target(array $do): ?array
    {
        unset($do[ButtonLink::RESOLVED]);
        $kind = $do['k'] ?? null;
        $own = $this->main()[0]['number'] ?? null;
        $filled = match ($kind) {
            'page' => [ButtonLink::RESOLVED => $this->data->pages[Cast::string($do['page'] ?? null)] ?? null],
            'file' => [ButtonLink::RESOLVED => $this->data->files[ButtonLink::fileRef($do) ?? ''] ?? null],
            'tel' => ['phone' => self::text($do['phone'] ?? null) ?? $own],
            'zalo' => ['phone' => self::text($do['phone'] ?? null) ?? $own],
            'mail' => ['email' => self::text($do['email'] ?? null) ?? self::text($this->brand['email'] ?? null)],
            default => [],
        };
        $link = ButtonLink::fromValue(array_filter([...$do, ...$filled], static fn (mixed $value): bool => $value !== null));

        return $link === null ? null : [...$link, 'external' => $kind !== 'file' && preg_match('~\Ahttps?://~i', $link['href']) === 1];
    }

    /** @return array<string, mixed>|null */
    private function picture(ChromeItem $item): ?array
    {
        $pictures = [];
        foreach ($item->pics as $ulid) {
            $picture = $this->data->pictures[strtoupper($ulid)] ?? null;
            if ($picture !== null) {
                $pictures[] = $picture;
            }
        }

        // a link needs words to be read out: without them the picture is shown alone
        return $pictures === [] ? null : [
            'rwPictures' => $pictures, 'rwText' => $item->text, 'rwSize' => $item->size ?? 'm',
            'rwTo' => $item->do !== null && $item->text !== null && count($pictures) === 1 ? $this->target($item->do) : null,
        ];
    }

    private function company(): ?string
    {
        return self::text($this->brand['legal_name'] ?? null) ?? self::text($this->brand['name'] ?? null);
    }

    private function number(): ?string
    {
        $number = self::text($this->brand['license'] ?? null);

        return $number === null ? null : Cast::string(__('storefront.license', ['number' => $number]));
    }

    /** The business number with who issued it and when, as far as the website says. */
    private function licence(): ?string
    {
        $number = self::text($this->brand['license'] ?? null);
        $issuer = self::text($this->brand['license_text'] ?? null) ?? $this->issuer;
        if ($number === null || $issuer === null) {
            return $this->number();
        }
        $issued = self::text($this->brand['license_issued_at'] ?? null);
        $day = $issued === null ? false : DateTimeImmutable::createFromFormat('!Y-m-d', substr($issued, 0, 10));

        return Cast::string($day === false
            ? __('storefront.license_no_date', ['number' => $number, 'issuer' => $issuer])
            : __('storefront.license_full', ['number' => $number, 'issuer' => $issuer, 'date' => SiteTime::formatDay($day, Cast::string($this->brand['date_format'] ?? null, 'auto'), $this->locale)]));
    }

    private function hours(): ?string
    {
        return StorefrontChrome::hours($this->brand['business_hours'] ?? null, $this->brand['opening_hours'] ?? null);
    }

    /** The website's notice at the Ministry of Industry and Trade: a web address only. */
    private function seal(): ?string
    {
        $href = SafeLink::href($this->brand['moit_url'] ?? null);

        return $href !== null && preg_match('~\Ahttps?://~i', $href) === 1 ? $href : null;
    }

    private function showsCompany(ChromeRows $rows): bool
    {
        foreach ($this->everywhere($rows, ItemType::Contact) as $item) {
            if (in_array('name', $item->lines, true) && array_intersect(['no', 'lic'], $item->lines) !== []) {
                return true;
            }
        }

        return false;
    }

    /** @return list<ChromeItem> the items of a kind that show on every screen */
    private function everywhere(ChromeRows $rows, ItemType $type): array
    {
        $found = [];
        foreach ($rows->rows as $row) {
            foreach ($row->dev === 'all' ? array_merge(...$row->cells) : [] as $item) {
                if ($item->type === $type && $item->dev === 'all') {
                    $found[] = $item;
                }
            }
        }

        return $found;
    }

    /** @return array<string, mixed>|null one value under its name, null when there is nothing in it */
    private static function filled(string $name, mixed $value): ?array
    {
        return $value === null || $value === [] ? null : [$name => $value];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
