<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Admin\Support\LangBar;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Theme\Components\SectionProps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * The list beside the home slider, as its form asks for it: which of the block's fields its source uses, the
 * website's menus to pick one from by name (saved as the menu's ulid), and the screen where the chosen list is
 * kept. Registered scoped (AdminServiceProvider): two queries per request, and only for a list from a menu.
 */
final class SliderListPicker
{
    public const string TYPE = 'hero_slider';

    /** The read is bounded. */
    public const int LIMIT = 100;

    /** @var array<int|string, list<array{key: string, name: string, items: int, langs: list<string>}>> */
    private array $memo = [];

    public function __construct(private readonly CurrentSite $current, private readonly Entitlement $entitlement) {}

    /** @param  array<array-key, mixed>  $props */
    public static function from(array $props): string
    {
        return SectionProps::choice($props, 'cat_from', SectionProps::SLIDER_LISTS);
    }

    /**
     * Whether a prop does nothing with the block's present list, so it is not offered; its value stays.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function idle(string $type, string $prop, array $props): bool
    {
        return $type === self::TYPE && match ($prop) {
            'cat_menu' => self::from($props) !== 'menu',
            'cat_icon' => self::from($props) !== 'cats',
            'cat_title', 'cat_max', 'cat_side' => self::from($props) === 'none',
            default => false,
        };
    }

    /**
     * The website's menus, up to LIMIT, plus those the sliders of $blocks show: a chosen menu is never missing
     * for being past the limit. `items` counts the top level; `langs` names the languages a menu is shown in, only on
     * a website whose menus serve more than one (each language has its own «Menu chính»).
     *
     * @param  array<array-key, mixed>  $blocks
     * @return list<array{key: string, name: string, items: int, langs: list<string>}>
     */
    public function menus(array $blocks = []): array
    {
        $chosen = [];
        foreach ($blocks as $block) {
            $props = is_array($block) && ($block['type'] ?? null) === self::TYPE ? Cast::arr($block['props'] ?? null) : [];
            $key = $props['cat_menu'] ?? null;
            if (self::from($props) === 'menu' && is_string($key) && preg_match(SectionProps::ULID_PATTERN, $key) === 1) {
                $chosen[] = $key;
            }
        }
        $site = $this->current->id();
        $options = $this->memo[$site] ??= $this->read([]);
        // one read for the request; another only for a chosen menu past the limit
        $past = count($options) < self::LIMIT ? [] : array_values(array_diff(array_unique($chosen), array_column($options, 'key')));
        if ($past !== []) {
            $options = $this->memo[$site] = [...$options, ...$this->read($past)];
        }

        return $this->several($options) ? $options : array_map(static fn (array $menu): array => [...$menu, 'langs' => []], $options);
    }

    /**
     * The first LIMIT menus, or just those named, each with the languages it is assigned to.
     *
     * @param  list<string>  $ulids
     * @return list<array{key: string, name: string, items: int, langs: list<string>}>
     */
    private function read(array $ulids): array
    {
        $query = Menu::query()->select(['id', 'ulid', 'name', 'site_id'])
            ->withCount(['items' => static fn (Builder $items) => $items->whereNull('parent_id')])
            ->orderBy('id');
        $menus = $ulids === [] ? $query->limit(self::LIMIT)->get() : $query->whereIn('ulid', $ulids)->get();
        $shown = MenuAssignment::query()->whereIn('menu_id', $menus->pluck('id')->all())
            ->select(['menu_id', 'locale'])->distinct()->orderBy('locale')->get()->groupBy('menu_id');

        return array_values($menus->map(static fn (Menu $menu): array => [
            'key' => $menu->ulid,
            'name' => $menu->name,
            'items' => Cast::int($menu->getAttribute('items_count')),
            'langs' => array_map(LangBar::name(...), Cast::strings($shown->get($menu->id)?->pluck('locale')->all() ?? [])),
        ])->all());
    }

    /** @param  list<array{key: string, name: string, items: int, langs: list<string>}>  $menus */
    private function several(array $menus): bool
    {
        return count(array_unique(array_merge(...array_column($menus, 'langs')))) > 1;
    }

    /**
     * The screen that keeps the chosen list, or null for no list, or for a member who may not open it (asked
     * as the admin menu asks).
     *
     * @return array{url: string, label: string}|null
     */
    public function screen(string $from): ?array
    {
        $entitled = $this->entitlement->entitledModuleKeys();

        return match (true) {
            $from === 'cats' && in_array('catalog', $entitled, true) && Gate::allows('catalog.view') && Gate::allows('taxonomies.manage') => [
                'url' => route('admin.taxonomies.index', ['section' => 'catalog']),
                'label' => Cast::string(__('entries.pb.slider_open_cats')),
            ],
            $from === 'menu' && in_array('menus', $entitled, true) && Gate::allows('menus.manage') => [
                'url' => route('admin.menus.index'),
                'label' => Cast::string(__('entries.pb.slider_open_menus')),
            ],
            default => null,
        };
    }
}
