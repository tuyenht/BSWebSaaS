<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Blocks;

use App\Modules\Admin\Livewire\Blocks\Concerns\GatesBlockScreens;
use App\Modules\Admin\Support\Settings\SetLayoutBlocks;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Admin\Support\Settings\SettingsWrite;
use App\Modules\Cms\Exceptions\LayoutBlocksRejectedException;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Queries\ContentBlockUsages;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Rendering\LayoutSlots;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Vị trí đặt» of the block library (board 28): which shared blocks the whole website shows in each
 * of LayoutSlots::SLOTS, one language at a time, saved through SetLayoutBlocks. A save replaces only
 * the shared blocks of that language's list, in the order ticked: its other blocks, and the other
 * languages, stay; it is refused when the list changed since the dialog opened. A language with no list
 * of its own follows the main one (LayoutSlotBlocks), and a list emptied here is removed, so the
 * language follows again; an empty list that shows nothing can only come from elsewhere (a content
 * pack). Each row says which, and how many categories show shared blocks of their own there
 * (ContentBlockUsages::categoryOverrides).
 *
 * Gated on every request: the library's gate, then `settings.manage`, which the slots' writer asks.
 */
final class Places extends Component
{
    use GatesBlockScreens;

    /** @var array<string, list<string>> the two groups of the screen, in order: together LayoutSlots::SLOTS */
    public const array GROUPS = [
        'list' => ['before_list', 'after_list', 'post_aside', 'after_post'],
        'product' => ['after_product', 'product_before_action', 'product_after_action', 'product_tabs'],
    ];

    /** The language shown, one the website has switched on. */
    #[Url(as: 'lang', except: '')]
    public string $lang = '';

    public bool $pickOpen = false;

    /** The place and the language the open dialog chooses for. */
    #[Locked]
    public string $pickSlot = '';

    #[Locked]
    public string $pickLocale = '';

    /** The list the open dialog started from (versionOf): a save over another one is refused. */
    #[Locked]
    public string $pickVersion = '';

    /** @var array<array-key, mixed> the ticked blocks, by ulid, as the browser sends them */
    public array $picked = [];

    public string $toastMsg = '';

    public string $toastTone = 'success';

    public int $toastSeq = 0;

    /** @var array<string, array<string, int>> language → place → categories, as last counted */
    #[Locked]
    public array $overrides = [];

    /** This request only opens the dialog or closes a toast: the counts on screen stay as they are. */
    private bool $keepCounts = false;

    public function boot(): void
    {
        $this->authorizePlaces();
    }

    /** «Chọn khối» / «Đổi khối» on a row. */
    public function openPick(string $slot): void
    {
        $this->authorizePlaces();
        $this->clean();
        $this->keepCounts = true;
        if (! $this->takes($slot)) {
            $this->toast(__('blocks.places.err_slot'), 'error');

            return;
        }
        $this->pickSlot = $slot;
        $this->pickLocale = $this->lang;
        // a deleted block has no box to untick, so it is not ticked: «Lưu» drops its reference
        $list = $this->listOf($this->stored()[$slot] ?? null, $this->lang);
        $this->pickVersion = $this->versionOf($list);
        $placed = BlockReference::ulids($list ?? []);
        $this->picked = $placed === [] ? [] : array_values(array_intersect($placed, ContentBlock::query()
            ->whereIn('ulid', $placed)->pluck('ulid')->map(fn (mixed $ulid): string => strtoupper(Cast::string($ulid)))->all()));
        $this->pickOpen = true;
    }

    #[Renderless]
    public function closePick(): void
    {
        $this->authorizePlaces();
        $this->pickOpen = false;
        $this->pickSlot = '';
        $this->pickLocale = '';
        $this->pickVersion = '';
        $this->picked = [];
    }

