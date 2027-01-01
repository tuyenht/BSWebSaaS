<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Cms\Models\Menu;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Theme\Components\SectionProps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * The list beside the home slider, as its form asks for it: which of the block's fields its source uses, the
 * website's menus to pick one from by name (saved as the menu's ulid), and the screen where the chosen list is
 * kept. Registered scoped (AdminServiceProvider): one query per request, and only for a list from a menu.
 */
final class SliderListPicker
{
    public const string TYPE = 'hero_slider';

    /** The read is bounded. */
    public const int LIMIT = 100;

    /** @var array<string, list<array{key: string, name: string, items: int}>> */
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
     * for being past the limit. `items` counts the top level.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return list<array{key: string, name: string, items: int}>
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
        $chosen = array_values(array_unique($chosen));
        sort($chosen);
        $memo = $this->current->id().'|'.implode(',', $chosen);
        if (isset($this->memo[$memo])) {
            return $this->memo[$memo];
        }

        $query = Menu::query()->select(['id', 'ulid', 'name', 'site_id'])
            ->withCount(['items' => static fn (Builder $items) => $items->whereNull('parent_id')])
            ->orderBy('id');
        $menus = (clone $query)->limit(self::LIMIT)->get();
        $past = array_values(array_diff($chosen, Cast::strings($menus->pluck('ulid')->all())));
        if ($past !== [] && $menus->count() === self::LIMIT) {
            $menus = $menus->concat($query->whereIn('ulid', $past)->get());
        }

        $options = [];
        foreach ($menus as $menu) {
            $options[] = ['key' => $menu->ulid, 'name' => $menu->name, 'items' => Cast::int($menu->getAttribute('items_count'))];
        }

        return $this->memo[$memo] = $options;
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
