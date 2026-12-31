{{--
    Chuyên mục (design 10), one section's category tree. The server draws the rows (the shared
    <x-bs-admin::tree host>, each row carrying its category as data-node) and makes every change;
    the screen's Alpine part 'bsCategories' (resources/js/admin-categories.js, loaded through the
    shared lazy loader) holds the search and filters, the editor drawer, the dialogs and the message.
    Names, paths and descriptions are only ever shown as text.
--}}
@php
    // a section with words of its own («Loại văn bản» for «Chuyên mục») reads them, every other the general ones
    $words = fn (string $key, array $r = []): string => \App\Modules\Admin\Support\SectionWords::text($section, 'categories.'.$key, $r);
    $u = fn (string $key, array $r = []): string => $words('ui_'.$key, $r);
    $supWhy = $words('reason_support_session');
    // only documents must keep a type (kindRequired): no other section's page carries the sentence
    $kindWhy = $section === \App\Modules\Cms\Support\LegalDocumentSection::KEY ? $words('reason_document_kind_required') : '';
    // the plan does not give the section: the reason its locked controls carry
    $offer = $closed && app(\App\Modules\Admin\Support\UpgradeInvitation::class)->asksMember();
    $closedWhy = $closed ? \App\Modules\Admin\Support\UpgradeInvitation::words($products ? 'categories.reason_products_read_only' : 'categories.reason_section_read_only', $offer) : null;
    $j = fn (string $text): string => \Illuminate\Support\Js::from($text)->toHtml();
    $noun = $products ? $u('noun_products') : $u('noun_posts');
    $layoutName = fn (?string $name): string => $name === null ? $u('tpl_default') : (\Illuminate\Support\Facades\Lang::has('categories.ui_layout_'.$name) ? $u('layout_'.$name) : $name);
@endphp

<div class="@container">
@if ($state !== 'data')
    <div class="mx-auto flex w-full max-w-[1400px] flex-col gap-4">
        <x-bs-admin::screen-head :title="$label !== '' ? $words('title', ['section' => $label, 'lower' => mb_strtolower($label)]) : $u('crumb')"
            :crumb="$label !== '' ? [['label' => $label, 'url' => $listUrl], ['label' => $u('crumb')]] : [['label' => $u('crumb')]]" :guide="false" />
        <x-bs-admin::card>
            <div class="mx-auto flex max-w-xl flex-col items-center gap-3 py-8 text-center">
                <span class="inline-flex size-12 items-center justify-center rounded-full bg-surface-muted text-text-muted"><x-bs-admin::icon name="ri-lock-2" class="size-6" /></span>
                @if ($state === 'locked')
                    <h2 class="text-h3 font-semibold text-text-strong">{{ __('admin.catalog') }}</h2>
                    <p class="text-body text-text-muted">{{ $u('locked_text') }}</p>
                    @if ($supportMail !== '')
                        <x-bs-admin::button :href="'mailto:'.$supportMail">
                            <x-bs-admin::icon name="ri-customer-service-2" class="size-4" /> {{ $u('support') }}
                        </x-bs-admin::button>
                    @endif
                @else
                    <h2 class="text-h3 font-semibold text-text-strong">{{ $u('noperm_title') }}</h2>
                    <p class="text-body text-text-muted">{{ $role ? $u('noperm_text', ['role' => $role]) : $u('noperm_text_plain') }}</p>
                    <x-bs-admin::button variant="outline" color="secondary" :href="route('admin.entries.index')">
                        <x-bs-admin::icon name="ri-arrow-left" class="size-4" /> {{ $u('back_list_plain') }}
                    </x-bs-admin::button>
                @endif
            </div>
        </x-bs-admin::card>
    </div>