    /** The dialog's «Lưu». */
    public function savePick(): void
    {
        $this->authorizePlaces();
        $slot = $this->pickSlot;
        $locale = $this->pickLocale;
        if (! $this->takes($slot) || ! in_array($locale, app(SiteLocale::class)->enabled(), true)) {
            $this->closePick();
            $this->toast(__('blocks.places.err_slot'), 'error');

            return;
        }

        $picked = [];
        foreach ($this->picked as $ulid) {
            $picked[] = is_string($ulid) ? strtoupper($ulid) : '';
        }
        $picked = array_values(array_unique($picked));
        // the blocks of this website only (BelongsToSite + RLS); a menu panel's block only if it is there already
        $found = $picked === [] ? [] : ContentBlock::query()->whereIn('ulid', $picked)->get(['ulid', 'region'])->all();

        try {
            // read and written under the settings lock, so a save of another language in between is not lost
            $refused = SettingsWrite::run(LayoutSlots::SETTING_KEY, function () use ($slot, $locale, $picked, $found): ?string {
                $value = Cast::arr($this->stored()[$slot] ?? null);
                $own = $this->listOf($value, $locale);
                if ($this->versionOf($own) !== $this->pickVersion) {
                    return 'stale';
                }
                $current = $own ?? [];
                $placed = BlockReference::ulids($current);
                $allowed = [];
                foreach ($found as $block) {
                    if ($block->region !== 'menu' || in_array(strtoupper($block->ulid), $placed, true)) {
                        $allowed[] = strtoupper($block->ulid);
                    }
                }
                if (array_diff($picked, $allowed) !== []) {
                    return 'gone';
                }
                $next = $this->merged($current, $picked);
                if ($next === $current) {
                    return 'same';
                }
                // no list of its own: another language then shows the main one's blocks again
                if ($next === []) {
                    unset($value[$locale]);
                } else {
                    $value[$locale] = ['blocks' => $next];
                }
                app(SetLayoutBlocks::class)->handle([$slot => $value === [] ? null : $value]);

                return null;
            });
        } catch (SettingsChangeRejected $e) {
            $why = $e->getPrevious();
            $this->toast($why instanceof LayoutBlocksRejectedException ? $why->getMessage() : __('blocks.places.err_save'), 'error');

            return;
        }

        if ($refused === 'stale') {
            $this->closePick();
            $this->toast(__('blocks.places.err_stale'), 'error');

            return;
        }
        if ($refused === 'gone') {
            $this->toast(__('blocks.toast_gone'), 'error');

            return;
        }
        $this->closePick();
        $words = ['name' => __('blocks.slot.'.$slot), 'lang' => strtoupper($locale)];
        $default = app(SiteLocale::class)->default();
        $follows = $locale !== $default && $this->listOf($this->stored()[$slot] ?? null, $locale) === null;
        $this->toast(match (true) {
            $refused === 'same' => __('blocks.places.toast_same', $words),
            $follows => __('blocks.places.toast_follows', [...$words, 'main' => strtoupper($default)]),
            default => __('blocks.places.toast_saved', $words),
        });
    }

    public function closeToast(int $seq = 0): void
    {
        $this->authorizePlaces();
        $this->keepCounts = true;
        if ($seq === 0 || $seq === $this->toastSeq) {
            $this->toastMsg = '';
        }
    }

