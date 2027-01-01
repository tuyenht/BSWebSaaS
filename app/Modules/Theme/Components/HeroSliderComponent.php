<?php

declare(strict_types=1);

namespace App\Modules\Theme\Components;

use App\Modules\Media\Services\MediaLibraryUrls;
use App\Modules\Shared\Contracts\Component;
use App\Modules\Shared\Contracts\SideLists;
use App\Modules\Shared\Support\BuilderPreview;

/**
 * The home slider («Băng chuyển ảnh»). Its photos are its props; the list beside them is the website's own
 * product categories or one of its menus, read at each draw (SideLists), so nothing of it is copied into the
 * page. A block that asks for no list reads nothing more. A list with no row is left out for visitors; the page
 * builder's frame keeps its place and says so.
 * SideLists and MediaLibraryUrls are resolved per draw, not held: this object lives in the registry singleton for
 * the whole worker.
 */
final readonly class HeroSliderComponent implements Component
{
    public const string TYPE = SlideButtons::TYPE;

    /** @param  array<string, array<string, mixed>>  $schema */
    public function __construct(private array $schema) {}

    public function view(): string
    {
        return 'theme::sections.hero_slider';
    }

    public function schema(): array
    {
        return $this->schema;
    }

    public function data(array $props): array
    {
        return ['props' => $props, 'side' => $this->side($props)];
    }

    /**
     * Whether the block asks for a list beside its photos: its script opens that list on a phone.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function wantsList(array $props): bool
    {
        return SectionProps::choice($props, 'cat_from', SectionProps::SLIDER_LISTS) !== 'none';
    }

    /**
     * Whether the block asks for something beside its photos, a list or advertising photos: it then keeps to the
     * page's width instead of the whole screen's.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function hasColumns(array $props): bool
    {
        return self::wantsList($props) || (is_array($props['ads'] ?? null) && $props['ads'] !== []);
    }

    /**
     * The list as the view draws it, or null for none: the rows, how many show at first, how many there are in
     * all, the address of them all, and whether each row has a small picture. A category without a picture of its own shows a tinted
     * square only when another one has a picture.
     *
     * @param  array<string, mixed>  $props
     * @return array{from: string, rows: list<array{label: string, url: string, blank: bool, device: string, children: list<array{label: string, url: string, blank: bool, device: string}>, image: string|null}>, max: int, total: int, all: string|null, pictures: bool}|null
     */
    private function side(array $props): ?array
    {
        $from = SectionProps::choice($props, 'cat_from', SectionProps::SLIDER_LISTS);
        if ($from === 'none') {
            return null;
        }
        $lists = app(SideLists::class);
        $locale = app()->getLocale();
        $menu = is_string($props['cat_menu'] ?? null) ? $props['cat_menu'] : '';
        $list = match (true) {
            $from === 'cats' => $lists->productCategories($locale),
            preg_match(SectionProps::ULID_PATTERN, $menu) === 1 => $lists->menu($menu, $locale),
            default => null,
        };
        if ($list === null || $list['rows'] === []) {
            return BuilderPreview::on() ? ['from' => $from, 'rows' => [], 'max' => 0, 'total' => 0, 'all' => null, 'pictures' => false] : null;
        }

        $max = SectionProps::clampInt($props, 'cat_max', SectionProps::SLIDER_LIST_MIN, SectionProps::SLIDER_LIST_MAX, SectionProps::SLIDER_LIST_ROWS);
        // past the limit: categories go on in the product list; a menu has no page of its own, so its other rows open in place
        $rows = $list['all'] === null ? $list['rows'] : array_slice($list['rows'], 0, $max);
        $covers = $from === 'cats' && SectionProps::choice($props, 'cat_icon', SectionProps::SLIDER_LIST_ICONS) === 'yes'
            ? array_values(array_filter(array_column($rows, 'cover'), is_int(...)))
            : [];
        $found = $covers === [] ? null : app(MediaLibraryUrls::class)->resolve($covers, 320);

        return [
            'from' => $from,
            'rows' => array_map(static fn (array $row): array => [
                'label' => $row['label'],
                'url' => $row['url'],
                'blank' => $row['blank'],
                'device' => $row['device'],
                'children' => $row['children'],
                'image' => $row['cover'] === null ? null : ($found['urls'][$row['cover']] ?? null),
            ], $rows),
            'max' => $max,
            'total' => count($list['rows']),
            'all' => $list['all'],
            'pictures' => $found !== null && $found['urls'] !== [],
        ];
    }
}