@else
    @php
        $main = $screen['main'];
        $locales = $screen['locales'];
        $multi = count($locales) > 1;
        $langNames = collect($locales)->mapWithKeys(fn (string $c): array => [$c => \Illuminate\Support\Facades\Lang::has('categories.ui_lang_'.$c) ? $u('lang_'.$c) : strtoupper($c)])->all();
        $rows = $screen['rows'];
        $depth = $screen['limits']['depth'];
        $total = collect($rows)->filter(fn (array $r): bool => ! $r['node']['locked'])->count();
        $lowerLabel = mb_strtolower($label);
        $texts = collect([
            'netFail', 'retry', 'reload', 'reloaded', 'filtered', 'moved', 'movedUnder', 'movedInto', 'movedOut', 'undone',
            'mvHere', 'mvLockDepth', 'mvLock', 'mvLevel', 'mvTop', 'mvUnder', 'cxOk', 'mvPick', 'mvGoTop', 'mvGoUnder', 'mvGo',
            'cxTitle', 'cxText', 'cxLine', 'cxTrashLine', 'nounProducts', 'nounPosts', 'mergeTitle', 'delTitle', 'mergeLead', 'nKids', 'and',
            'delLead', 'delLeadNone', 'noProducts', 'noPosts', 'home', 'fxPagesKids', 'fxPage', 'fxItemsMove', 'fxItemsDetach',
            'fxRedirects', 'fxMenu', 'fxMenuOne', 'fxMenuLost', 'fxMenuLostOne', 'fxMenuLostBelow', 'fxMenuLostBelowOne', 'fxMenuPick', 'fxMenuMerge', 'fxKidsUp', 'outer', 'mergeOk', 'delOk', 'mergeOkItems', 'delOkMany', 'andItems', 'delAnd',
            'delMoveItems', 'delDetachItems', 'pickTarget', 'mergeInto', 'attached', 'scopeLegend', 'scopeAsk', 'scopePick', 'scopeFollow', 'scopeWider', 'cxLeaveTitle', 'cxLeaveLine', 'cxLeaveTrashTitle', 'cxLeaveTrashLine', 'cxLeaveTrashNote', 'merged', 'deletedKids', 'deleted',
            'movedItems', 'movedItemsTo', 'detachedItems', 'tooDeepAdd', 'editTitle', 'addChildTitle', 'addTitle', 'lineSrc',
            'lineFull', 'lineEmpty', 'lineSrcAi', 'lineEmptyAi', 'lineAi', 'lineStale', 'stAi', 'stStale', 'slugPage', 'slugAuto', 'slugKeep', 'slugWarn', 'outerOpt', 'unsavedTitle', 'unsavedText',
            'unsavedDrop', 'unsavedSave', 'saved', 'added', 'copied', 'example', 'tplGone', 'lockedOpt', 'onSave', 'saveMove',
            'cxSaveTitle', 'save', 'stFull', 'stEmpty', 'stMiss', 'langProg',
            'bandTop', 'bandBot', 'bandShortNone', 'bandShortOwnN', 'bandShortOwnEmpty', 'bandShortDefN', 'bandShortDefEmpty',
            'bandNoneT', 'bandNoneS', 'bandEmptyOwn', 'bandEmptyDef', 'bandEmptyS', 'bandOwnT', 'bandOwnS', 'bandDefT', 'bandDefS',
            'bandHintOwnHas', 'bandHintOwnEmpty', 'bandHintDef', 'bandOptDefHas', 'bandOptDefNone', 'bandDrop', 'bandPage', 'bandPageAny',
            'bandOpening', 'bandMapAria', 'bandItem', 'bandItems',
        ])->mapWithKeys(fn (string $k): array => [$k => $u(\Illuminate\Support\Str::snake($k))])
            ->merge(['inTrash' => $u($products ? 'in_trash_products' : 'in_trash_posts'), 'heldItems' => $u($products ? 'held_products' : 'held_posts')])->all();
        // «Dịch» in the drawer (partials/ai-form-fill, resources/js/admin-ai-fill.js); support staff see it off
        $aiOn = $ai !== null && $ai['on'] && ! $ai['locked'];
        // where the lock beside it leads who may take a plan; with an empty address no button is drawn, so the message names none
        $aiWay = $ai !== null && $ai['locked'] && $ai['offer'] ? \App\Modules\Admin\Support\UpgradeInvitation::way() : null;
        $aiJs = $ai === null ? null : [
            'main' => 'name', 'on' => $ai['on'] && ! $support, 'locked' => $ai['locked'], 'lockMark' => $ai['locked'] ? \Illuminate\Support\Facades\Blade::render('<x-bs-admin::icon name="ri-lock" class="size-4" />') : '', 'left' => $ai['left'], 'lots' => $ai['lots'], 'per' => 3,
            'limitWhy' => $words('reason_outside_category_limits'),
            'w' => [
                'toMany' => __('entries.ai.to_many'),
                'toOne' => __('entries.ai.to_one'),
                'busy' => __('entries.ai.busy'),
                'off' => $support ? $supWhy : __('entries.ai.off'),
                'failed' => __('entries.ai.err_failed'),
                'quota' => __('entries.ai.quota'),
                'quotaOut' => __('entries.ai.quota_out'),
                // bought words carry over, so with any left the sentence no longer says «trong tháng»
                'quotaTip' => $u('ai_quota_tip'.($ai['lots'] > 0 ? '_lots' : '').($ai['plan'] !== '' ? '' : '_no_plan'), ['plan' => $ai['plan']]),
                'need' => $u('ai_need', ['name' => $langNames[$main]]),
                'full' => $u('ai_full'),
                'short' => __('admin.ai_form.short'),
                'tip' => __('admin.ai_form.tip'),
                'done' => __('admin.ai_form.done'),
                'locked' => match (true) {
                    $aiWay === null => __('form_builder.ai.lock_toast_ask'),
                    $aiWay['href'] === '' => __('form_builder.ai.lock_note'),
                    default => __('media.drw.ai_lock_toast', ['button' => $aiWay['label']]),
                },
                'close' => __('admin.close'),
            ],
        ];
        $config = [
            'section' => $screen['section']['key'], 'label' => $label, 'main' => $main, 'locales' => $locales, 'langNames' => $langNames,
            'bases' => $bases, 'layouts' => $layouts, 'detailLayouts' => $detailLayouts, 'products' => $products, 'canManage' => $canManage, 'limits' => $screen['limits'], 'texts' => $texts,
            'support' => $support, 'supportWhy' => $supWhy, 'closedWhy' => $closedWhy, 'ai' => $aiJs, 'aiLines' => $aiOn,
            'bandSite' => $bandSite, 'bandUrl' => $bandUrl, 'open' => $open, 'flash' => $flash,
        ];
        // a few names to start from, for the standard sections (a section of the website's own has none)
        $exampleSet = ['posts' => 'n', 'services' => 's', 'projects' => 'j', 'legal_documents' => 'n', 'catalog' => 'p'][$screen['section']['key']] ?? null;
        $examples = $exampleSet === null ? [] : array_map(fn (int $i): string => 'ex_'.$exampleSet.$i, [1, 2, 3]);
        $namePh = $u($examples[0] ?? ($products ? 'ex_p1' : 'ex_n1'));
        $roleText = $support ? $u('role_text_support') : ($limitNames !== null ? $u('role_text_limited', ['list' => implode(', ', $limitNames)]) : $u('role_text'));
        // support staff signed in for a member: every change greys out and says why (the server refuses it too)
        $offWhy = $support ? $supWhy : ($canManage ? $closedWhy : $u('no_manage'));
        $off = $offWhy === null ? null : 'true';
        $col = 'shrink-0 text-small text-text-muted';
        $tplCol = $col.' w-[calc(11.25rem+var(--user-text-boost)*10)] @max-[63.99rem]:hidden';
        $cntCol = $col.' flex w-[calc(6rem+var(--user-text-boost)*4)] justify-end @max-[47.99rem]:hidden';
    @endphp
    <div x-ignore wire:ignore.self data-bs-lazy="bsCategories" x-data="bsCategories(@js($config))" x-on:category-cover-picked.window="coverPicked($event.detail)"
        class="mx-auto flex w-full max-w-[1400px] flex-col gap-4">
        <x-bs-admin::screen-head :title="$words('title', ['section' => $label, 'lower' => $lowerLabel])"
            :crumb="[['label' => $label, 'url' => $listUrl], ['label' => $u('crumb')]]"
            :desc="$products ? $u('desc_products') : $u('desc_posts', ['section' => $lowerLabel])"
            :guide="\App\Modules\Admin\Support\Guide\ScreenGuide::print($products ? 'catalog_cats' : 'cats', $words('title', ['section' => $label, 'lower' => $lowerLabel]), fill: ['list' => $support || $limitNames === null ? '' : implode(', ', $limitNames)], section: $section)">
            <x-bs-admin::button class="shrink-0" x-on:click="openAdd(null)" aria-disabled="{{ $off }}" :title="$offWhy" data-guide="add"
                :label="$u('add')" :short="__('admin.list.add_short')">
                <x-bs-admin::icon name="ri-add" class="size-4" />
            </x-bs-admin::button>
        </x-bs-admin::screen-head>

        @if ($closed)
            <x-bs-admin::read-only-strip :title="$products ? __('catalog.ro_title') : __('categories.ui_ro_title', ['section' => $label])" :text="\App\Modules\Admin\Support\UpgradeInvitation::words($products ? 'categories.ui_ro_text_products' : 'categories.ui_ro_text', $offer)" :offer="$offer" />
        @endif

        {{-- shown until the screen's part has started (one more download for this screen only); the
             shared loader marks the root when the download is lost, and the CSS swaps the two blocks --}}
        <div x-show="false">
            <x-bs-admin::card>
                <div data-bs-lazy-wait aria-busy="true" class="flex flex-col gap-3">
                    @foreach ([['', 'max-w-70'], ['ms-6', 'max-w-55'], ['ms-12', 'max-w-45'], ['ms-6', 'max-w-60']] as [$indent, $width])
                        <div class="flex items-center gap-3"><span class="size-5 rounded bg-surface-muted {{ $indent }}"></span><span class="h-4 flex-1 rounded bg-surface-muted {{ $width }}"></span></div>
                    @endforeach
                    <p class="text-small text-text-muted">{{ $u('loading') }}</p>
                </div>
                <div data-bs-lazy-error class="mx-auto flex max-w-xl flex-col items-center gap-3 py-8 text-center">
                    <span class="inline-flex size-12 items-center justify-center rounded-full bg-danger-soft text-danger-text"><x-bs-admin::icon name="ri-wifi-off" class="size-6" /></span>
                    <h2 class="text-h3 font-semibold text-text-strong">{{ $u('error_title') }}</h2>
                    <p role="alert" class="text-body text-text-muted">{{ $u('error_text') }}</p>
                    <x-bs-admin::button data-bs-lazy-retry><x-bs-admin::icon name="ri-refresh" class="size-4" /> {{ $u('retry') }}</x-bs-admin::button>
                </div>
            </x-bs-admin::card>
        </div>

        @if ($total === 0)
            <x-bs-admin::card x-cloak>
                <div class="mx-auto flex max-w-xl flex-col items-center gap-3 py-8 text-center">
                    <span class="inline-flex size-12 items-center justify-center rounded-full bg-primary-soft text-primary-text"><x-bs-admin::icon name="ri-folders" class="size-6" /></span>
                    <h2 class="text-h3 font-semibold text-text-strong">{{ $u('empty_title') }}</h2>
                    <p class="text-body text-text-muted">{{ $products ? $u('empty_text_products') : $u('empty_text', ['section' => $lowerLabel]) }}</p>
                    <x-bs-admin::button x-on:click="openAdd(null)" aria-disabled="{{ $off }}"><x-bs-admin::icon name="ri-add" class="size-4" /> {{ $u('empty_title') }}</x-bs-admin::button>
                    @if ($canManage && ! $closed && $examples !== [])
                        <p class="text-small text-text-muted">{{ $u('examples') }}</p>
                        <div class="flex flex-wrap justify-center gap-2">
                            @foreach ($examples as $ex)
                                <x-bs-admin::button size="sm" variant="outline" color="secondary" x-on:click="addExample({{ $j($u($ex)) }})"><x-bs-admin::icon name="ri-add" class="size-4" /> {{ $u($ex) }}</x-bs-admin::button>
                            @endforeach
                        </div>
                    @endif
                </div>
            </x-bs-admin::card>
        @endif

        <div x-cloak @class(['flex flex-col gap-3', 'hidden' => $total === 0 && count($rows) <= 1])>
            @if ($support)
                <x-bs-admin::alert color="warning" icon="ri-user-shared" role="note">{{ $u('support_banner') }}</x-bs-admin::alert>
            @endif
            @if ($role)
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-small text-text-muted @max-[56.24rem]:order-last" role="note" @if (! $support && $limitNames !== null) data-guide="scope" @endif>
                    <x-bs-admin::icon name="ri-shield-user" class="size-4 shrink-0" />
                    <x-bs-admin::badge soft pill color="primary">{{ $role }}</x-bs-admin::badge>
                    {{-- board 10: from 900px the note is open (its words, then the roles that only pick
                         categories at the far end); narrower, «Chi tiết quyền» opens it --}}
                    <x-bs-admin::button size="sm" variant="ghost" color="primary" class="@min-[56.25rem]:hidden" x-on:click="roleOpen = !roleOpen" x-bind:aria-expanded="roleOpen.toString()">
                        <span x-text="roleOpen ? {{ $j($u('role_less')) }} : {{ $j($u('role_more')) }}">{{ $u('role_more') }}</span>
                    </x-bs-admin::button>
                    <span x-bind:class="{ '@max-[56.24rem]:hidden': ! roleOpen }" class="min-w-0 basis-full [overflow-wrap:anywhere] @min-[56.25rem]:grow @min-[56.25rem]:basis-[16.25rem]" data-cm-role-text>{{ $roleText }}</span>
                    @if ($pickOnly !== [])
                        <span x-bind:class="{ '@max-[56.24rem]:hidden': ! roleOpen }" class="min-w-0 text-caption [overflow-wrap:anywhere]" data-cm-role-sum>{{ $u($products ? 'role_sum_products' : 'role_sum_posts', ['roles' => implode(', ', $pickOnly)]) }}</span>
                    @endif
                </div>
            @endif

            <x-bs-admin::card flush>
                <section aria-label="{{ $u('tree_card') }}">
                    {{-- tools --}}
                    <div class="flex flex-wrap items-center gap-2 border-b border-border px-4 py-3">
                        <span class="text-small font-semibold text-text-strong whitespace-nowrap @max-[56.24rem]:hidden" x-text="fill({{ $j($u('total')) }}, { n: counts.total })">{{ $u('total', ['n' => $total]) }}</span>
                        {{-- below 900px the field, «Lọc» and «Thu gọn» share one row (board 10, K69): the field
                             may narrow to 6rem, and its hint shortens to what fits («Tìm chuyên mục», «Tìm»). The hint is an
                             Alpine binding, not a write to the input, so a Livewire re-render does not put the long one back. --}}
                        <div class="min-w-48 flex-[1_1_16rem] @max-[56.24rem]:min-w-24 @max-[56.24rem]:basis-24" data-cm-qbox
                            x-data="{ hints: @js([$u('search_ph', ['n' => $total]), $u('search_ph_mid'), $u('search_ph_short')]), ph: @js($u('search_ph', ['n' => $total])) }"
                            x-init="const i = $el.querySelector('input'), c = document.createElement('canvas').getContext('2d'), fit = () => { const s = getComputedStyle(i); c.font = s.fontWeight + ' ' + s.fontSize + ' ' + s.fontFamily; ph = hints.find((h) => c.measureText(h).width <= i.clientWidth - 2) ?? hints[2] }; new ResizeObserver(fit).observe(i); fit()">
                            <x-bs-admin::search :label="$u('search_label')" :placeholder="$u('search_ph', ['n' => $total])" x-model="q" x-bind:placeholder="ph" data-cm-q data-guide="search" />
                        </div>
                        <x-bs-admin::button size="sm" variant="outline" color="secondary" x-on:click="toggleChips()" data-guide="chips" x-bind:aria-expanded="(fOpen || chip !== 'all').toString()">
                            <x-bs-admin::icon name="ri-filter-3" class="size-4" /> <span x-text="fOpen || chip !== 'all' ? {{ $j($u('chips_off')) }} : {{ $j($u('chips')) }}">{{ $u('chips') }}</span>
                        </x-bs-admin::button>
                        <div x-show="fOpen || chip !== 'all'" role="group" aria-label="{{ $u('chips_group') }}" class="flex basis-full flex-wrap gap-2 @min-[56.25rem]:order-none">
                            <span class="basis-full text-small font-semibold text-text-strong @min-[56.25rem]:hidden" x-text="fill({{ $j($u('total')) }}, { n: counts.total })">{{ $u('total', ['n' => $total]) }}</span>
                            @foreach (array_filter(['all' => ['ri-list-check', $u('chip_all')], 'empty' => ['ri-inbox', $products ? $u('no_products') : $u('no_posts')], 'tr' => $multi ? ['ri-translate-2', $u('chip_tr')] : null]) as $id => [$icon, $text])
                                <x-bs-admin::button size="sm" variant="outline" color="secondary" x-on:click="chip = '{{ $id }}'" x-bind:aria-pressed="(chip === '{{ $id }}').toString()">
                                    <x-bs-admin::icon :name="$icon" class="size-4" /> {{ $text }}
                                    <x-bs-admin::badge soft pill color="secondary"><span x-text="{{ $id === 'all' ? 'counts.total' : 'counts.'.$id }}"></span></x-bs-admin::badge>
                                </x-bs-admin::button>
                            @endforeach
                        </div>
                        <span class="flex-1 @max-[37.49rem]:hidden"></span>
                        <x-bs-admin::dropdown align="end" class="not-any-pointer-fine:hidden">
                            <x-slot:trigger>
                                <x-bs-admin::button size="sm" variant="ghost" color="primary" aria-expanded="false" x-bind:aria-expanded="open ? 'true' : 'false'"><x-bs-admin::icon name="ri-question" class="size-4" /> <span class="@max-[56.24rem]:sr-only">{{ __('admin.tree.keys') }}</span></x-bs-admin::button>
                            </x-slot:trigger>
                            <div class="w-[min(22rem,calc(100vw-2rem))] px-3 py-2"><x-bs-admin::tree.keys open /></div>
                        </x-bs-admin::dropdown>
                        <x-bs-admin::button size="sm" variant="ghost" color="primary" framed-narrow x-show="!filtering && nested" x-on:click="foldAll()" data-cm-fold>
                            <span x-show="folded"><x-bs-admin::icon name="ri-expand-up-down" class="size-4" /></span>
                            <span x-show="!folded"><x-bs-admin::icon name="ri-collapse-vertical" class="size-4" /></span>
                            <span class="@max-[56.24rem]:hidden" x-text="folded ? {{ $j($u('open_all')) }} : {{ $j($u('close_all')) }}">{{ $u('close_all') }}</span>
                            <span class="@min-[56.25rem]:hidden" x-text="folded ? {{ $j($u('open_short')) }} : {{ $j($u('close_short')) }}">{{ $u('close_short') }}</span>
                        </x-bs-admin::button>
                    </div>

                    {{-- the filter's note, or nothing matches --}}
                    <div x-show="filtering && shown > 0" class="flex flex-wrap items-center gap-2 border-b border-border bg-surface-muted px-4 py-2 text-small text-text">
                        <x-bs-admin::icon name="ri-filter-3" class="size-4 shrink-0" />
                        <span class="min-w-0 flex-1" x-text="fill({{ $j($u('filter_note')) }}, { shown, total: counts.total })"></span>
                        <x-bs-admin::button size="sm" variant="outline" color="secondary" x-on:click="clearFilter()"><x-bs-admin::icon name="ri-close" class="size-4" /> {{ $u('clear_filter') }}</x-bs-admin::button>
                    </div>
                    <div x-show="filtering && shown === 0" class="flex flex-col items-center gap-3 px-4 py-6 text-center">
                        <p class="text-body text-text-muted [overflow-wrap:anywhere]" x-text="q.trim() ? fill({{ $j($u('no_match')) }}, { q: q.trim() }) + (chip !== 'all' ? {{ $j($u('no_match_chip')) }} : '.') : {{ $j($u('no_match_filter')) }}"></p>
                        <x-bs-admin::button size="sm" variant="outline" color="secondary" x-on:click="clearFilter()"><x-bs-admin::icon name="ri-close" class="size-4" /> {{ $u('clear_filter') }}</x-bs-admin::button>
                    </div>

                    {{-- column heads --}}
                    <div class="flex items-center gap-2 border-b border-border px-3 py-2 text-caption font-semibold uppercase tracking-wide text-text-muted @max-[47.99rem]:hidden" aria-hidden="true">
                        <span class="w-6 shrink-0"></span>
                        <span class="min-w-0 flex-1">{{ $u('col_name') }}</span>
                        <span class="{{ $tplCol }} !text-caption">{{ $u('col_tpl') }}</span>
                        <span class="{{ $cntCol }} !text-caption">{{ $products ? $u('col_products') : $u('col_posts') }}</span>
                        <span class="w-[calc(13rem+var(--user-text-boost)*8)] shrink-0 text-right">{{ $u('col_act') }}</span>
                    </div>

                    <x-bs-admin::tree host move="treeMove" narrow-step="1.25rem" data-guide="rows" :label="$u('tree_label', ['section' => $lowerLabel])" :max-depth="$depth" :noun="$u('tree_noun')">
                        @foreach ($rows as $r)
                            @php
                                $n = $r['node'];
                                $isRoot = $n['locked'];
                                $missing = array_values(array_filter($locales, fn (string $c): bool => $c !== $main && ! (isset($n['names'][$c], $n['slugs'][$c]))));
                                $alt = collect($n['names'])->except($main)->filter()->map(fn (string $v, string $c): string => \App\Modules\Admin\Support\LangName::short($c).': '.$v)->implode(' · ');
                                $count = $n['items'] > 0 ? $n['items'].' '.$noun : ($products ? $u('no_products') : $u('no_posts'));
                                $slug = '/'.($n['slugs'][$main] ?? '');
                                $tpl = $layoutName($n['listTemplate']);
                                $lockWhy = ! $isRoot && ! $n['movable'] ? $words('reason_outside_category_limits') : null;
                                $data = collect($n)->only(['key', 'parent', 'name', 'names', 'slugs', 'descriptions', 'seoTitles', 'seoDescriptions', 'trail', 'listTemplate', 'detailTemplate', 'cover', 'items', 'locked', 'editable', 'movable', 'bands'])->all();
                                $canChild = $canManage && ! $support && ! $closed && $r['level'] < $depth;
                                // a closed section's categories are not edited or re-ordered; «Chuyển đến…», «Gộp» and «Xóa» stay
                                $sortWhy = $support ? $supWhy : $closedWhy;
                                // product categories have no other section to go to
                                $moveWhy = $products ? $closedWhy : null;
                                $changeOff = $lockWhy !== null || ! $canManage || $support;
                                $changeWhy = $lockWhy ?? ($support ? $supWhy : null);
                            @endphp
                            <x-bs-admin::tree.row :row="$r" :name="$n['name']" :locked="$lockWhy" :drag-off="$isRoot ? $u('root_tip', ['section' => $label, 'slug' => $slug]) : $sortWhy"
                                wire:key="cm-{{ $n['key'] }}" data-node="{{ json_encode($data, JSON_UNESCAPED_UNICODE) }}">
                                <span class="flex min-w-0 flex-1 flex-col">
                                    @if ($n['of'] !== null)
                                        <span x-bind:class="filtering ? 'text-caption text-text-muted [overflow-wrap:anywhere]' : 'sr-only'" class="sr-only">{{ $u('of', ['name' => $n['of']]) }}</span>
                                    @endif
                                    <span class="tree-l1 flex min-w-0 flex-wrap items-center gap-1.5">
                                        <x-bs-admin::tree.name x-on:click="openEdit($el.closest('[data-tree-row]').dataset.k)" :title="$n['name']"
                                            aria-label="{{ $u('row_aria', ['name' => $n['name'], 'level' => $r['level'], 'count' => $count]) }}"><span x-text="part($el, 0)">{{ $n['name'] }}</span><mark x-show="q.trim()" x-text="part($el, 1)" class="rounded-sm bg-warning-soft text-inherit"></mark><span x-text="part($el, 2)"></span></x-bs-admin::tree.name>
                                        @if ($isRoot)
                                            <x-bs-admin::badge soft pill color="primary" :title="$u('root_tip', ['section' => $label, 'slug' => $slug])"><x-bs-admin::icon name="ri-home-4" class="size-3.5" /> {{ $u('root') }}</x-bs-admin::badge>
                                        @endif
                                    </span>
                                    @if ($alt !== '')
                                        <span class="text-caption text-text-muted [overflow-wrap:anywhere]">{{ $alt }}</span>
                                    @endif
                                </span>
                                <x-slot:sub>
                                    <span class="list-meta mt-0">
                                        <span class="list-m font-mono text-caption">{{ $slug }}</span>
                                        <span class="list-m @min-[48rem]:hidden">{{ $count }}</span>
                                        <span class="list-m @min-[64rem]:hidden">{{ $tpl }}</span>
                                        <x-bs-admin::list.langs :locales="$locales" :source="$main" :name="$n['name']"
                                            :has="array_values(array_filter($locales, fn (string $c): bool => ! in_array($c, $missing, true) && isset($n['names'][$c])))"
                                            :run="$canManage && ! $closed && $n['editable'] ? fn (string $c): string => 'openEdit('.$j($n['key']).', '.$j($c).')' : null"
                                            :why="$closedWhy ?? $u('no_manage')" />
                                    </span>
                                </x-slot:sub>
                                <x-slot:actions>
                                    <span class="{{ $tplCol }}" title="{{ $n['listTemplate'] === null ? $u('tpl_default_tip') : $u('tpl_own_tip') }}">{{ $tpl }}</span>
                                    <span class="{{ $cntCol }}">
                                        @if ($n['items'] > 0)
                                            <a href="{{ $listUrl }}" wire:navigate class="hit-area font-semibold text-primary-text underline-offset-2 hover:underline">{{ $count }}</a>
                                        @else
                                            <span>{{ $count }}</span>
                                        @endif
                                    </span>
                                    <x-bs-admin::button size="sm" variant="outline" color="secondary" x-on:click="openEdit({{ $j($n['key']) }})" aria-label="{{ $u('edit_of', ['name' => $n['name']]) }}" :aria-disabled="$closed ? 'true' : null" :title="$closedWhy" data-guide="row-edit" class="@max-[20.6rem]:hidden">
                                        <x-bs-admin::icon name="ri-pencil" class="size-4" /> {{ $u('edit') }}
                                    </x-bs-admin::button>
                                    @if ($r['level'] < $depth)
                                        <x-bs-admin::button size="sm" variant="outline" color="secondary" x-on:click="openAdd({{ $j($n['key']) }}, true)" aria-disabled="{{ $off }}" data-guide="row-child"
                                            aria-label="{{ $u('add_child_of', ['name' => $n['name']]) }}" :title="$offWhy ?? $u('add_child_of', ['name' => $n['name']])" class="@max-[37.49rem]:hidden">
                                            <x-bs-admin::icon name="ri-add" class="size-4" /> {{ $u('child') }}
                                        </x-bs-admin::button>
                                    @else
                                        <span class="invisible @max-[37.49rem]:hidden" aria-hidden="true"><x-bs-admin::button size="sm" variant="outline" color="secondary" tabindex="-1"><x-bs-admin::icon name="ri-add" class="size-4" /> {{ $u('child') }}</x-bs-admin::button></span>
                                    @endif
                                    <x-bs-admin::list.actions :name="$n['name']" :title="$n['name']">
                                        <x-slot:menu>
                                            <x-bs-admin::list.menu-item icon="ri-pencil" x-on:click="openEdit({{ $j($n['key']) }})" :off="$closed" :why="$closedWhy">{{ $u('edit') }}</x-bs-admin::list.menu-item>
                                            @if ($canChild)
                                                <x-bs-admin::list.menu-item icon="ri-add" x-on:click="openAdd({{ $j($n['key']) }}, true)">{{ $u('add_child') }}</x-bs-admin::list.menu-item>
                                            @elseif (($support || $closed) && $r['level'] < $depth)
                                                <x-bs-admin::list.menu-item icon="ri-add" off :why="$sortWhy">{{ $u('add_child') }}</x-bs-admin::list.menu-item>
                                            @elseif (! $isRoot)
                                                <x-bs-admin::list.menu-item icon="ri-add" off :why="$canManage ? $u('too_deep_child', ['n' => $depth]) : $u('no_manage')">{{ $u('add_child') }}</x-bs-admin::list.menu-item>
                                            @endif
                                            @if ($missing !== [])
                                                <x-bs-admin::list.menu-item icon="ri-translate-2" x-on:click="openEdit({{ $j($n['key']) }}, '{{ $missing[0] }}')" :off="$sortWhy !== null" :why="$sortWhy">{{ $u('add_tr') }}</x-bs-admin::list.menu-item>
                                            @endif
                                            @if ($n['items'] > 0)
                                                <x-bs-admin::list.menu-item icon="ri-file-list-3" :href="$listUrl">{{ $u('see_items', ['n' => $n['items'], 'noun' => $noun]) }}</x-bs-admin::list.menu-item>
                                            @endif
                                            <x-bs-admin::list.menu-sep />
                                            {{-- the plan takes a closed section's categories off the website: no page of theirs to open --}}
                                            @unless ($closed)
                                                <x-bs-admin::list.menu-item icon="ri-external-link" x-on:click="visit({{ $j($n['key']) }})">{{ $u('visit') }}</x-bs-admin::list.menu-item>
                                            @endunless
                                            <x-bs-admin::list.menu-item icon="ri-links" x-on:click="copyLink({{ $j($n['key']) }})">{{ $u('copy') }}</x-bs-admin::list.menu-item>
                                            <x-bs-admin::list.menu-sep />
                                            @if ($isRoot)
                                                <span class="list-mwhy flex gap-2"><x-bs-admin::icon name="ri-information" class="size-4 shrink-0" /><span>{{ $u('root_note', ['section' => $label]) }}</span></span>
                                            @else
                                                <x-bs-admin::tree.move-menu :row="$r" :reason="$sortWhy" />
                                                <x-bs-admin::list.menu-item icon="ri-drag-move-2" x-on:click="openMv({{ $j($n['key']) }})" :off="$changeOff || $moveWhy !== null" :why="$changeWhy ?? $moveWhy">{{ $u('move_to') }}</x-bs-admin::list.menu-item>
                                                <x-bs-admin::list.menu-sep />
                                                <x-bs-admin::list.menu-item icon="ri-git-merge" x-on:click="openDel({{ $j($n['key']) }}, true)" :off="$changeOff" :why="$changeWhy">{{ $u('merge') }}</x-bs-admin::list.menu-item>
                                                <x-bs-admin::list.menu-sep />
                                                <x-bs-admin::list.menu-item icon="ri-delete-bin" danger x-on:click="openDel({{ $j($n['key']) }})" :off="$changeOff" :why="$changeWhy">{{ $u('delete') }}</x-bs-admin::list.menu-item>
                                            @endif
                                        </x-slot:menu>
                                    </x-bs-admin::list.actions>
                                </x-slot:actions>
                            </x-bs-admin::tree.row>
                        @endforeach
                    </x-bs-admin::tree>

                    <p class="flex items-start gap-2 border-t border-border px-4 py-3 text-small text-text-muted">
                        <x-bs-admin::icon name="ri-information" class="mt-0.5 size-4 shrink-0" />
                        <span><span class="not-any-pointer-fine:hidden">{{ $u('foot_fine') }}</span><span class="hidden not-any-pointer-fine:inline">{{ $u('foot_touch') }}</span> · {{ $u('foot_depth', ['n' => $depth]) }}</span>
                    </p>
                </section>
            </x-bs-admin::card>
        </div>

        {{-- the editor --}}
        <x-bs-admin::drawer state="pan" close="panClose()" :title="$u('edit_title')">
            <x-slot:heading><span x-text="panTitle"></span></x-slot:heading>
            <div class="flex flex-col gap-4">
                @if ($support)
                    <x-bs-admin::alert color="warning" role="note">{{ $u('support_pan') }}</x-bs-admin::alert>
                @endif
                <template x-if="pan && pan.err">
                    <x-bs-admin::alert color="danger" icon="ri-error-warning">
                        <span role="alert" x-text="pan.err === 'network' ? {{ $j($u('save_net')) }} : pan.errText"></span>
                        <span class="mt-2 flex" x-show="pan.err !== 'refused'">
                            <x-bs-admin::button size="sm" variant="outline" color="secondary" x-on:click="panRetry()"><x-bs-admin::icon name="ri-refresh" class="size-4" /> <span x-text="pan.err === 'gone' ? {{ $j($u('reload')) }} : {{ $j($u('retry')) }}"></span></x-bs-admin::button>
                        </span>
                    </x-bs-admin::alert>
                </template>
                @if ($multi)
                    {{-- the languages (board 10): the source and the version open as pills, the others behind «+N» --}}
                    <div class="flex flex-col gap-2">
                        <div class="relative flex flex-wrap items-center gap-1.5 rounded-md border border-border bg-surface px-2 py-1.5" role="group" aria-label="{{ $u('langs') }}"
                            x-on:click.outside="langClose(false)" x-on:focusout="langLeave($event)" x-on:bs-nav-start.window="langOpen && langClose($el.contains(document.activeElement))" x-on:keydown.escape="if (langOpen) { $event.stopPropagation(); langClose(true) }">
                            <span class="inline-flex px-0.5 text-text-muted" title="{{ $u('langs') }}"><x-bs-admin::icon name="ri-translate-2" class="size-5" /></span>
                            @foreach ($locales as $c)
                                <button type="button" x-show="langShown('{{ $c }}')" x-on:click="langClose(false); pickLang('{{ $c }}')" x-bind:aria-pressed="(cur === '{{ $c }}').toString()"
                                    x-bind:title="{{ $j($langNames[$c]) }} + ' — ' + langState('{{ $c }}'){{ $c === $main ? ' + '.$j(' · '.$u('lang_src_short')) : '' }}"
                                    @class([
                                        'inline-flex min-h-9 shrink-0 cursor-pointer items-center gap-1.5 rounded-full border border-border-strong bg-surface px-3 text-small whitespace-nowrap text-text hover:bg-surface-hover any-pointer-coarse:min-h-hit',
                                        'aria-pressed:border-primary-text aria-pressed:bg-primary-soft aria-pressed:font-semibold aria-pressed:text-primary-text',
                                    ])>
                                    <span class="lb-dot" x-bind:data-k="langDot('{{ $c }}')" aria-hidden="true"></span>
                                    <span class="@max-[18.75rem]:hidden">{{ $langNames[$c] }}</span><span class="hidden @max-[18.75rem]:inline">{{ strtoupper($c) }}</span>
                                    @if ($c === $main)<span class="lb-star" title="{{ __('admin.lb.source_tip') }}"><x-bs-admin::icon name="ri-star-fill" class="!size-[calc(0.8125rem+var(--user-text-boost))]" /></span>@endif
                                </button>
                            @endforeach
                            <button type="button" data-cm-lang-more x-show="langMore > 0" x-on:click="langToggle()" aria-haspopup="dialog" x-bind:aria-expanded="langOpen.toString()"
                                x-bind:aria-label="fill({{ $j($u('lang_more')) }}, { n: langMore })"
                                class="inline-flex min-h-9 shrink-0 cursor-pointer items-center gap-1 rounded-full border border-border-strong bg-surface px-3 text-small whitespace-nowrap text-text hover:bg-surface-hover any-pointer-coarse:min-h-hit">
                                <span x-text="'+' + langMore"></span><x-bs-admin::icon name="ri-arrow-down-s" class="size-4" />
                            </button>
                            <x-bs-admin::lang-panel :label="$u('lang_panel')" x-show="langOpen" x-cloak :none="count($locales) >= 6 ? '! langAnyHit()' : null"
                                class="absolute start-0 top-[calc(100%+0.25rem)] z-30 w-[min(17.5rem,calc(100cqw-1rem))] rounded-md border border-border bg-surface p-1.5 text-body shadow-card">
                                <p class="mx-2 mb-1.5 mt-0.5 text-caption text-text-muted" x-text="langProg"></p>
                                @if (count($locales) >= 6)
                                    <div class="mx-1 mb-1.5">
                                        <x-bs-admin::search :label="__('admin.lb.search_aria')" :placeholder="$u('lang_search_ph')" x-model="langQ" data-cm-lang-q />
                                    </div>
                                @endif
                                @foreach ($locales as $c)
                                    <button type="button" data-cm-lang-row x-show="langHit('{{ $c }}')" x-on:click="langGo('{{ $c }}')" x-bind:aria-current="(cur === '{{ $c }}').toString()"
                                        class="grid min-h-hit w-full cursor-pointer grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-2 rounded px-2.5 py-1.5 text-start text-text hover:bg-surface-hover aria-[current=true]:bg-primary-soft">
                                        <span class="lb-dot" x-bind:data-k="langDot('{{ $c }}')" aria-hidden="true"></span>
                                        <span class="min-w-0"><b class="font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $langNames[$c] }}</b><small class="block text-caption text-text-muted" x-text="langState('{{ $c }}'){{ $c === $main ? ' + '.$j(' · '.$u('st_src')) : '' }}"></small></span>
                                        @if ($c === $main)<span class="lb-star" title="{{ __('admin.lb.source_tip') }}"><x-bs-admin::icon name="ri-star-fill" class="!size-[calc(0.8125rem+var(--user-text-boost))]" /></span>@else<span></span>@endif
                                    </button>
                                @endforeach
                                @if ($langManage !== null)
                                    <x-slot:foot>
                                        <div class="my-1 h-px bg-border" aria-hidden="true"></div>
                                        <a href="{{ $langManage }}" data-cm-lang-manage wire:navigate class="flex min-h-menu-row items-center gap-2 rounded px-2.5 text-text no-underline hover:bg-surface-hover any-pointer-coarse:min-h-menu-row-touch">
                                            <x-bs-admin::icon name="ri-settings-3" class="size-4 shrink-0 text-text-muted" /><span>{{ __('admin.lb.manage') }}</span>
                                        </a>
                                    </x-slot:foot>
                                @endif
                            </x-bs-admin::lang-panel>
                            @if ($ai !== null)
                                @include('admin::partials.ai-form-fill', ['bar' => $ai, 'id' => 'cm-ai', 'label' => __('entries.ai.to_many', ['count' => count($locales) - 1]), 'lockNote' => __('media.drw.ai_lock_note')])
                            @endif
                        </div>
                        <p class="flex items-start gap-2 rounded px-3 py-2 text-small leading-normal" x-bind:class="{ warn: 'bg-warning-soft text-warning-text', ai: 'bg-info-soft text-info-text' }[lineTone] || 'border border-border bg-surface-muted text-text'">
                            <span x-show="lineTone === 'src'"><x-bs-admin::icon name="ri-information" class="mt-0.5 size-4 shrink-0" /></span>
                            <span x-show="lineTone === 'ai'" x-cloak><x-bs-admin::icon name="ri-sparkling-2" class="mt-0.5 size-4 shrink-0" /></span>
                            <span x-show="lineWarn" x-cloak><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 size-4 shrink-0" /></span>
                            <span x-text="pan ? lineText : ''"></span>
                        </p>
                    </div>
                @endif

                <div class="flex flex-col gap-1.5">
                    <label for="cm-name" class="text-small font-semibold text-text-strong">{{ $u('f_name') }} <span class="text-danger-text" aria-hidden="true">*</span>@if ($multi) <x-bs-admin::lang-chip :code="$main" x="cur" />@endif</label>
                    <x-bs-admin::input id="cm-name" maxlength="{{ $screen['limits']['name'] }}" aria-required="true" aria-describedby="cm-name-m" x-model="fName"
                        x-bind:dir="'ltr'" x-on:blur="pan && cur === {{ $j($main) }} && (pan.touched = true)" x-bind:aria-invalid="pan && nameBad ? 'true' : null" x-bind:readonly="aiHeld(cur)" x-bind:aria-busy="aiWait.includes(cur) ? 'true' : null" placeholder="{{ $namePh }}" />
                    <p id="cm-name-m" x-show="pan && nameBad" role="alert" class="text-small text-danger-text">{{ $words('reason_name_invalid') }}</p>
                    <p x-show="!(pan && nameBad)" class="text-small text-text-muted">{{ $u('f_name_hint') }}</p>
                </div>

                <div class="flex flex-col gap-1.5">
                    <label for="cm-slug" class="text-small font-semibold text-text-strong">{{ $u('f_slug') }}@if ($multi) <x-bs-admin::lang-chip :code="$main" x="cur" />@endif</label>
                    <div class="flex min-w-0 items-stretch overflow-hidden rounded border border-border-input bg-surface-muted focus-ring-within">
                        <span class="flex min-w-0 max-w-[50%] items-center border-r border-border-input px-2 font-mono text-caption text-text-muted [overflow-wrap:anywhere]" x-text="(@js($bases)[cur] || '')" x-bind:title="(@js($bases)[cur] || '')"></span>
                        <input id="cm-slug" type="text" dir="ltr" inputmode="url" autocapitalize="off" spellcheck="false" maxlength="{{ $screen['limits']['slug'] }}" placeholder="tin-cong-ty"
                            x-model="fSlug" x-on:blur="slugBlur()" aria-describedby="cm-slug-m" x-bind:aria-invalid="pan && slugBad ? 'true' : null"
                            class="field min-w-0 flex-1 border-0 bg-transparent px-2 font-mono" />
                    </div>
                    <p id="cm-slug-m" x-show="pan && slugBad" role="alert" class="text-small text-danger-text">{{ $words('reason_slug_invalid') }}</p>
                    <p x-show="pan && slugOk" class="flex items-center gap-1 text-small text-success-text"><x-bs-admin::icon name="ri-checkbox-circle" class="size-4" /> {{ $u('slug_ok') }}</p>
                    <p class="text-small text-text-muted [overflow-wrap:anywhere]" x-text="pan ? slugHint : ''"></p>
                    <span x-show="pan && slugRegen"><x-bs-admin::button size="sm" variant="ghost" color="primary" x-on:click="regen()"><x-bs-admin::icon name="ri-refresh" class="size-4" /> {{ $u('regen') }}</x-bs-admin::button></span>
                    <template x-if="pan && slugChanged && !slugBad">
                        <x-bs-admin::alert color="warning" icon="ri-route"><span x-text="slugWarn"></span></x-bs-admin::alert>
                    </template>
                </div>

                <div class="flex flex-col gap-1.5">
                    <label for="cm-parent" class="text-small font-semibold text-text-strong">{{ $u('f_parent') }}</label>
                    <template x-if="pan && isRootNode">
                        <p class="flex items-center gap-2 rounded border border-border bg-surface-muted px-3 py-2 text-body text-text"><x-bs-admin::icon name="ri-lock" class="size-4" /> <span>{{ $u('parent_lock', ['section' => $label]) }}</span></p>
                    </template>
                    <template x-if="pan && !isRootNode">
                        <div class="flex flex-col gap-1.5">
                            <select id="cm-parent" x-model="pan.d.parent" x-on:change="pan.confirmed = false" class="field w-full rounded border border-border-input bg-surface-muted px-3">
                                <template x-for="g in parentGroups" :key="g.label">
                                    <optgroup x-bind:label="g.label">
                                        <template x-for="o in g.options" :key="o.key"><option x-bind:value="o.key" x-text="o.label" x-bind:disabled="o.off" x-bind:selected="o.key === pan.d.parent"></option></template>
                                    </optgroup>
                                </template>
                            </select>
                            <p class="text-small text-text-muted">{{ $u('parent_hint', ['n' => $depth]) }}</p>
                            <template x-if="panCx">
                                <x-bs-admin::alert color="warning">
                                    <span role="alert"><b>{{ $u('on_save') }}</b>
                                        <ul class="ms-4 list-disc"><template x-for="ln in panCxLines"><li x-text="ln"></li></template></ul></span>
                                </x-bs-admin::alert>
                            </template>
                        </div>
                    </template>
                </div>

                <div>
                    <x-bs-admin::button variant="ghost" color="primary" x-on:click="pan.more = !pan.more" x-bind:aria-expanded="(!!(pan && pan.more)).toString()" aria-controls="cm-more">
                        <span x-show="!(pan && pan.more)"><x-bs-admin::icon name="ri-arrow-down-s" class="size-4" /></span><span x-show="pan && pan.more"><x-bs-admin::icon name="ri-arrow-up-s" class="size-4" /></span> {{ $u('more') }}
                    </x-bs-admin::button>
                </div>
                <div id="cm-more" x-show="pan && pan.more" class="flex flex-col gap-4">
                    @foreach (['listTemplate' => [$u('f_tpl_list'), $u('f_tpl_hint')], 'detailTemplate' => [$products ? $u('f_tpl_product') : $u('f_tpl_post'), null]] as $field => [$text, $hint])
                        <div class="flex flex-col gap-1.5">
                            <label for="cm-{{ $field }}" class="text-small font-semibold text-text-strong">{{ $text }}</label>
                            <select id="cm-{{ $field }}" x-model="pan.d.{{ $field }}" class="field w-full rounded border border-border-input bg-surface-muted px-3">
                                <option value="">{{ $u('tpl_default_opt') }}</option>
                                <template x-if="goneTpl('{{ $field }}')"><option x-bind:value="goneTpl('{{ $field }}')" x-bind:selected="pan.d.{{ $field }} === goneTpl('{{ $field }}')" x-text="fill({{ $j($u('tpl_gone')) }}, { name: goneTpl('{{ $field }}') })"></option></template>
                                <template x-if="pan && pan.node && pan.node['{{ $field }}'] === '@@parent'"><option value="@@parent" x-bind:selected="pan.d.{{ $field }} === '@@parent'">{{ $layoutName(\App\Modules\Theme\Rendering\TemplateCatalog::PARENT) }}</option></template>
                                @foreach ($field === 'detailTemplate' ? $detailLayouts : $layouts as $layout)
                                    <option value="{{ $layout }}">{{ $layoutName($layout) }}</option>
                                @endforeach
                            </select>
                            @if ($hint)<p class="text-small text-text-muted">{{ $hint }}</p>@endif
                        </div>
                    @endforeach
                    {{-- «Khối trên danh sách / Khối dưới danh sách» (board 10 .cm-bands): the page in three parts, then each
                         band in its own box — what it shows now in the drawer's language, «Sửa trong Trình dựng trang» (the
                         band's blocks in the builder, BandEditor) and where it takes its blocks from. Saved with the drawer. --}}
                    <section id="cm-bands" class="flex min-w-0 flex-col gap-3 border-t border-border pt-4" aria-labelledby="cm-bands-t">
                        <div class="flex flex-wrap items-center gap-2">
                            <h3 id="cm-bands-t" class="m-0 text-body font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $u('bands_title') }}</h3>
                            @if ($multi)<x-bs-admin::lang-chip :code="$main" x="cur" />@endif
                        </div>
                        <p class="m-0 text-small text-text-muted">{{ $u('bands_lead') }}</p>
                        <ol class="m-0 flex list-none flex-col gap-1 rounded-md bg-surface-muted p-2" x-bind:aria-label="pan ? bandMapLabel : ''">
                            @foreach (['before_list' => null, 'list' => $u('band_list'), 'after_list' => null] as $part => $text)
                                <li @class([
                                    'flex flex-wrap items-center justify-between gap-x-2 rounded border px-3 py-1 text-small',
                                    'border-dashed border-border-input bg-surface text-text' => $text === null,
                                    'border-border bg-transparent text-text-muted' => $text !== null,
                                ])>
                                    <span>{{ $text ?? ($part === 'before_list' ? $u('band_top') : $u('band_bot')) }}</span>
                                    <small class="text-caption font-semibold text-text-muted" @if ($text === null) x-text="pan ? bandView('{{ $part }}').short : ''" @endif>{{ $text !== null ? $u('band_auto') : '' }}</small>
                                </li>
                            @endforeach
                        </ol>
                        @foreach (\App\Modules\Admin\Support\Categories\CategoryBands::SLOTS as $bandSlot)
                            <div class="flex min-w-0 flex-col gap-3 rounded-md border border-border-strong px-4 pt-3 pb-4" role="group" aria-labelledby="cm-b-{{ $bandSlot }}-t" data-cm-band="{{ $bandSlot }}">
                                <h4 id="cm-b-{{ $bandSlot }}-t" class="m-0 text-small font-semibold text-text-strong">{{ $bandSlot === 'before_list' ? $u('band_top') : $u('band_bot') }}</h4>
                                <div class="flex min-w-0 items-start gap-3 rounded bg-surface-muted p-3 text-small text-text" x-bind:data-k="pan ? bandView('{{ $bandSlot }}').kind : ''">
                                    <span class="shrink-0" x-bind:class="pan && ['empty', 'none'].includes(bandView('{{ $bandSlot }}').kind) ? 'text-text-muted' : 'text-primary-text'" aria-hidden="true">
                                        <span x-show="pan && bandView('{{ $bandSlot }}').kind === 'none'"><x-bs-admin::icon name="ri-eye-off" class="size-5" /></span>
                                        <span x-show="pan && bandView('{{ $bandSlot }}').kind === 'empty'"><x-bs-admin::icon name="ri-inbox" class="size-5" /></span>
                                        <span x-show="pan && ['own', 'default'].includes(bandView('{{ $bandSlot }}').kind)"><x-bs-admin::icon name="{{ $bandSlot === 'before_list' ? 'ri-layout-top' : 'ri-layout-bottom' }}" class="size-5" /></span>
                                    </span>
                                    <div class="min-w-0 [overflow-wrap:anywhere]">
                                        <b class="block font-semibold text-text-strong" x-text="pan ? bandView('{{ $bandSlot }}').nowTitle : ''"></b>
                                        <template x-if="pan && bandView('{{ $bandSlot }}').list.length">
                                            <ul class="my-1 list-disc ps-5"><template x-for="(x, i) in bandView('{{ $bandSlot }}').list" :key="i"><li x-text="x"></li></template></ul>
                                        </template>
                                        <span class="block text-small text-text-muted" x-text="pan ? bandView('{{ $bandSlot }}').nowSub : ''"></span>
                                    </div>
                                </div>
                                <template x-if="pan && bandView('{{ $bandSlot }}').canEdit">
                                    <div class="flex flex-col gap-1.5">
                                        <span><x-bs-admin::button size="sm" variant="outline" color="neutral" class="max-w-full" aria-describedby="cm-b-{{ $bandSlot }}-h" x-on:click="editBand('{{ $bandSlot }}')"
                                            aria-disabled="{{ $off }}" :title="$offWhy"><x-bs-admin::icon name="ri-layout-masonry" class="size-4" /> {{ $u('band_edit') }}</x-bs-admin::button></span>
                                        <p id="cm-b-{{ $bandSlot }}-h" class="m-0 text-small text-text-muted" x-text="bandView('{{ $bandSlot }}').editHint"></p>
                                    </div>
                                </template>
                                <fieldset class="m-0 flex min-w-0 flex-col gap-2 border-0 p-0">
                                    <legend class="mb-1.5 p-0 text-small font-semibold text-text-strong">{{ $u('band_from') }}</legend>
                                    @foreach (['default' => [$u('band_opt_def'), null], 'own' => [$u('band_opt_own'), $u('band_opt_own_s')], 'none' => [$u('band_opt_none'), $u('band_opt_none_s')]] as $mode => [$label, $sub])
                                        <label class="flex min-h-hit cursor-pointer items-start gap-2.5 rounded border border-border-strong px-3 py-2.5 has-[:checked]:border-primary-text has-[:checked]:bg-[color-mix(in_srgb,var(--color-primary-text)_6%,transparent)]">
                                            <input type="radio" name="cm-b-{{ $bandSlot }}" value="{{ $mode }}" class="tick-box mt-0.5" x-model="pan.d.bands['{{ $bandSlot }}']" />
                                            <span class="min-w-0 text-body text-text [overflow-wrap:anywhere]">{{ $label }}<span class="block text-small text-text-muted" @if ($sub === null) x-text="pan ? bandView('{{ $bandSlot }}').defSub : ''" @endif>{{ $sub }}</span></span>
                                        </label>
                                    @endforeach
                                </fieldset>
                                <template x-if="pan && bandView('{{ $bandSlot }}').dropWarn">
                                    <x-bs-admin::alert color="warning" role="status"><span x-text="bandView('{{ $bandSlot }}').dropText"></span></x-bs-admin::alert>
                                </template>
                            </div>
                        @endforeach
                    </section>
                    <div class="flex flex-col gap-1.5">
                        <label for="cm-desc" class="text-small font-semibold text-text-strong">{{ $u('f_desc') }}@if ($multi) <x-bs-admin::lang-chip :code="$main" x="cur" />@endif</label>
                        <textarea id="cm-desc" rows="3" maxlength="{{ $screen['limits']['description'] }}" x-model="pan.d.descriptions[cur]" placeholder="{{ $products ? $u('desc_ph_products') : $u('desc_ph_posts') }}"
                            class="field w-full rounded border border-border-input bg-surface-muted px-3"></textarea>
                        <p class="text-small text-text-muted">{{ $u('f_desc_hint') }}</p>
                    </div>
                    {{-- «Ảnh đại diện» (board 10 .cm-img): empty, a 120px dashed box with «Chọn ảnh» in its middle; filled,
                         the picture fills the box with «Bỏ ảnh» in its corner and «Chọn ảnh» below to change it (board 07's
                         cover card). One picture: the shared «Chọn ảnh» in its single mode. --}}
                    <div class="flex flex-col gap-1.5" data-picker-home>
                        <span class="text-small font-semibold text-text-strong">{{ $u('f_cover') }}</span>
                        <div x-show="! (pan && pan.d.cover)" class="flex h-30 items-center justify-center rounded-md border border-dashed border-border-input bg-surface-muted px-3">
                            <x-bs-admin::button size="sm" variant="outline" color="secondary" id="cm-cover-pick" x-on:click="pickCover()"><x-bs-admin::icon name="ri-image-add" class="size-4" /> {{ $u('pick_cover') }}</x-bs-admin::button>
                        </div>
                        <div x-show="pan && pan.d.cover" x-cloak class="flex flex-col gap-2" data-cover-filled>
                            <div class="relative h-30 w-full overflow-hidden rounded-md border border-border bg-surface-muted">
                                <template x-if="pan && pan.d.cover"><img x-bind:src="pan.d.cover.url" alt="" class="size-full object-cover" /></template>
                                <x-bs-admin::cover-remove x-on:click="dropCover()" :title="$u('drop_cover_title')">{{ $u('drop_cover') }}</x-bs-admin::cover-remove>
                            </div>
                            <x-bs-admin::button size="sm" variant="outline" color="secondary" class="w-full" x-on:click="pickCover()" data-picker-focus :title="$u('pick_other_title')"><x-bs-admin::icon name="ri-image-add" class="size-4" /> {{ $u('pick_cover') }}</x-bs-admin::button>
                        </div>
                    </div>
                    <x-bs-admin::seo-fields title-model="seoTitle" description-model="seoDescription" page-title-model="seoName" slug-model="seoSlug"
                        :kind="$products ? 'product' : 'post'" :address="['base' => $bases[$main] ?? '', 'home' => null, 'homeSlug' => 'home']" :locale="$main" :multi-locale="$multi" :label-chip="$multi ? 'cur' : null" id="cm-seo" />
                </div>
            </div>
            <x-slot:footer>
                <x-bs-admin::button variant="outline" color="secondary" x-on:click="panClose()">{{ __('admin.cancel') }}</x-bs-admin::button>
                <span x-show="pan && pan.mode === 'add'" class="max-[599.98px]:*:w-full"><x-bs-admin::button variant="outline" color="secondary" x-on:click="! aiBusy && save(true)" x-bind:aria-disabled="(pan && pan.saving) || aiBusy ? 'true' : null" x-bind:title="aiBusy ? {{ $j(__('entries.ai.busy')) }} : null"><x-bs-admin::icon name="ri-add" class="size-4" /> {{ $u('save_new') }}</x-bs-admin::button></span>
                <x-bs-admin::button x-on:click="! aiBusy && save()" x-bind:aria-disabled="(pan && pan.saving) || aiBusy || {{ $support ? 'true' : 'false' }} ? 'true' : null" x-bind:title="aiBusy ? {{ $j(__('entries.ai.busy')) }} : {{ $support ? $j($supWhy) : 'null' }}" :title="$support ? $supWhy : null">
                    <x-bs-admin::icon name="ri-save-3" class="size-4" /> <span x-text="pan && pan.saving ? {{ $j($u('saving')) }} : (pan ? saveText : {{ $j($u('save')) }})">{{ $u('save') }}</span>
                </x-bs-admin::button>
            </x-slot:footer>
        </x-bs-admin::drawer>

        {{-- "Chuyển đến…" --}}
        <x-bs-admin::modal state="mv" close="mvClose()">
            <x-slot:heading><span x-text="mv ? fill({{ $j($u('mv_title')) }}, { name: mv.name }) : ''"></span></x-slot:heading>
            <div class="flex flex-col gap-3">
                <x-bs-admin::search :label="$u('mv_search')" :placeholder="$u('ex_n2')" id="cm-mv-q" x-bind:value="mv ? mv.q : ''" x-on:input="if (mv) { mv.q = $event.target.value; mvQuery(); }" />
                <p class="text-small text-text-muted">{{ $u('mv_hint', ['n' => $depth]) }}</p>
                <div role="radiogroup" aria-label="{{ $u('mv_group') }}" class="flex flex-col gap-1.5">
                    <template x-for="g in (mv && mv.groups) || []" :key="g.section || 'top'">
                        <div class="flex flex-col gap-1.5">
                            <p class="mt-2 text-caption font-semibold uppercase tracking-wide text-text-muted" x-text="g.label + (g.current ? {{ $j(' '.$u('mv_current')) }} : '')"></p>
                            <p x-show="g.locked" role="note" class="text-small text-text-muted">{{ $words('reason_workflow_governed') }}</p>
                            <template x-for="o in g.options" :key="o.key || 'top'">
                                <label class="flex min-h-hit cursor-pointer items-start gap-3 rounded border border-border px-3 py-2 has-[:checked]:border-primary-text has-[:disabled]:cursor-not-allowed has-[:disabled]:opacity-70"
                                    x-bind:style="'padding-left:' + (12 + Math.max(0, o.level - 1) * 16) + 'px'">
                                    <input type="radio" name="cm-mv" class="tick-box mt-0.5" x-bind:disabled="!o.ok" x-bind:checked="mv.to && mv.to.key === o.key" x-on:change="mvPick(o, g)" />
                                    <span class="flex min-w-0 flex-col"><span class="font-semibold text-text-strong [overflow-wrap:anywhere]" x-text="o.key === null ? {{ $j($u('mv_top')) }} : (o.root ? fill({{ $j($u('mv_under')) }}, { section: g.label }) : o.name)"></span><span class="text-small text-text-muted" x-text="mvSub(o)"></span></span>
                                </label>
                            </template>
                        </div>
                    </template>
                    <p x-show="mv && mv.groups && !mv.groups.some((g) => g.options.length)" class="text-small text-text-muted" x-text="mv ? fill({{ $j($u('mv_none')) }}, { q: mv.q }) : ''"></p>
                </div>
                <template x-if="mv && mv.err"><x-bs-admin::alert color="danger"><span x-text="mv.err"></span></x-bs-admin::alert></template>
            </div>
            <x-slot:footer>
                <x-bs-admin::button variant="outline" color="secondary" x-on:click="mvClose()">{{ __('admin.cancel') }}</x-bs-admin::button>
                <x-bs-admin::button x-on:click="mvGo()" x-bind:aria-disabled="mv && mv.to ? null : 'true'"><span x-text="mv ? mvBtn : {{ $j($u('mv_pick')) }}">{{ $u('mv_pick') }}</span></x-bs-admin::button>
            </x-slot:footer>
        </x-bs-admin::modal>

        {{-- delete and merge --}}
        @foreach (['del' => ['ri-delete-bin', false], 'merge' => ['ri-git-merge', true]] as $kind => [$icon, $isMerge])
            <x-bs-admin::confirm-dialog state="del && {{ $isMerge ? '' : '!' }}del.merge ? delQ : null" :icon="$icon" danger confirm="delGo()" cancel="delClose()">
                <template x-if="del && {{ $isMerge ? '' : '!' }}del.merge">
                    <div class="flex flex-col gap-3 text-left">
                        <p x-text="delLead"></p>
                        <template x-if="!del.merge && del.p && del.p.children > 0">
                            <fieldset class="flex flex-col gap-2 rounded border border-border p-3">
                                <legend class="px-1 text-small font-semibold text-text-strong" x-text="fill({{ $j($u('n_kids')) }}, { n: del.p.children })"></legend>
                                <label class="flex min-h-hit items-start gap-3"><input type="radio" name="cm-dk" class="tick-box mt-0.5" x-bind:checked="del.children === 'lift'" x-on:change="delPick('children', 'lift')" /><span>{{ $u('kids_up') }}<span class="block text-small text-text-muted" x-text="fill({{ $j($u('kids_up_sub')) }}, { parent: del.parentName ? '&quot;' + del.parentName + '&quot;' : {{ $j($u('outer')) }}, noun: {{ $j($products ? $u('noun_products_cap') : $u('noun_posts_cap')) }} })"></span></span></label>
                                <label class="flex min-h-hit items-start gap-3"><input type="radio" name="cm-dk" class="tick-box mt-0.5" x-bind:checked="del.children === 'delete'" x-on:change="delPick('children', 'delete')" /><span>{{ $u('kids_del') }}<span class="block text-small text-text-muted" x-text="fill({{ $j($u('kids_del_sub')) }}, { n: Math.max(0, branch(del.k).length - 1), noun: {{ $j($noun) }} })"></span></span></label>
                            </fieldset>
                        </template>
                        <template x-if="delAsksPlace">
                            <fieldset class="flex flex-col gap-2 rounded border border-border p-3">
                                <legend class="px-1 text-small font-semibold text-text-strong" x-text="delLegend"></legend>
                                <label class="flex min-h-hit items-start gap-3"><input type="radio" name="cm-di" class="tick-box mt-0.5" x-bind:checked="delMove" x-on:change="delPick('items', 'reassign')" /><span>{{ $u('items_move') }}<span class="block text-small text-text-muted" x-text="del.merge ? fill({{ $j($u('items_move_merge')) }}, { name: del.name }) : {{ $j($u('items_move_sub')) }}"></span></span></label>
                                <div x-show="delMove" class="ps-7">
                                    <select id="cm-dt" x-model="del.target" x-on:change="delLoad()" aria-label="{{ $u('items_move') }}" class="field w-full rounded border border-border-input bg-surface-muted px-3">
                                        <option value="">{{ $u('pick_cat') }}</option>
                                        <template x-for="g in del.p.targets" :key="g.section || 'top'">
                                            <optgroup x-bind:label="g.label">
                                                <template x-for="o in g.options" :key="o.key"><option x-bind:value="o.key" x-bind:disabled="!o.ok" x-bind:selected="o.key === del.target"
                                                    x-text="(o.root ? fill({{ $j($u('mv_under')) }}, { section: g.label }) : '  '.repeat(Math.max(0, o.level - 1)) + (o.level > 1 ? '└ ' : '') + o.name) + (o.ok ? '' : ' — ' + {{ $j($u('locked_opt')) }})"></option></template>
                                            </optgroup>
                                        </template>
                                    </select>
                                </div>
                                <template x-if="!del.merge">
                                    <label class="flex min-h-hit items-start gap-3" x-bind:class="del.p.governed || del.p.kindRequired || del.p.limitedMembers ? 'opacity-70' : ''"><input type="radio" name="cm-di" class="tick-box mt-0.5" x-bind:checked="!delMove" x-bind:disabled="del.p.governed || del.p.kindRequired || del.p.limitedMembers > 0" x-on:change="delPick('items', 'detach')" /><span>{{ $u('items_detach') }}<span class="block text-small text-text-muted"
                                        x-text="del.p.limitedMembers ? fill({{ $j($u('detach_scoped')) }}, { n: del.p.limitedMembers }) : del.p.kindRequired ? {{ $j($kindWhy) }} : del.p.governed ? {{ $j($u('detach_gov', ['section' => $label])) }} : {{ $j($products ? $u('detach_sub_products') : $u('detach_sub_posts')) }}"></span></span></label>
                                </template>
                                <p x-show="delGovNote" role="note" class="text-small text-text-muted">{{ $words('reason_workflow_governed') }}</p>
                            </fieldset>
                        </template>
                        <template x-if="delScopeLine">
                            <p role="note" class="text-small text-text-muted" x-text="delScopeLine"></p>
                        </template>
                        <template x-if="del.merge && del.p && del.p.children > 0">
                            <x-bs-admin::alert color="info"><span x-text="fill({{ $j($u('merge_kids')) }}, { n: del.p.children, parent: del.parentName ? fill({{ $j($u('under_q')) }}, { name: del.parentName }) : {{ $j($u('outer')) }}, name: delTargetName || '…' })"></span></x-bs-admin::alert>
                        </template>
                        <template x-if="delSecLine">
                            <x-bs-admin::alert color="warning"><span x-text="delSecLine"></span></x-bs-admin::alert>
                        </template>
                        <x-bs-admin::alert color="info">
                            <b>{{ $u('after') }}</b>
                            <ul id="cm-del-fx" tabindex="-1" class="ms-4 list-disc"><template x-for="f in delFx"><li x-text="f"></li></template></ul>
                            <template x-if="delMenuChecking"><p class="mt-1.5 text-small">{{ $u('fx_menu_checking') }}</p></template>
                            <template x-if="del && del.changed"><p class="mt-1.5 font-semibold">{{ $u('fx_menu_changed') }}</p></template>
                            <span class="mt-1.5 block text-small">{{ $u('no_undo') }}</span>
                        </x-bs-admin::alert>
                        <template x-if="del.err"><x-bs-admin::alert color="danger"><span x-text="del.err"></span></x-bs-admin::alert></template>
                    </div>
                </template>
            </x-bs-admin::confirm-dialog>
        @endforeach

        {{-- a question: a move to another section, or unsaved changes --}}
        <x-bs-admin::confirm-dialog state="ask" confirm="askOk()" cancel="askClose()" icon="ri-error-warning">
            <template x-if="ask && ask.lead"><p x-text="ask.lead"></p></template>
            <template x-for="ln in (ask && ask.lines) || []"><x-bs-admin::confirm-line><span x-text="ln"></span></x-bs-admin::confirm-line></template>
            <x-slot:alt>
                <span x-show="ask && ask.alt"><x-bs-admin::button variant="outline" color="primary" x-on:click="askAltGo()"><span x-text="ask && ask.alt ? ask.alt : {{ $j($u('unsaved_save')) }}">{{ $u('unsaved_save') }}</span></x-bs-admin::button></span>
            </x-slot:alt>
        </x-bs-admin::confirm-dialog>

        {{-- the address to copy by hand when the browser would not --}}
        <x-bs-admin::modal state="copyUrl" close="copyUrl = null" size="sm" :title="$u('copy')">
            <div class="flex flex-col gap-1.5">
                <label for="cm-copy" class="text-small font-semibold text-text-strong">{{ $u('copy_label') }}</label>
                <x-bs-admin::input id="cm-copy" readonly dir="ltr" x-bind:value="copyUrl" />
                <p class="text-small text-text-muted">{{ $u('copy_hint') }}</p>
            </div>
            <x-slot:footer>
                <x-bs-admin::button variant="outline" color="secondary" x-on:click="copyUrl = null">{{ __('admin.close') }}</x-bs-admin::button>
            </x-slot:footer>
        </x-bs-admin::modal>

        <x-bs-admin::toast state="toast" dismiss="toastClose" undo="toastUndo" action="toastAct" />
    </div>
    @include('admin::partials.media-picker-modal', ['pickedIds' => []])
@endif
</div>
