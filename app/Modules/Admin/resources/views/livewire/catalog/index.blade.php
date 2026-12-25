@php
    use Illuminate\Support\Js;
    use Illuminate\Support\Number;

    $upsell = $readOnly && app(\App\Modules\Admin\Support\UpgradeInvitation::class)->asksMember();
    // a list stops counting past the cap: such a count reads "hơn 10.000"
    $over = __('catalog.count_over');
    $fmt = fn (int|string $n): string => is_string($n) ? $n : ($n > $cap ? $over : Number::format($n, locale: app()->getLocale()));
    $num = fn (int $n): string => Number::format($n, locale: app()->getLocale());
    $countOf = fn (int $n): int|string => $n > $cap ? $over : $n;
    $noun = __('catalog.noun');

    // Status groups, as in the design; Thùng rác only for who may manage products.
    $groupIcons = ['all' => 'ri-list-check', 'published' => 'ri-global', 'draft' => 'ri-draft', 'archived' => 'ri-archive'];
    $groups = [];
    foreach ($groupIcons as $key => $icon) {
        $groups[] = ['key' => $key, 'label' => __('catalog.tab_'.$key), 'icon' => $icon, 'count' => $countOf($counts[$key] ?? 0)];
    }
    if ($canManage) {
        $groups[] = ['key' => 'trash', 'label' => __('catalog.trash_tab'), 'icon' => 'ri-delete-bin', 'count' => $countOf($counts['trash'] ?? 0), 'trash' => true];
    }
    $groupLabel = $tab === 'all' ? null : (collect($groups)->firstWhere('key', $tab)['label'] ?? null);

    // The Filter sheet below 900px holds the status groups (their row shows from 900px).
    $sections = [
        ['key' => 'status', 'label' => __('catalog.status_label'), 'icon' => 'ri-flag', 'model' => 'tab', 'value' => $tab, 'default' => 'all',
            'sheet' => true, 'class' => 'min-[900px]:hidden',
            'options' => array_map(fn (array $g): array => ['value' => $g['key'], 'label' => $g['label'], 'count' => $g['count'], 'divider' => $g['trash'] ?? false], $groups)],
    ];
    // The filters, in the design's order: category, translations, labels, stock, sale. A long one shows its first
    // choices with "Xem thêm", and past fifteen choices has its own search box. A filter nothing can be chosen
    // in is left out unless it is on.
    $filterDefs = [
        'cat' => ['label' => __('catalog.f_cat'), 'icon' => 'ri-folder-3', 'model' => 'catF', 'value' => $catF],
        'trans' => ['label' => __('entries.f_trans'), 'icon' => 'ri-translate-2', 'model' => 'transF', 'value' => $transF],
        'tag' => ['label' => __('catalog.f_tag'), 'icon' => 'ri-price-tag-3', 'model' => 'tagF', 'value' => $tagF],
        'stock' => ['label' => __('catalog.f_stock'), 'icon' => 'ri-stack', 'model' => 'stockF', 'value' => $stockF],
        'sale' => ['label' => __('catalog.f_sale'), 'icon' => 'ri-price-tag-2', 'model' => 'saleF', 'value' => $saleF],
    ];
    foreach ($filterDefs as $key => $def) {
        $options = $facets[$key] ?? [];
        if ($options === []) {
            continue;
        }
        // before the long list is cut, so «Xem thêm N» counts only what it will show
        $options = \App\Modules\Admin\Support\FilterChoices::withResults($options, array_map('strval', $def['value'])) ?: $options;
        $fit = \App\Modules\Admin\Support\LongFilterSection::fit($options, $moreF[$key] ?? false, $qF[$key] ?? '');
        $what = mb_strtolower($def['label']);
        $sections[] = $def + [
            'key' => $key, 'multiple' => true, 'reset' => 'resetFilterGroup('.Js::from($key).')',
            'options' => $fit['options'],
            'search' => $fit['searchable'] ? ['model' => 'qF.'.$key, 'label' => __('admin.list.search_in', ['what' => $what]), 'placeholder' => __('admin.list.search_in', ['what' => $what])] : null,
            'more' => $fit['hidden'] > 0 ? ['label' => __('admin.list.show_more', ['n' => $fit['hidden'], 'what' => $what]), 'call' => 'showMore('.Js::from($key).')'] : null,
        ];
    }
    // a view choice, not a filter: only while the rows are cards (the list narrower than 37.5rem)
    $cardLabels = ['sku' => __('catalog.card_opt_sku'), 'cat' => __('catalog.card_opt_cat'), 'slug' => __('catalog.card_opt_slug'), 'tr' => __('catalog.card_opt_tr')];
    $sections[] = ['key' => 'card', 'label' => __('entries.f_card'), 'model' => 'card', 'multiple' => true, 'value' => $card, 'sheet' => true, 'class' => '@min-[37.5rem]/lt:hidden', 'on' => false,
        'options' => array_map(fn (string $k): array => ['value' => $k, 'label' => $cardLabels[$k]], $cardOptions)];

    $trashSort = $tab === 'trash';
    $sortLabel = fn (string $key): string => $key === 'updated' && $trashSort ? __('catalog.sort_updated_trash') : __('catalog.sort_'.$key);
    $sortIcons = ['updated' => 'ri-time', 'name' => 'ri-sort-alphabet-asc', 'price_asc' => 'ri-sort-number-asc', 'price_desc' => 'ri-sort-number-desc', 'stock_asc' => 'ri-stack'];
    $sortOptions = [];
    foreach ($sorts as $key) {
        $sortOptions[] = ['key' => $key, 'label' => $sortLabel($key), 'icon' => $sortIcons[$key]];
    }

    // The active-filter line: "Group · N trong M sản phẩm · Bỏ lọc", then a chip per condition (and the sort, when changed).
    $filtering = $tab !== 'all' || $filterCount > 0 || trim($search) !== '';
    $chips = [];
    if (trim($search) !== '') {
        $chips[] = ['label' => __('catalog.chip_search', ['q' => trim($search)]), 'remove' => '$set(\'search\', \'\')'];
    }
    foreach ($filterChips as $chip) {
        $chips[] = $chip;
    }
    if (! $sortIsDefault) {
        $chips[] = ['label' => $sortLabel($sortOn), 'icon' => 'ri-arrow-up-down', 'remove' => 'resetSort',
            'aria' => __('catalog.chip_sort_aria', ['name' => $sortLabel($sortOn), 'default' => $sortLabel('updated')])];
    }
    $ariaSort = fn (string $key): string => $sortOn !== $key ? 'none' : (\App\Modules\Admin\Support\Catalog\ProductListQuery::SORTS[$key] === 'asc' ? 'ascending' : 'descending');
    $title = __('catalog.title');
    // The role strip over the list (data and empty states): the member's role, the website's product mode with what
    // customers see in it (a title, and read out), «Đổi» to the product settings for who may change them, and what
    // the member may do here.
    $member = auth()->user();
    $stripRole = ($member instanceof \App\Modules\Identity\Models\User ? \App\Modules\Rbac\Support\RoleLabel::topOf($member) : null) ?? __('entries.role_member');
    $stripMode = $selling ? 'commerce' : 'brochure';
    $stripSettings = $member instanceof \App\Modules\Identity\Models\User && $member->can('settings.manage');
    $statusText = fn (string $status): string => __('catalog.tab_'.$status);
    // what the status menu offers from each state (the ones the row is not already in)
    $statusMoves = ['published' => ['archived', 'draft'], 'draft' => ['published', 'archived'], 'archived' => ['published', 'draft']];

    // Row cells. A price keeps its "₫" on the number's line (a no-break space); a time is the site's own clock.
    $money = fn (int $n): string => number_format($n, 0, ',', '.')."\u{00A0}₫";
    $clock = fn (?\DateTimeInterface $at): ?string => $at === null ? null : $siteTime->forDisplay($at)?->format('d/m/Y H:i');
    $nowAt = $siteTime->now();
    // the card's short form of the last edit: today, yesterday, this year without the year, otherwise the day
    $editedShort = fn (\DateTimeInterface $at): string => \App\Modules\Admin\Support\EditedWhen::short($siteTime->forDisplay($at) ?? $nowAt, $nowAt);
    $hiddenAlways = [...($priced ? [] : ['price']), ...($selling ? [] : ['stock'])];
    // the mode's own sentence says «no price»; a presenting website with the reference price on shows one
    $modeTip = __($priced && ! $selling ? 'catalog.reference_price_help' : 'catalog.mode_tip_'.$stripMode, ['button' => $button]);
    // what the table hides at first paint (the saved columns, price where visitors see none, stock on a brochure website); Alpine keeps it in step
    $hideNow = implode(' ', array_values(array_unique([...array_diff(['cat', 'price', 'stock', 'badge'], $cols), ...$hiddenAlways])));
    $priceNext = match ($sortOn) { 'price_asc' => 'price_desc', 'price_desc' => 'updated', default => 'price_asc' };
    $ariaPrice = $sortOn === 'price_asc' ? 'ascending' : ($sortOn === 'price_desc' ? 'descending' : 'none');

    // Selection (a member who manages products only): the ticked rows of THIS page, the header box, and the bar's actions.
    $pageUlids = $rows->pluck('ulid')->all();
    // the ticked rows that are still in what is shown (any page: a sort keeps them); the server cut the list down already
    $picked = $canManage ? array_map('strval', $selected) : [];
    $pickedN = count($picked);
    $pickedRows = $rows->filter(fn ($r): bool => in_array($r->ulid, $picked, true));
    $pageAllOn = $pageUlids !== [] && count(array_intersect($pageUlids, $picked)) === count($pageUlids);
    $allState = $pageAllOn ? true : (array_intersect($pageUlids, $picked) !== [] ? 'mixed' : false);
    $multiPage = $pager['last'] === null || $pager['last'] > 1;
    $selLabel = __($pageAllOn ? ($multiPage ? 'catalog.bulk_unsel_page' : 'catalog.bulk_unsel_all') : ($multiPage ? 'catalog.bulk_sel_page' : 'catalog.bulk_sel_all'));
    $selAria = __($multiPage ? 'catalog.bulk_sel_aria_page' : 'catalog.bulk_sel_aria_all', ['label' => $selLabel, 'n' => $num(count($pageUlids)), 'total' => $fmt($matchCount)]);
    $selectCall = 'toggleSelect(['.collect($pageUlids)->map(fn (string $u): string => "'".$u."'")->implode(',').'])';
    $bulk = [];
    $bulkSkip = null;
    if ($pickedN > 0) {
        // one somebody else has open in the editor is left out of every action on live rows
        $nHeld = count($selectedHeld);
        $freeN = $pickedN - $nHeld;
        $nLive = count(array_filter($selectedStatus, fn ($st): bool => $st === 'published'));
        $freeLive = count(array_filter(array_diff_key($selectedStatus, array_flip($selectedHeld)), fn ($st): bool => $st === 'published'));
        // the reason line: what the status leaves out, then the held ones the action could otherwise have taken
        $whys = fn (?string $first, int $held): ?string => implode(' · ', array_filter([$first, $held > 0 ? __('catalog.bulk_why_held', ['count' => $held]) : null])) ?: null;
        $heldLive = $nLive - $freeLive;
        $mk = function (string $labelKey, string $icon, string $call, int $ok, ?string $why = null, string $color = 'primary') use ($pickedN, $num): array {
            $name = __($labelKey);
            $title = $ok > 0
                ? ($why !== null ? __('catalog.bulk_title_skip', ['label' => $name, 'count' => $ok, 'skipped' => $pickedN - $ok]) : __('catalog.bulk_title_do', ['label' => $name, 'count' => $ok]))
                : __('catalog.bulk_title_none', ['why' => $why ?? '']);

            return ['label' => __('catalog.bulk_label_n', ['label' => $name, 'count' => $num($ok)]), 'name' => $name, 'icon' => $icon, 'call' => $call, 'ok' => $ok, 'why' => $why, 'title' => $title, 'color' => $color, 'click' => '$wire.'.$call.'()'];
        };
        if ($tab === 'trash') {
            if ($may['restore'] ?? false) {
                $back = $readOnly ? $freshPicked : $pickedN;
                $backTitle = $readOnly ? __($back > 0 ? 'catalog.ro_trash_restore_title' : 'catalog.ro_trash_restore_title_none') : __('catalog.bulk_title_restore');
                $bulk[] = ['title' => $backTitle] + $mk('catalog.bulk_restore', 'ri-arrow-go-back', 'bulkRestore', $back);
            }
            if ($may['forceDelete'] ?? false) {
                $purgeName = $pickedN === 1 && $pickedRows->isNotEmpty() ? ($pickedRows->first()?->translations->firstWhere('locale', $locale)?->name ?? __('catalog.untitled')) : null;
                $purge = $mk('catalog.bulk_purge', 'ri-delete-bin', 'bulkForceDelete', $pickedN, null, 'danger');
                $purge['title'] = __('catalog.bulk_title_purge');
                $purge['confirm'] = [
                    'title' => $purgeName !== null ? __('catalog.purge_title_one', ['name' => $purgeName]) : __('catalog.purge_title_many', ['count' => $num($pickedN)]),
                    'text' => __($pickedN === 1 ? 'catalog.purge_text_one' : 'catalog.purge_text_many', ['count' => $num($pickedN)]),
                    'ok' => $pickedN === 1 ? __('catalog.force_delete_action') : __('catalog.purge_ok_many', ['count' => $num($pickedN)]),
                ];
                $purge['click'] = '$bsConfirm({ icon: '.Js::from('trash-danger').', title: '.Js::from($purge['confirm']['title']).', text: '.Js::from($purge['confirm']['text']).', confirm: '.Js::from($purge['confirm']['ok']).', cancel: '.Js::from(__('admin.cancel')).' }).then(ok => ok && $wire.bulkForceDelete())';
                $bulk[] = $purge;
            }
        } else {
            if (($may['update'] ?? false) && ! $readOnly) {
                $bulk[] = $mk('catalog.bulk_publish', 'ri-global', 'bulkPublish', $freeN - $freeLive, $whys($nLive > 0 ? __('catalog.bulk_why_published', ['count' => $nLive]) : null, $nHeld - $heldLive));
                $bulk[] = $mk('catalog.bulk_archive', 'ri-archive', 'bulkArchive', $freeLive, $whys($pickedN - $nLive > 0 ? __('catalog.bulk_why_unpublished', ['count' => $pickedN - $nLive]) : null, $heldLive));
                $bulk[] = $mk('catalog.bulk_category', 'ri-folder-transfer', 'openCategory', $freeN, $whys(null, $nHeld));
            }
            if ($may['delete'] ?? false) {
                $bulk[] = $mk('catalog.bulk_trash', 'ri-delete-bin', 'bulkTrash', $freeN, $whys(null, $nHeld), 'danger');
            }
            // the line under the bar names only the first action that leaves rows out
            foreach ($bulk as $action) {
                if ($action['why'] !== null) {
                    $bulkSkip = __('catalog.bulk_skipped', ['label' => $action['name'], 'count' => $num($pickedN - $action['ok']), 'why' => $action['why']]);
                    break;
                }
            }
        }
    }
