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
 * the shared blocks of that language's list: its other blocks, and the other languages, stay. A
 * language with no list of its own follows the main one (LayoutSlotBlocks), and each row says so.
 * Each row also says how many categories place shared blocks of their own there (block_usages).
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

    /** @var array<array-key, mixed> the ticked blocks, by ulid, as the browser sends them */
    public array $picked = [];

    public string $toastMsg = '';

    public string $toastTone = 'success';

    public int $toastSeq = 0;

    public function boot(): void
    {
        $this->authorizePlaces();
    }

    /** «Chọn khối» / «Đổi khối» on a row. */
    public function openPick(string $slot): void
    {
        $this->authorizePlaces();
        $this->clean();
        if (! $this->takes($slot)) {
            $this->toast(__('blocks.places.err_slot'), 'error');

            return;
        }
        $this->pickSlot = $slot;
        $this->pickLocale = $this->lang;
        // a deleted block has no box to untick, so it is not ticked: «Lưu» drops its reference
        $placed = BlockReference::ulids($this->listOf($this->stored()[$slot] ?? null, $this->lang) ?? []);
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
            $refused = SettingsWrite::run(LayoutSlots::SETTING_KEY, function () use ($slot, $locale, $picked, $found): bool {
                $value = Cast::arr($this->stored()[$slot] ?? null);
                $current = $this->listOf($value, $locale) ?? [];
                $placed = BlockReference::ulids($current);
                $allowed = [];
                foreach ($found as $block) {
                    if ($block->region !== 'menu' || in_array(strtoupper($block->ulid), $placed, true)) {
                        $allowed[] = strtoupper($block->ulid);
                    }
                }
                if (array_diff($picked, $allowed) !== []) {
                    return true;
                }
                $next = $this->merged($current, $picked);
                if ($next === $current) {
                    return false;
                }
                if ($next === []) {
                    unset($value[$locale]);
                } else {
                    $value[$locale] = ['blocks' => $next];
                }
                app(SetLayoutBlocks::class)->handle([$slot => $value === [] ? null : $value]);

                return false;
            });
        } catch (SettingsChangeRejected $e) {
            $why = $e->getPrevious();
            $this->toast($why instanceof LayoutBlocksRejectedException ? $why->getMessage() : __('blocks.places.err_save'), 'error');

            return;
        }

        if ($refused) {
            $this->toast(__('blocks.toast_gone'), 'error');

            return;
        }
        $this->closePick();
        $this->toast(__('blocks.places.toast_saved', ['name' => __('blocks.slot.'.$slot), 'lang' => strtoupper($locale)]));
    }

    public function closeToast(int $seq = 0): void
    {
        $this->authorizePlaces();
        if ($seq === 0 || $seq === $this->toastSeq) {
            $this->toastMsg = '';
        }
    }

    public function render(): View
    {
        $this->clean();
        $locales = app(SiteLocale::class);

        try {
            // a savepoint inside the request's tenancy transaction: a failed read leaves it usable for the page
            $read = DB::transaction(fn (): array => [
                'stored' => $this->stored(),
                'blocks' => ContentBlock::query()->orderBy('name')->orderBy('id')->get(['ulid', 'name', 'region', 'status'])->all(),
                'overrides' => app(ContentBlockUsages::class)->categoryOverrides(),
            ]);
            $failed = false;
        } catch (QueryException $e) {
            report($e);
            $read = ['stored' => [], 'blocks' => [], 'overrides' => []];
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
            $rows[$slot] = [
                'blocks' => array_map(fn (string $ulid): array => $blocks[$ulid] ?? ['name' => null, 'region' => null, 'published' => false], $placed),
                // what the row says when it names no shared block
                'empty' => match (true) {
                    ! $this->takes($slot) => 'none_taken',
                    $list === null && $this->lang !== $main && ($this->listOf($read['stored'][$slot] ?? null, $main) ?? []) !== [] => 'follows_main',
                    ($list ?? []) !== [] => 'other_content',
                    default => 'nothing',
                },
                'overrides' => $this->takes($slot) ? ($read['overrides'][$slot][$this->lang] ?? 0) : null,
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

    /**
     * The list with its shared blocks set to $picked: those kept stay where they are, the new ones
     * follow, and every other block stays.
     *
     * @param  list<mixed>  $current
     * @param  list<string>  $picked
     * @return list<mixed>
     */
    private function merged(array $current, array $picked): array
    {
        $next = [];
        $kept = [];
        foreach ($current as $block) {
            $ulid = BlockReference::ulid($block);
            if ($ulid === null && ! BlockReference::is($block)) {
                $next[] = $block;
            } elseif ($ulid !== null && in_array($ulid, $picked, true)) {
                $next[] = $block;
                $kept[] = $ulid;
            }
        }
        foreach (array_diff($picked, $kept) as $ulid) {
            $next[] = ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => $ulid]];
        }

        return $next;
    }

    private function toast(string $message, string $tone = 'success'): void
    {
        $this->toastMsg = $message;
        $this->toastTone = $tone;
        $this->toastSeq++;
    }
}