    public function render(): View
    {
        $this->clean();
        $locales = app(SiteLocale::class);
        $counted = $this->keepCounts ? ($this->overrides[$this->lang] ?? null) : null;

        try {
            // a savepoint inside the request's tenancy transaction: a failed read leaves it usable for the page
            $read = DB::transaction(fn (): array => [
                'stored' => $this->stored(),
                'blocks' => ContentBlock::query()->orderBy('name')->orderBy('id')->get(['ulid', 'name', 'region', 'status'])->all(),
                'overrides' => $counted ?? app(ContentBlockUsages::class)->categoryOverrides($this->lang),
            ]);
            $this->overrides = [$this->lang => $read['overrides']];
            $failed = false;
        } catch (QueryException $e) {
            report($e);
            $read = ['stored' => [], 'blocks' => [], 'overrides' => []];
            $this->overrides = [];
            $failed = true;
        }

        $blocks = [];
        foreach ($read['blocks'] as $block) {
            $blocks[strtoupper($block->ulid)] = ['name' => $block->name, 'region' => $block->region, 'published' => $block->status === ContentBlock::PUBLISHED];
        }

        $main = $locales->default();
        $rows = [];
        foreach (LayoutSlots::SLOTS as $slot) {
            $list = $this->listOf($read['stored'][$slot] ?? null, $this->lang);
            $placed = BlockReference::ulids($list ?? []);
            $mainShows = $this->lang !== $main && ($this->listOf($read['stored'][$slot] ?? null, $main) ?? []) !== [];
            $rows[$slot] = [
                'blocks' => array_map(fn (string $ulid): array => $blocks[$ulid] ?? ['name' => null, 'region' => null, 'published' => false], $placed),
                // what the row says when it names no shared block
                'empty' => match (true) {
                    ! $this->takes($slot) => 'none_taken',
                    $list === null && $mainShows => 'follows_main',
                    $list === [] && $mainShows => 'left_empty',
                    ($list ?? []) !== [] => 'other_content',
                    default => 'nothing',
                },
                'overrides' => $this->takes($slot) ? ($read['overrides'][$slot] ?? 0) : null,
            ];
        }

        $options = [];
        if ($this->pickOpen) {
            $placed = BlockReference::ulids($this->listOf($read['stored'][$this->pickSlot] ?? null, $this->pickLocale) ?? []);
            foreach ($blocks as $ulid => $block) {
                if ($block['region'] !== 'menu' || in_array($ulid, $placed, true)) {
                    $options[$ulid] = $block;
                }
            }
        }

        return view('admin::livewire.blocks.places', [
            'failed' => $failed,
            'rows' => $rows,
            'options' => $options,
            'anyBlock' => array_filter($blocks, fn (array $block): bool => $block['region'] !== 'menu') !== [],
            'locales' => $locales->enabled(),
            'mainLocale' => $main,
        ]);
    }

    private function authorizePlaces(): void
    {
        $this->authorizeLibrary();
        Gate::authorize('settings.manage');
    }

    private function clean(): void
    {
        $locales = app(SiteLocale::class);
        if (! in_array($this->lang, $locales->enabled(), true)) {
            $this->lang = $locales->default();
        }
    }

    private function takes(string $slot): bool
    {
        return LayoutSlots::has($slot) && LayoutSlots::accepts($slot, BlockReference::TYPE);
    }

    /** @return array<array-key, mixed> the website's slot map: slot → locale → {"blocks": […]} */
    private function stored(): array
    {
        return Cast::arr(SiteSetting::query()
            ->where('group_name', LayoutSlots::SETTING_GROUP)
            ->where('key', LayoutSlots::SETTING_KEY)
            ->first(['value'])?->value);
    }

    /** @return list<mixed>|null the slot's own list in $locale */
    private function listOf(mixed $slot, string $locale): ?array
    {
        $text = Cast::arr($slot)[$locale] ?? null;
        $blocks = is_array($text) ? ($text['blocks'] ?? null) : null;

        return is_array($blocks) ? array_values($blocks) : null;
    }

    /** @param  list<mixed>|null  $list  no list of its own (null) and an empty one are two versions */
    private function versionOf(?array $list): string
    {
        return hash('xxh128', (string) json_encode($list));
    }

    /**
     * The list with its shared blocks set to $picked, in that order: they take the places of the kept
     * ones first, the rest follow, and every other block stays where it is.
     *
     * @param  list<mixed>  $current
     * @param  list<string>  $picked
     * @return list<mixed>
     */
    private function merged(array $current, array $picked): array
    {
        if ($picked === BlockReference::ulids($current)) {
            return $current;
        }
        $held = [];
        foreach ($current as $block) {
            $ulid = BlockReference::ulid($block);
            if ($ulid !== null) {
                $held[$ulid] ??= $block;
            }
        }
        $placed = array_map(static fn (string $ulid): mixed => $held[$ulid]
            ?? ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => $ulid]], $picked);

        $next = [];
        foreach ($current as $block) {
            if (! BlockReference::is($block)) {
                $next[] = $block;

                continue;
            }
            $ulid = BlockReference::ulid($block);
            if ($ulid !== null && isset($held[$ulid]) && in_array($ulid, $picked, true)) {
                unset($held[$ulid]);
                $next[] = array_shift($placed);
            }
        }

        return [...$next, ...$placed];
    }

    private function toast(string $message, string $tone = 'success'): void
    {
        $this->toastMsg = $message;
        $this->toastTone = $tone;
        $this->toastSeq++;
    }
}