@endphp
@php
    $lockMark = \Illuminate\Support\Facades\Blade::render('<x-bs-admin::icon name="ri-lock" class="size-4" />');
    // what a held row's menu item says when pressed: told on the spot, the server is not asked
    $heldToast = fn (string $said): Js => Js::from(['text' => $said, 'icon' => $lockMark, 'stay' => true, 'close' => __('admin.close')]);
@endphp
<div class="catalog-index flex flex-col gap-3">

    <x-bs-admin::screen-head :title="$title" gap="0.75rem"
        :crumb="[['label' => $title, 'url' => route('admin.catalog.index')], ['label' => __('admin.list')]]"
        :desc="__('catalog.desc')" :mdesc="__('catalog.mdesc')"
        :guide="\App\Modules\Admin\Support\Guide\ScreenGuide::print('products', $title)">
        @if ($canWrite)
            <x-bs-admin::button color="primary" class="shrink-0" :href="route('admin.catalog.create')" data-guide="add"
                :label="__('catalog.create_new')" :short="__('admin.list.add_short')">
                <x-bs-admin::icon name="ri-add" class="size-4" />
            </x-bs-admin::button>
        @endif
    </x-bs-admin::screen-head>

    @unless ($failed)
        <section aria-label="{{ __('catalog.role_aria') }}" data-role-strip class="flex flex-wrap items-center gap-x-2.5 gap-y-1.5 rounded-md border border-border bg-surface px-3.5 py-2 text-small text-text">
            <x-bs-admin::icon name="ri-shield-user" class="size-ic shrink-0 text-primary-text" />
            <span class="inline-flex items-center whitespace-nowrap rounded-full bg-primary/12 px-2.5 py-0.5 text-caption font-bold text-primary-text">{{ $stripRole }}</span>
            {{-- board 08: the mode group never wraps, so «· Đổi» never falls onto a line of its own; below 600 it takes a
                 full row and the chip's own text wraps, «Đổi» staying on its last line. With «Đổi» the row keeps 4px below it,
                 so the button's 44px tap area does not reach into the sentence on the next line. --}}
            <span data-mode-group class="inline-flex min-w-0 flex-nowrap items-center gap-x-2 max-[599.98px]:basis-full max-[599.98px]:items-baseline-last {{ $stripSettings ? 'mb-1' : '' }}" title="{{ $modeTip }}">
                <span data-mode-chip class="inline-flex min-h-6 min-w-0 max-w-full items-center gap-1 rounded-full bg-primary/10 px-2 py-0.5 text-caption font-semibold text-primary-text">
                    <x-bs-admin::icon :name="$selling ? 'ri-shopping-bag-3' : 'ri-presentation'" class="size-[calc(0.8125rem+var(--user-text-boost))] shrink-0" />{{ __('catalog.mode_chip_'.$stripMode) }}
                </span>
                <span class="sr-only">{{ $modeTip }}</span>
                @if ($stripSettings)
                    <span class="shrink-0 text-text-muted" aria-hidden="true">·</span>
                    <x-bs-admin::button variant="ghost" color="primary" size="sm" class="-my-2 shrink-0" :href="route('admin.settings.catalog').'#selling-mode'" data-mode-change
                        aria-label="{{ __('catalog.mode_change_aria') }}" title="{{ __('catalog.mode_change_aria') }}">{{ __('catalog.mode_change') }}</x-bs-admin::button>
                @endif
            </span>
            <span class="min-w-0 flex-[1_1_16.25rem] [overflow-wrap:anywhere]">{{ $canManage ? __('catalog.role_text_manage') : __('catalog.role_text_view') }}</span>
        </section>
    @endunless

    @if ($readOnly && ! $failed)
        <x-bs-admin::read-only-strip :title="__('catalog.ro_title')" :text="\App\Modules\Admin\Support\UpgradeInvitation::words('catalog.ro_text', $upsell)" :offer="$upsell" />
    @endif

    @if ($failed)
        <x-bs-admin::card flush role="alert" data-state="error" class="min-w-0 p-6 text-center">
            <x-bs-admin::icon name="ri-wifi-off" class="mx-auto size-8 text-text-muted" />
            <h2 class="m-0 mt-2 text-[calc(1.125rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __('catalog.error_title') }}</h2>
            <p class="m-0 mt-1 text-body text-text-muted">{{ __('catalog.error_text') }}</p>
            <x-bs-admin::button color="primary" class="mt-4" wire:click="$refresh">
                <x-bs-admin::icon name="ri-refresh" class="size-4" /> {{ __('catalog.error_retry') }}
            </x-bs-admin::button>
        </x-bs-admin::card>
    @elseif ($counts['all'] === 0 && (! $canManage || $counts['trash'] === 0))
        <x-bs-admin::card flush role="status" data-state="empty" class="min-w-0 p-6 text-center">
            <x-bs-admin::icon name="ri-box-3" class="mx-auto size-8 text-text-muted" />
            <h2 class="m-0 mt-2 text-[calc(1.125rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __('catalog.empty_title') }}</h2>
            <p class="m-0 mt-1 text-body text-text-muted">{{ $canWrite ? __('catalog.empty_text_manage') : ($readOnly ? \App\Modules\Admin\Support\UpgradeInvitation::words('catalog.ro_empty_text', $upsell) : __('catalog.empty_text_view')) }}</p>
            @if ($canWrite)
                <x-bs-admin::button color="primary" class="mt-4" :href="route('admin.catalog.create')">
                    <x-bs-admin::icon name="ri-add" class="size-4" /> {{ __('catalog.empty_add_first') }}
                </x-bs-admin::button>
            @endif
        </x-bs-admin::card>
    @else
    <div class="min-w-0 min-[600px]:rounded-md min-[600px]:border min-[600px]:border-border min-[600px]:bg-surface min-[600px]:pb-4 min-[600px]:shadow-card">
        <x-bs-admin::group-row :groups="$groups" :active="$tab" model="tab" :label="__('catalog.groups_label')" data-guide="tabs" />

        {{-- What shows on each product follows the list's own width: below 600 the member's card choice, 600–899
             every detail, from 900 their column choice (both kept in their own preferences). --}}
        <div class="@container/lt flex min-w-0 flex-col"
             x-data="{
                 mode: 'cols',
                 xv: false,
                 lowH: false,
                 fold: '',
                 seen: '',
                 ro: null,
                 lowMq: null,
                 onLow: null,
                 destroy() { this.ro?.disconnect(); this.lowMq?.removeEventListener('change', this.onLow); },
                 size(force = false) { const w = this.$refs.rows?.clientWidth ?? 0, rem = parseFloat(getComputedStyle(document.documentElement).fontSize) || 16, boost = window.bsListFold.boostPx(), low = window.matchMedia('(max-height:500px)').matches, key = w + ':' + boost + ':' + low; if (! force && key === this.seen) { return; } this.seen = key; this.lowH = low; this.mode = w < 37.5 * rem ? 'card' : (w < 56.25 * rem ? 'line' : 'cols'); this.foldCols(rem, boost); this.fitXv(rem, boost); },
                 {{-- the row's "Xem" button shows from 600 on: always on a card line, and in the table only while the name column keeps 340px (+6px per pixel of text boost) after the button takes its room, measured as if the button were not there so showing it cannot flip the decision; a short landscape screen has none --}}
                 fitXv(rem, boost) { const main = this.$refs.rows?.querySelector('.list-rows .list-hd .list-c-main'); let back = 0; this.$refs.rows?.querySelectorAll('[data-row-view]').forEach((b) => { if (b.getClientRects().length) { back = Math.max(back, b.getBoundingClientRect().width + (parseFloat(getComputedStyle(b.parentElement).columnGap) || 0)); } }); this.xv = this.mode === 'cols' && !! main && main.getBoundingClientRect().width + back - 6 * rem >= 340 + 6 * boost; },
                 get xvVis() { return ! this.lowH && (this.mode === 'line' || (this.mode === 'cols' && this.xv)); },
                 {{-- as the table narrows or the text grows, the label, category, stock and price columns fold into the line under the name (in that order) until the name keeps the shared minimum; from a 1366px window up they stand as columns only within what the table gained over its width at 1366 (at 1366 itself all four sit under the name, price under the path); one pass: clear the fold, read every width, write the fold once --}}
                 foldCols(rem, boost) {
                     const list = this.$refs.rows?.querySelector('.list-rows'), head = list?.querySelector('.list-hd'), main = head?.querySelector('.list-c-main');
                     if (! list || ! main) { return; }
                     let out = [];
                     if (this.mode === 'cols') {
                         list.removeAttribute('data-fold');
                         const cols = ['badge', 'cat', 'stock', 'price'].map((k) => [k, head.querySelector('.list-c-' + k)?.getBoundingClientRect().width ?? 0]);
                         out = window.bsListFold.nameFold(main.getBoundingClientRect().width - 3.75 * rem, cols, boost);
                         out = out.concat(window.bsListFold.wideFold(window.bsListFold.wideSpare(list), cols, out));
                     }
                     this.fold = out.join(' ');
                     this.fold === '' ? list.removeAttribute('data-fold') : list.setAttribute('data-fold', this.fold);
                 },
                 show(k) { return this.mode === 'line' || (this.mode === 'cols' ? this.$wire.cols : this.$wire.card).includes(k); },
                 get vSku() { return this.mode !== 'card' || this.$wire.card.includes('sku'); },
                 get vCat() { return this.show('cat'); },
                 get vSlug() { return this.mode !== 'card' || this.$wire.card.includes('slug'); },
                 get vLangs() { return this.mode !== 'card' || this.$wire.card.includes('tr'); },
                 get vPrice() { return this.$wire.cols.includes('price'); },
                 get vQty() { return this.$wire.cols.includes('stock'); },
                 get vBadge() { return this.$wire.cols.includes('badge'); },
                 hidden() { const off = {{ Js::from($hiddenAlways) }}; return (this.mode === 'cols' ? ['cat', 'price', 'stock', 'badge'].filter(k => ! this.$wire.cols.includes(k)) : []).concat(off).join(' '); },
                 rowAt: null,
                 refocus(row) {
                     // a row that turned held, or free again, was drawn anew: a focus it had goes to its name
                     if (this.rowAt !== row.dataset.rowUlid || (document.activeElement && document.activeElement !== document.body)) return;
                     ['a.list-name', '[data-guide=row-more]'].map((q) => row.querySelector(q)).find((el) => el && el.getClientRects().length > 0)?.focus();
                 },
                 copy(url) { (navigator.clipboard ? navigator.clipboard.writeText(url) : Promise.reject()).then(() => window.bsToast({ text: {{ Js::from(__('catalog.copied')) }}.replace(':url', url) }), () => {}); },
             }"
             x-on:focusin="rowAt = $event.target.closest('[data-row-ulid]')?.dataset.rowUlid ?? null"
             x-on:pointerdown.window="$event.target.closest('[data-row-ulid]') || (rowAt = null)"
             x-init="size(true); ro = new ResizeObserver(() => size()); ro.observe($el); lowMq = window.matchMedia('(max-height:500px)'); onLow = () => size(true); lowMq.addEventListener('change', onLow); $watch('$wire.cols', () => $nextTick(() => size(true))); $wire.$hook('commit', ({ succeed }) => succeed(() => $nextTick(() => size(true))))">
            <div class="flex flex-col gap-3 pb-3 min-[600px]:px-4 min-[600px]:pt-4 min-[900px]:pt-3 @min-[40rem]/lt:flex-row @min-[40rem]/lt:items-center">
                <div class="min-w-0 text-body @min-[40rem]/lt:min-w-45 @min-[40rem]/lt:flex-[0_1_16.25rem]">
                    <x-bs-admin::search id="catalog-search" :label="__('catalog.search_label')" :placeholder="__('catalog.search_hint')"
                        :clear-label="__('catalog.search_clear')" clear-action="$set('search', '')" :clear-on="trim($search) !== ''" wire:model.live.debounce.300ms="search" data-guide="search" />
                </div>
                <x-bs-admin::tool-row class="@min-[40rem]/lt:min-w-min @min-[40rem]/lt:flex-1">
                    @if ($canManage && $pageUlids !== [])
                        <div class="min-w-0 @min-[56.25rem]/lt:hidden">
                            <x-bs-admin::list.check :checked="$allState" :label="$selLabel" :aria-label="$selAria" visible wire:click="{{ $selectCall }}" data-guide="bulk-all" />
                        </div>
                    @endif
                    <x-bs-admin::filter-panel opens="sheet" row-from="list" class="ms-auto flex-nowrap @min-[40rem]/lt:ms-0 @min-[40rem]/lt:flex-[1_1_0]" :sections="$sections"
                        :active="$filterCount" :active-narrow="$filterCountNarrow" clear="clearAllFilters" :clear-closes="true" :results="__('catalog.show_n', ['n' => $fmt($matchCount), 'unit' => $noun])" />
                    <x-bs-admin::sort-menu :options="$sortOptions" :active="$sortOn" :lit="! $sortIsDefault" set="setSort" />
                    <x-bs-admin::cols-menu class="hidden @min-[56.25rem]/lt:block" id="catalog-cols" :selected="$cols"
                        :options="collect($colOptions)->mapWithKeys(fn (string $k): array => [$k => __('catalog.col_opt_'.$k)])->all()"
                        :locked="[__('catalog.col_product'), __('catalog.status_label'), __('admin.actions')]" />
                </x-bs-admin::tool-row>
            </div>

            <x-bs-admin::filter-status class="-mx-3 -mt-1 mb-2 min-[600px]:mx-1" :group="$groupLabel"
                :summary="$filtering ? __('catalog.match_of', ['n' => $fmt($matchCount), 'm' => $fmt($counts[$tab] ?? 0), 'unit' => $noun]) : null"
                :chips="$chips" :clear="$filtering ? 'clearAllFilters' : null" />

            @if ($tab === 'trash')
                <x-bs-admin::trash-note class="min-[600px]:mx-4" :text="__($readOnly ? 'catalog.ro_trash_note' : 'catalog.trash_auto_note', ['days' => \App\Modules\Catalog\Support\ProductTrash::DAYS])" />
            @endif

            @if ($pickedN > 0 && $bulk !== [])
                <x-bs-admin::list.bulk :label="__('catalog.bulk_region')" :status="__('catalog.bulk_selected', ['count' => $num($pickedN)])" :clear-label="__('catalog.bulk_clear')" :skip="$bulkSkip">
                    @foreach ($bulk as $action)
                        <x-bs-admin::button size="sm" variant="soft" :color="$action['color']" :title="$action['title']" aria-disabled="{{ $action['ok'] > 0 ? 'false' : 'true' }}"
                            x-on:click="{{ $action['click'] }}">
                            <x-bs-admin::icon :name="$action['icon']" class="size-4" /> {{ $action['label'] }}
                        </x-bs-admin::button>
                    @endforeach
                </x-bs-admin::list.bulk>
            @endif

            <div x-ref="rows" class="min-w-0 @max-[56.25rem]/lt:order-3 max-[599.98px]:rounded-md max-[599.98px]:border max-[599.98px]:border-border max-[599.98px]:bg-surface max-[599.98px]:[&_.list-g]:border-t-0">
            <x-bs-admin::list :label="__('catalog.list_label')" kind="catalog" :data-hide="$hideNow" x-bind:data-hide="hidden()" x-bind:data-fold="fold">

                <x-bs-admin::list.head>
                    @if ($canManage)
                        <x-bs-admin::list.cell head col="chk">
                            @if ($pageUlids !== [])
                                <x-bs-admin::list.check :checked="$allState" :label="__('catalog.bulk_sel_header', ['n' => $num(count($pageUlids))])" wire:click="{{ $selectCall }}" />
                            @endif
                        </x-bs-admin::list.cell>
                    @endif
                    <x-bs-admin::list.cell head col="main" :sort="$ariaSort('name')">
                        <x-bs-admin::list.sort :active="$sortOn === 'name'" dir="asc" wire:click="sortBy('name')">{{ __('catalog.col_product') }}</x-bs-admin::list.sort>
                    </x-bs-admin::list.cell>
                    <x-bs-admin::list.cell head col="cat">{{ __('catalog.col_opt_cat') }}</x-bs-admin::list.cell>
                    @if ($priced)
                        <x-bs-admin::list.cell head col="price" :sort="$ariaPrice">
                            <x-bs-admin::list.sort :active="in_array($sortOn, ['price_asc', 'price_desc'], true)" :dir="$sortOn === 'price_desc' ? 'desc' : 'asc'" wire:click="setSort('{{ $priceNext }}')">{{ __('catalog.col_price') }}</x-bs-admin::list.sort>
                        </x-bs-admin::list.cell>
                    @endif
                    @if ($selling)
                        <x-bs-admin::list.cell head col="stock" :sort="$ariaSort('stock_asc')">
                            <x-bs-admin::list.sort :active="$sortOn === 'stock_asc'" dir="asc" wire:click="sortBy('stock_asc')">{{ __('catalog.col_opt_stock') }}</x-bs-admin::list.sort>
                        </x-bs-admin::list.cell>
                    @endif
                    <x-bs-admin::list.cell head col="badge">{{ __('catalog.col_opt_badge') }}</x-bs-admin::list.cell>
                    <x-bs-admin::list.cell head col="st" :sort="$ariaSort('updated')">
                        <x-bs-admin::list.sort :active="$sortOn === 'updated'" dir="desc" wire:click="sortBy('updated')">{{ $trashSort ? __('catalog.trash_tab') : __('catalog.status_label') }}</x-bs-admin::list.sort>
                    </x-bs-admin::list.cell>
                    <x-bs-admin::list.cell head col="act">{{ __('admin.actions') }}</x-bs-admin::list.cell>
                </x-bs-admin::list.head>

                @forelse ($rows as $product)
                    @php
                        $t = $product->translations->firstWhere('locale', $locale);
                        $name = $t?->name ?? __('catalog.untitled');
                        $thumbnail = $product->images->first()?->media;
                        $primary = $product->primaryCategory();
                        $categoryName = $primary?->translations->firstWhere('locale', $locale)?->name;
                        $categoryPath = $primary === null ? null : ($tree?->pathOf($primary->id) ?? $categoryName);
                        $trashed = $product->trashed();
                        // somebody else has it open in the editor: the row only shows it (the server refuses the rest)
                        $held = $holds[$product->id] ?? null;
                        $langHas = $product->translations->pluck('locale')->all();
                        // each language opens its own version in the editor: to write it, or to read a written one for a member
                        // who may only view; a trashed row and a version not written yet (for that member) say why not
                        $langWhy = $readOnly ? __('catalog.ro_lang_why') : ($held['why'] ?? ($trashed ? __('entries.lc_why_trashed') : __('entries.lc_why_view_only', ['noun' => __('catalog.noun_one')])));
                        $langOnly = $held !== null ? [] : ($canWrite ? null : $langHas);
                        $langHref = $trashed ? null : fn (string $lc): string => route('admin.catalog.edit', ['ulid' => $product->ulid] + ($lc === $locale ? [] : ['locale' => $lc]));
                        $imageCount = $num((int) $product->getAttribute('images_n'));
                        // the address PathBuilder composes for this product (the site's permalink preset), in the default language
                        $path = $t?->slug ? $paths->publicUrl($paths->forProduct($primary, $t->slug, $locale), $locale) : null;
                        $fullUrl = $path === null ? null : $publicOrigin.$path;
                        // what the labels read: the address without its scheme (the copy and the link keep it)
                        $fullShown = $fullUrl === null ? null : (string) preg_replace('#^https?://#', '', $fullUrl);
                        // the quick edits: name and address of the default language, a live row of a member who manages products
                        // a row whose typed text was refused as held keeps its field, so the element it is in too
                        $typed = $held !== null && $typedUlid === $product->ulid;
                        $quickEdit = $canWrite && ! $trashed && $t !== null && ($held === null || $typed);
                        $canStart = $quickEdit && $held === null;
                        $slugLeaf = $t?->slug;
                        $slugPrefix = ($path !== null && $slugLeaf) ? \Illuminate\Support\Str::beforeLast($path, $slugLeaf) : '/';
                        // the row keeps its identity (and what is typed in it): x-data names only the product, so a morph
                        // never rebuilds it; the fields start from data-name / data-slug and follow them when not open
                        // a held row is another row to the browser: its quick edits start afresh when it is free again
                        $rowKey = 'product-'.$product->ulid.($held !== null && ! $typed ? '-held' : '');
                        $rowX = $quickEdit ? strtr(<<<'JS'
{
                                ulid: @ULID@,
                                editing: false, value: '', orig: '', err: '',
                                slugEditing: false, slugValue: '', slugOrig: '', slugErr: '',
                                cancel: false, byKey: false, busy: false, from: '.list-qe',
                                init() {
                                    const follow = () => { const d = this.$el.dataset; if (! this.editing && d.name !== undefined) { this.value = this.orig = d.name } if (! this.slugEditing && d.slug !== undefined) { this.slugValue = this.slugOrig = d.slug } }
                                    follow()
                                    new MutationObserver(follow).observe(this.$el, { attributes: true, attributeFilter: ['data-name', 'data-slug'] })
                                    this.$el.addEventListener('list-quick-edit', () => { this.from = '.list-qe'; this.editing = true; this.cancel = false; this.err = '' })
                                    this.$el.addEventListener('list-slug-edit', () => { this.from = '.list-more [aria-haspopup]'; this.slugEditing = true; this.cancel = false; this.slugErr = ''; this.$nextTick(() => { this.$refs.slugInput.focus(); this.$refs.slugInput.select() }) })
                                },
                                back() { if (this.byKey) { const ulid = this.ulid, from = this.from; this.$nextTick(() => { const row = document.querySelector('[data-row-ulid=' + JSON.stringify(ulid) + ']'); const shown = (el) => el && el.getClientRects().length > 0; const to = [from, '.list-name', '.list-qe'].map((q) => row?.querySelector(q)).find(shown); to?.focus() }) } this.byKey = false },
                                stay(r, field) { const key = this.byKey; this.byKey = false; if (r.held && ! key) { return } this.$nextTick(() => field.focus()) },
                                async saveName() {
                                    if (this.busy) { return }
                                    if (this.cancel || this.value.trim() === this.orig) { this.value = this.orig; this.err = ''; this.editing = false; this.cancel = false; this.back(); return }
                                    this.busy = true
                                    const r = await $wire.saveName(this.ulid, this.value)
                                    this.busy = false
                                    if (r.ok) { this.orig = this.value = r.name; this.err = ''; this.editing = false; this.back(); return }
                                    if (r.keep) { this.err = r.error; this.stay(r, this.$refs.nameInput); return }
                                    this.value = r.name || this.orig; this.err = ''; this.editing = false; this.back()
                                },
                                async saveSlug() {
                                    if (this.busy) { return }
                                    if (this.cancel || this.slugValue.trim() === this.slugOrig) { this.slugValue = this.slugOrig; this.slugErr = ''; this.slugEditing = false; this.cancel = false; this.back(); return }
                                    this.busy = true
                                    const r = await $wire.saveSlug(this.ulid, this.slugValue)
                                    this.busy = false
                                    if (r.ok) { this.slugOrig = this.slugValue = r.slug; this.slugErr = ''; this.slugEditing = false; this.back(); return }
                                    if (r.keep) { this.slugErr = r.error; if (r.slug) { this.slugValue = r.slug } this.stay(r, this.$refs.slugInput); return }
                                    this.slugValue = this.slugOrig; this.slugErr = ''; this.slugEditing = false; this.back()
                                }
                            }
JS, ['@ULID@' => (string) Js::from($product->ulid)]) : '{}';
                        // price: the sale state comes from SQL (on_sale), the old price shows struck through beside it
                        $onSale = (bool) $product->getAttribute('on_sale');
                        $noPrice = $product->price === null;
                        $priceText = $noPrice ? __('catalog.price_ask') : $money($onSale ? (int) $product->sale_price : (int) $product->price);
                        $oldText = $onSale ? $money((int) $product->price) : null;
                        $saleEnd = $clock($product->sale_ends_at);
                        $priceTip = $onSale
                            ? ($saleEnd !== null ? __('catalog.price_sale_tip', ['date' => $saleEnd, 'price' => $oldText]) : __('catalog.price_sale_tip_open', ['price' => $oldText]))
                            : ($noPrice ? __('catalog.price_ask_tip', ['button' => $button]) : null);
                        $stockKind = $product->stock === null ? 'none' : ($product->stock === 0 ? 'out' : ($product->stock <= 5 ? 'low' : 'in'));
                        $stockText = $stockKind === 'none' ? __('catalog.stock_none') : ($stockKind === 'out' ? __('catalog.stock_out') : __('catalog.stock_left', ['n' => $num((int) $product->stock)]));
                        $stockIcon = ['out' => 'ri-close-circle', 'low' => 'ri-error-warning', 'in' => 'ri-checkbox-circle', 'none' => 'ri-subtract'][$stockKind];
                        $tags = array_values(array_filter([
                            $product->is_featured ? ['k' => 'featured', 'l' => __('catalog.tag_featured'), 'icon' => 'ri-star'] : null,
                            $product->is_bestseller ? ['k' => 'best', 'l' => __('catalog.tag_best'), 'icon' => 'ri-fire'] : null,
                        ]));
                        // the last edit (a trashed row: the day it went to the Trash)
                        $stamp = $trashed ? $product->deleted_at : $product->updated_at;
                        $stampText = $clock($stamp);
                        $isLate = in_array($product->ulid, $late, true);
                        $whenText = $stampText === null ? null : ($trashed ? ($isLate ? __('catalog.ro_trash_late') : __('catalog.trash_days_left', ['n' => \App\Modules\Catalog\Support\ProductTrash::daysLeft($stamp, $nowAt)])) : __('catalog.updated_at', ['date' => $stampText]));
                        $whenTitle = $stampText === null ? null : ($trashed ? __('catalog.trashed_at_title', ['date' => $stampText]) : __('catalog.updated_full', ['date' => $stampText]));
                        $whenCard = $trashed || $stamp === null ? $whenText : $editedShort($stamp);
                        // the row's «Xem»: the live page, else the preview in a language the product has; while the plan
                        // takes the products off the website, the preview for a published one too
                        $isLive = ! $trashed && ! $readOnly && $product->status === 'published' && $fullUrl !== null;
                        $previewLocale = $t !== null ? null : collect($locales)->first(fn ($l) => in_array($l, $langHas, true));
                        $heldUrl = $held === null ? null : ($isLive ? $fullUrl : ($t !== null || $previewLocale !== null ? route('admin.catalog.preview', array_filter(['ulid' => $product->ulid, 'locale' => $previewLocale])) : null));
                        // taken down at its end time (board 08): «Hết hạn dd/mm/yyyy» under the pill and in the card's line; the pill stays
                        $expiredText = $trashed || $product->status !== 'archived' || $product->expires_at === null || $product->expires_at->isFuture()
                            ? null : __('catalog.list_expired', ['date' => app(\App\Modules\Tenancy\Context\SiteTime::class)->forDisplay($product->expires_at)?->format('d/m/Y')]);
                    @endphp
                    <x-bs-admin::list.row wire:key="{{ $rowKey }}" data-row-ulid="{{ $product->ulid }}" :selected="in_array($product->ulid, $picked, true)" :data-name="$quickEdit ? $name : null" :data-slug="$quickEdit ? ($slugLeaf ?? '') : null" x-data="{{ $rowX }}" :x-init="$canManage && ! $trashed ? '$nextTick(() => refocus($el))' : null">
                        @if ($canManage)
                            <x-bs-admin::list.cell col="chk">
                                <x-bs-admin::list.check :checked="in_array($product->ulid, $picked, true)" :label="__('catalog.bulk_sel_named', ['name' => $name])" wire:click="toggleSelect(['{{ $product->ulid }}'])" data-guide="row-check" />
                            </x-bs-admin::list.cell>
                        @endif
                        <x-bs-admin::list.cell col="main">
                            <div class="flex items-start gap-3">
                                @if ($thumbnail !== null)
                                    <img src="{{ $urls->url($thumbnail->storage_key, 96) }}" alt="" title="{{ __('catalog.thumb_n', ['n' => $imageCount]) }}" loading="lazy" class="size-12 shrink-0 rounded border border-border object-cover">
                                @else
                                    <span class="flex size-12 shrink-0 items-center justify-center rounded border border-border bg-surface-muted text-placeholder" title="{{ __('catalog.thumb_none') }}" aria-hidden="true">
                                        <x-bs-admin::icon name="image" class="size-5" />
                                    </span>
                                @endif
                                <div class="min-w-0 flex-1">
                                    <div @if ($quickEdit) x-show="! editing" @endif>
                                    <x-bs-admin::list.name data-guide="row-open" :href="$held !== null ? $heldUrl : ($canManage && ! $trashed ? route('admin.catalog.edit', ['ulid' => $product->ulid]) : null)" :external="$held !== null" :act="$canManage && $trashed ? 'trashedNote' : null"
                                            :quick-edit="$canStart ? __('catalog.quick_edit_named', ['name' => $name]) : null">{{ $name }}</x-bs-admin::list.name>
                                    </div>
                                    @if ($quickEdit)
                                        <input type="text" x-ref="nameInput" x-show="editing" x-cloak x-model="value" class="list-in" maxlength="1000"
                                            aria-label="{{ __('catalog.name_input_label') }}" x-bind:aria-invalid="err !== ''"
                                            x-effect="if (editing) { $nextTick(() => { $refs.nameInput.focus(); $refs.nameInput.select() }) }"
                                            @keydown.enter.prevent="cancel = false; byKey = true; $el.blur()"
                                            @keydown.escape.prevent.stop="cancel = true; byKey = true; $el.blur()"
                                            @blur="saveName()">
                                        <p x-show="editing && err !== ''" x-cloak role="alert" class="mt-1 flex items-start gap-1 text-caption text-danger-text"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 size-3.5 shrink-0" /><span x-text="err"></span></p>
                                    @endif
                                    <x-bs-admin::list.meta>
                                        <span class="list-m" data-for="sku" x-show="vSku" title="{{ __('catalog.sku_title') }}">
                                            @if ($product->sku !== null){{ __('catalog.sku_meta', ['sku' => $product->sku]) }}@else<span class="text-text-muted">{{ __('catalog.sku_none') }}</span>@endif
                                        </span>
                                        @if ($path !== null)
                                            <span class="list-m inline-flex items-center gap-1" data-for="slug" x-show="vSlug{{ $quickEdit ? ' && ! slugEditing' : '' }}">
                                                @if ($canStart)
                                                    <button type="button" class="list-path list-slug-btn font-mono [overflow-wrap:anywhere]" title="{{ __('catalog.slug_edit_hint', ['url' => $fullShown]) }}"
                                                        x-on:click="from = '.list-slug-btn'; slugEditing = true; cancel = false; slugErr = ''; $nextTick(() => { $refs.slugInput.focus(); $refs.slugInput.select() })">{{ $path }}</button>
                                                @else
                                                    <span class="font-mono [overflow-wrap:anywhere]" title="{{ $path }}">{{ $path }}</span>
                                                @endif
                                                @unless ($trashed)
                                                    <button type="button" class="list-cpy" title="{{ __('catalog.copy_slug') }}" aria-label="{{ __('catalog.copy_slug_aria', ['url' => $fullShown]) }}"
                                                        x-on:click="copy({{ Js::from($fullUrl) }})">
                                                        <x-bs-admin::icon name="ri-file-copy" class="size-ic" />
                                                    </button>
                                                @endunless
                                            </span>
                                        @endif
                                        @if ($quickEdit && $path !== null)
                                            <span class="list-m w-full" x-show="slugEditing" x-cloak>
                                                <span class="inline-flex w-full items-center gap-0.5 font-mono text-caption">
                                                    <span class="whitespace-nowrap text-placeholder">{{ $slugPrefix }}</span>
                                                    <input type="text" x-ref="slugInput" x-model="slugValue" maxlength="1000" aria-label="{{ __('catalog.slug_input_label') }}" x-bind:aria-invalid="slugErr !== ''"
                                                        @keydown.enter.prevent="cancel = false; byKey = true; $el.blur()"
                                                        @keydown.escape.prevent.stop="cancel = true; byKey = true; $el.blur()"
                                                        @blur="saveSlug()"
                                                        class="min-h-tap-cell min-w-0 flex-1 rounded border border-primary-text bg-surface px-1">
                                                </span>
                                                <span x-show="slugErr !== ''" role="alert" class="mt-1 flex items-start gap-1 font-sans text-caption text-danger-text"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 size-3.5 shrink-0" /><span x-text="slugErr"></span></span>
                                            </span>
                                        @endif
                                        {{-- the price stands right under the SKU and path (a line of its own while the table folds it in) --}}
                                        @if ($priced)
                                            <span class="list-m" data-for="price" x-show="vPrice">{{ $priceText }}@if ($oldText !== null) <span class="list-old">{{ __('catalog.price_old_card', ['price' => $oldText]) }}</span>@endif</span>
                                        @endif
                                        <x-bs-admin::list.langs :locales="$locales" :source="$locale" :name="$name" show="vLangs"
                                            :has="$langHas" :only="$langOnly" :view="! $canWrite" :note="! $trashed"
                                            :href="$langHref"
                                            :why="$langWhy" />
                                        @if ($selling)
                                            <span class="list-m" data-for="stock" x-show="vQty">{{ $stockText }}</span>
                                        @endif
                                        <span class="list-m" data-for="cat" x-show="vCat">{{ $categoryName ?? __('catalog.cat_none') }}</span>
                                        @if ($tags !== [])
                                            <span class="list-m" data-for="badge" x-show="vBadge">{{ collect($tags)->pluck('l')->implode(', ') }}</span>
                                        @endif
                                        @if ($expiredText)
                                            <span class="list-m" data-for="when" data-expired>{{ $expiredText }}</span>
                                        @endif
                                        @if ($whenCard)
                                            <span class="list-m" data-for="when">{{ $whenCard }}</span>
                                        @endif
                                        <x-bs-admin::list.langs part="note" :locales="$locales" :source="$locale" :name="$name" :has="$langHas" :note="! $trashed" />
                                    </x-bs-admin::list.meta>
                                </div>
                            </div>
                            {{-- below 400 the language chips and the missing-language note move under the picture, full width --}}
                            @if (count($locales) > 1)
                                <div class="list-langs2">
                                    <x-bs-admin::list.langs :locales="$locales" :source="$locale" :name="$name" show="vLangs"
                                        :has="$langHas" :only="$langOnly" :view="! $canWrite" :note="! $trashed"
                                        :href="$langHref"
                                        :why="$langWhy" />
                                </div>
                            @endif
                        </x-bs-admin::list.cell>

                        <x-bs-admin::list.cell col="cat">
                            <span class="list-ell" title="{{ $categoryPath ?? '' }}">{{ $categoryName ?? __('catalog.cat_none') }}</span>
                        </x-bs-admin::list.cell>
                        @if ($priced)
                            <x-bs-admin::list.cell col="price" :title="$priceTip">
                                <span class="sp-pr" data-k="{{ $noPrice ? 'ask' : 'v' }}">{{ $priceText }}</span>
                                @if ($oldText !== null)<span class="sp-old">{{ $oldText }}</span>@endif
                            </x-bs-admin::list.cell>
                        @endif
                        @if ($selling)
                            <x-bs-admin::list.cell col="stock">
                                <span class="sp-stk" data-k="{{ $stockKind }}"><x-bs-admin::icon :name="$stockIcon" class="size-ic shrink-0" />{{ $stockText }}</span>
                            </x-bs-admin::list.cell>
                        @endif
                        <x-bs-admin::list.cell col="badge">
                            <span class="sp-tags">
                                @forelse ($tags as $tag)
                                    <span class="sp-tag" data-k="{{ $tag['k'] }}"><x-bs-admin::icon :name="$tag['icon']" class="size-[calc(0.75rem+var(--user-text-boost))] shrink-0" />{{ $tag['l'] }}</span>
                                @empty
                                    <span class="sp-none">—</span>
                                @endforelse
                            </span>
                        </x-bs-admin::list.cell>

                        <x-bs-admin::list.cell col="st">
                            <div class="list-stw">
                                @if ($canWrite && ! $trashed && $held === null)
                                    <div x-data="{ open: false, up: false, close(back) { this.open = false; if (back) { this.$refs.pill.focus() } } }" x-on:click.outside="open = false" x-on:keydown.escape="if (open) { $event.stopPropagation(); close(true) }" class="relative inline-block">
                                        <x-bs-admin::status-pill button x-ref="pill" :status="$product->status" aria-haspopup="menu" x-bind:aria-expanded="open.toString()" aria-label="{{ __('catalog.status_pill_name', ['status' => $statusText($product->status)]) }}" title="{{ __('catalog.status_menu_label') }}"
                                            x-on:click="up = window.innerHeight - $el.getBoundingClientRect().bottom < 240; open = ! open; open && $nextTick(() => $focus.within($refs.menu).first())">{{ $statusText($product->status) }}</x-bs-admin::status-pill>
                                        <x-bs-admin::list.menu class="list-stm absolute left-0 z-30 mt-1 w-64 max-w-[calc(100vw-2rem)] rounded-lg border border-border bg-surface p-1 shadow-lg" x-bind:class="up && 'bottom-full mb-1 mt-0'" :label="__('catalog.status_menu_label')" on-open>
                                            {{-- the menu's own name says the same, so a screen reader hears it once --}}
                                            <div class="list-lmh" aria-hidden="true">{{ __('catalog.status_menu_label') }}</div>
                                            @foreach ($statusMoves[$product->status] as $move)
                                                <button type="button" role="menuitem" x-on:click="$wire.setStatus({{ Js::from($product->ulid) }}, {{ Js::from($move) }})" class="list-mi rounded">
                                                    <x-bs-admin::status-pill dot :status="$move" />
                                                    <span class="flex min-w-0 flex-col text-left">
                                                        <span class="font-medium">{{ __('catalog.move_'.$move) }}</span>
                                                        <span class="text-caption text-text-muted">{{ __('catalog.move_'.$move.'_hint') }}</span>
                                                    </span>
                                                </button>
                                            @endforeach
                                        </x-bs-admin::list.menu>
                                    </div>
                                @else
                                    <x-bs-admin::status-pill :status="$product->status">{{ $statusText($product->status) }}</x-bs-admin::status-pill>
                                @endif
                            </div>
                            @if ($whenText)
                                <div class="list-st-meta" title="{{ $whenTitle }}">
                                    <x-bs-admin::icon name="ri-history" class="size-3 shrink-0" />
                                    <span>{{ $whenText }}</span>
                                </div>
                            @endif
                            @if ($expiredText)
                                <div class="list-st-meta" data-expired>
                                    <span>{{ $expiredText }}</span>
                                </div>
                            @endif
                            @if ($held !== null)
                                <div class="list-lk" data-guide="row-lock" title="{{ $held['tip'] }}">
                                    <x-bs-admin::icon name="ri-lock" class="size-3 shrink-0" />
                                    <span aria-hidden="true">{{ $held['label'] }}</span><span class="sr-only">{{ $held['tip'] }}</span>
                                </div>
                            @endif
                        </x-bs-admin::list.cell>

                        <x-bs-admin::list.cell col="act">
                            @php
                                $live = $isLive;
                                // not on the website yet: whoever manages products opens its real page in a preview tab instead
                                // a product with no page in the default language opens in the first enabled language it has
                                $previewUrl = $canManage && ! $trashed && ! $live && ($readOnly || $product->status !== 'published') && ($t !== null || $previewLocale !== null)
                                    ? route('admin.catalog.preview', array_filter(['ulid' => $product->ulid, 'locale' => $previewLocale]))
                                    : null;
                                $shownUrl = $fullUrl === null ? '' : (string) preg_replace('#^https?://#', '', $fullUrl);
                            @endphp
                            @if ($canManage || $live)
                                <x-bs-admin::list.actions :name="$name">
                                    @if ($canManage && $trashed)
                                        @unless ($isLate)
                                            <x-bs-admin::button size="sm" variant="soft" color="primary" wire:click="restore('{{ $product->ulid }}')">
                                                <x-bs-admin::icon name="ri-arrow-go-back" class="size-4" /> {{ __('catalog.restore_action') }}
                                            </x-bs-admin::button>
                                        @endunless
                                        <x-slot:menu>
                                            <x-bs-admin::list.menu-item icon="ri-delete-bin" danger
                                                x-on:click="$bsConfirm({ icon: 'trash-danger', text: {{ Js::from(__('catalog.force_delete_confirm')) }}, confirm: {{ Js::from(__('catalog.force_delete_action')) }}, cancel: {{ Js::from(__('admin.cancel')) }} }).then(ok => ok && $wire.forceDelete({{ Js::from($product->ulid) }}))">{{ __('catalog.force_delete_action') }}</x-bs-admin::list.menu-item>
                                        </x-slot:menu>
                                    @elseif ($canManage)
                                        @if ($live && $held === null)
                                            <x-bs-admin::button size="sm" variant="soft" color="primary" :href="$fullUrl" :navigate="false" target="_blank" rel="noopener" x-show="xvVis" x-cloak
                                                :aria-label="__('catalog.view_named', ['name' => $name])" :title="__('catalog.view_named', ['name' => $name])" data-row-view>
                                                <x-bs-admin::icon name="ri-external-link" class="size-4" /> {{ __('catalog.view_action') }}
                                            </x-bs-admin::button>
                                        @elseif ($previewUrl !== null && $held === null)
                                            <x-bs-admin::button size="sm" variant="soft" color="primary" :href="$previewUrl" :navigate="false" target="_blank" rel="noopener" x-show="xvVis" x-cloak
                                                :aria-label="__('catalog.preview_named', ['name' => $name])" :title="__('catalog.preview_named', ['name' => $name])" data-row-view>
                                                <x-bs-admin::icon name="ri-eye" class="size-4" /> {{ __('catalog.view_action') }}
                                            </x-bs-admin::button>
                                        @endif
                                        @if ($readOnly)
                                            <x-bs-admin::button size="sm" variant="soft" color="primary" :href="route('admin.catalog.edit', ['ulid' => $product->ulid])"
                                                :aria-label="__('catalog.ro_open_named', ['name' => $name])">
                                                <x-bs-admin::icon name="ri-eye" class="size-4" /> {{ __('catalog.view_action') }}
                                            </x-bs-admin::button>
                                        @elseif ($held === null)
                                            <x-bs-admin::button size="sm" variant="soft" color="primary" :href="route('admin.catalog.edit', ['ulid' => $product->ulid])"
                                                :aria-label="__('catalog.edit_named', ['name' => $name])">
                                                <x-bs-admin::icon name="ri-pencil" class="size-4" /> {{ __('catalog.edit_action') }}
                                            </x-bs-admin::button>
                                        @elseif ($heldUrl !== null)
                                            <x-bs-admin::button size="sm" variant="soft" color="primary" :href="$heldUrl" :navigate="false" target="_blank" rel="noopener" data-row-held
                                                :aria-label="__('catalog.held_view_named', ['product' => $name, 'held' => $held['label']])"
                                                :title="__($isLive ? 'catalog.held_view_live' : 'catalog.held_view_preview', ['held' => $held['label']])">
                                                <x-bs-admin::icon name="ri-lock" class="size-4" /> {{ __('catalog.view_action') }}
                                            </x-bs-admin::button>
                                        @endif
                                        <x-slot:menu>
                                            @if ($live)
                                                <x-bs-admin::list.menu-item icon="ri-external-link" :href="$fullUrl" target="_blank" rel="noopener" x-show="! xvVis">{{ __('catalog.view_on_site') }}</x-bs-admin::list.menu-item>
                                                <span class="list-mwhy" x-show="! xvVis">{{ $shownUrl }}</span>
                                            @elseif ($previewUrl !== null)
                                                <x-bs-admin::list.menu-item icon="ri-eye" :href="$previewUrl" target="_blank" rel="noopener" x-show="! xvVis">{{ __('catalog.preview_action') }}</x-bs-admin::list.menu-item>
                                            @endif
                                            {{-- on a held row each change stays where it stands, off, with its reason --}}
                                            @php
                                                $whyId = 'why-'.$product->ulid.'-';
                                            @endphp
                                            @if ($held !== null && $path !== null)
                                                <x-bs-admin::list.menu-item icon="ri-link" :why="$held['why']" :aria-describedby="$whyId.'slug'" x-on:click="$bsToast({{ $heldToast($held['said']) }})">{{ __('catalog.slug_edit_action') }}</x-bs-admin::list.menu-item>
                                            @elseif ($quickEdit && $path !== null)
                                                <x-bs-admin::list.menu-item icon="ri-link" x-on:click="$dispatch('list-slug-edit')">{{ __('catalog.slug_edit_action') }}</x-bs-admin::list.menu-item>
                                            @endif
                                            @if ($fullUrl !== null)
                                                <x-bs-admin::list.menu-item icon="ri-file-copy" x-show="mode === 'card'" x-on:click="copy({{ Js::from($fullUrl) }})">{{ __('catalog.copy_path') }}</x-bs-admin::list.menu-item>
                                            @endif
                                            @if ($fullUrl !== null || $live || $previewUrl !== null)
                                                @php
                                                    // built here: a double quote inside a component attribute's echo ends the attribute
                                                    $sepShow = $fullUrl !== null ? 'mode === \'card\''.($live || $previewUrl !== null ? ' || ! xvVis' : '') : '! xvVis';
                                                @endphp
                                                <x-bs-admin::list.menu-sep x-show="{{ $sepShow }}" />
                                            @endif
                                            @if ($held !== null)
                                                <x-bs-admin::list.menu-item icon="ri-star" :why="$held['why']" :aria-describedby="$whyId.'featured'" x-on:click="$bsToast({{ $heldToast($held['said']) }})">{{ __($product->is_featured ? 'catalog.flag_remove_featured' : 'catalog.flag_add_featured') }}</x-bs-admin::list.menu-item>
                                                <x-bs-admin::list.menu-item icon="ri-fire" :why="$held['why']" :aria-describedby="$whyId.'best'" x-on:click="$bsToast({{ $heldToast($held['said']) }})">{{ __($product->is_bestseller ? 'catalog.flag_remove_best' : 'catalog.flag_add_best') }}</x-bs-admin::list.menu-item>
                                                <x-bs-admin::list.menu-item icon="ri-folder-transfer" :why="$held['why']" :aria-describedby="$whyId.'category'" x-on:click="$bsToast({{ $heldToast($held['said']) }})">{{ __('catalog.menu_category') }}</x-bs-admin::list.menu-item>
                                                <x-bs-admin::list.menu-sep />
                                                <x-bs-admin::list.menu-item icon="ri-delete-bin" danger :why="$held['why']" :aria-describedby="$whyId.'trash'" x-on:click="$bsToast({{ $heldToast($held['said']) }})">{{ __('catalog.menu_trash') }}</x-bs-admin::list.menu-item>
                                            @else
                                            @unless ($readOnly)
                                                <x-bs-admin::list.menu-item icon="ri-star" wire:click="toggleFlag('{{ $product->ulid }}', 'featured', {{ $product->is_featured ? 'false' : 'true' }})">{{ __($product->is_featured ? 'catalog.flag_remove_featured' : 'catalog.flag_add_featured') }}</x-bs-admin::list.menu-item>
                                                <x-bs-admin::list.menu-item icon="ri-fire" wire:click="toggleFlag('{{ $product->ulid }}', 'best', {{ $product->is_bestseller ? 'false' : 'true' }})">{{ __($product->is_bestseller ? 'catalog.flag_remove_best' : 'catalog.flag_add_best') }}</x-bs-admin::list.menu-item>
                                                <x-bs-admin::list.menu-item icon="ri-folder-transfer" wire:click="openCategory('{{ $product->ulid }}')">{{ __('catalog.menu_category') }}</x-bs-admin::list.menu-item>
                                                <x-bs-admin::list.menu-sep />
                                            @endunless
                                            <x-bs-admin::list.menu-item icon="ri-delete-bin" danger
                                                wire:click="trash('{{ $product->ulid }}')">{{ __('catalog.menu_trash') }}</x-bs-admin::list.menu-item>
                                            <span class="list-mwhy">{{ __($readOnly ? 'catalog.ro_menu_trash_hint' : 'catalog.menu_trash_hint') }}</span>
                                            @endif
                                        </x-slot:menu>
                                    @else
                                        <x-slot:menu>
                                            <x-bs-admin::list.menu-item icon="ri-external-link" :href="$fullUrl" target="_blank" rel="noopener">{{ __('catalog.view_on_site') }}</x-bs-admin::list.menu-item>
                                            <span class="list-mwhy">{{ $shownUrl }}</span>
                                        </x-slot:menu>
                                    @endif
                                </x-bs-admin::list.actions>
                            @endif
                        </x-bs-admin::list.cell>
                    </x-bs-admin::list.row>
                @empty
                    <x-bs-admin::list.row>
                        <x-bs-admin::list.cell col="full" aria-colspan="3">
                            @if ($filtering && $tab !== 'trash')
                                {{ __('catalog.empty_filtered') }}
                            @elseif ($tab === 'trash')
                                {{ __('catalog.trash_empty') }}
                            @else
                                {{ __('catalog.empty_group') }}
                            @endif
                        </x-bs-admin::list.cell>
                    </x-bs-admin::list.row>
                @endforelse
            </x-bs-admin::list>
            </div>

            <div class="mt-4 flex flex-wrap items-center justify-between gap-3 @max-[56.25rem]/lt:order-5 min-[600px]:px-4">
                <span class="text-caption text-text-muted">
                    {{ __('catalog.footer_showing', ['first' => $num($pager['from']), 'last' => $num($pager['to']), 'total' => $fmt($pager['total'])]) }}
                </span>
                <div class="flex flex-wrap items-center gap-4">
                    <div role="group" aria-label="{{ __('entries.rows_per_page_label') }}" class="flex items-center gap-2 text-caption text-text-muted">
                        <span class="mr-1">{{ __('entries.rows_per_page') }}</span>
                        @foreach ([10, 20, 50] as $size)
                            <button type="button" wire:click="setPerPage({{ $size }})" aria-pressed="{{ $perPage === $size ? 'true' : 'false' }}"
                                @class(['pager-link border', 'border-primary bg-primary-base/8 font-semibold text-primary-text' => $perPage === $size, 'border-border-strong bg-surface font-medium text-text hover:bg-surface-hover' => $perPage !== $size])>
                                {{ $size }}
                            </button>
                        @endforeach
                    </div>
                    @php
                        // an arrow turns to a page number, or, past the numbered pages, to the row the page follows
                        $pgCurrent = $pager['current'];
                        $turn = fn (?array $to): ?string => $to === null ? null : (isset($to['token']) ? 'turnPage('.Js::from($to['token']).')' : 'gotoPage('.(int) $to['page'].')');
                        $pgPrev = $turn($pager['prev']);
                        $pgNext = $turn($pager['next']);
                    @endphp
                    <nav aria-label="Pagination" class="flex flex-wrap items-center gap-2">
                        <button type="button" @if ($pgPrev) wire:click="{{ $pgPrev }}" @endif @disabled($pgPrev === null)
                            aria-label="{{ __('admin.pagination.previous') }}"
                            @class(['pager-link', 'text-text-muted hover:bg-surface-hover' => $pgPrev !== null, 'cursor-not-allowed text-icon-ghost' => $pgPrev === null])>
                            <x-bs-admin::icon name="chevron-left" class="size-4" />
                        </button>
                        @foreach ($pager['cells'] as $cell)
                            @if ($cell === null)
                                <span class="px-1 text-placeholder">&hellip;</span>
                            @else
                                <button type="button" wire:click="gotoPage({{ $cell }})" @if ($cell === $pgCurrent) aria-current="page" @endif
                                    @class(['pager-link', 'bg-primary font-medium text-white' => $cell === $pgCurrent, 'text-text-muted hover:bg-surface-hover' => $cell !== $pgCurrent])>
                                    {{ $num($cell) }}
                                </button>
                            @endif
                        @endforeach
                        <button type="button" @if ($pgNext) wire:click="{{ $pgNext }}" @endif @disabled($pgNext === null)
                            aria-label="{{ __('admin.pagination.next') }}"
                            @class(['pager-link', 'text-text-muted hover:bg-surface-hover' => $pgNext !== null, 'cursor-not-allowed text-icon-ghost' => $pgNext === null])>
                            <x-bs-admin::icon name="chevron-right" class="size-4" />
                        </button>
                    </nav>
                </div>
            </div>
        </div>
    </div>
    @endif
    @if ($canManage)
        @include('admin::livewire.catalog.category-dialog')
    @endif
    <x-bs-admin::toast :message="$toastMsg" :tone="$toastTone" :seq="$toastSeq" dismiss="closeToast" :undo="$undoOp !== null ? 'undoLast' : null" :raised="$pickedN > 0 && $bulk !== []" />
</div>
