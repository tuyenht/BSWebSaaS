@php
    use App\Modules\Admin\Livewire\Platform\Sites\Index;
    use App\Modules\Admin\Support\Sites\SiteDirectory;
    use Illuminate\Support\Js;
    use Illuminate\Support\Number;

    $num = fn (int $n): string => Number::format($n, locale: app()->getLocale());
    $plansById = $planList->keyBy('id');
    $planName = function (?int $id) use ($plansById): string {
        $plan = $id === null ? null : $plansById->get($id);
        if ($plan === null) {
            return __('admin.customers_no_plan');
        }

        return $plan->is_active ? $plan->name : __('admin.customers_plan_legacy', ['plan' => $plan->name]);
    };
    $created = fn ($at): string => $siteTime->forDisplay($at)?->locale(app()->getLocale())->isoFormat('L') ?? '—';

    $groups = [];
    foreach (Index::TABS as $key) {
        $groups[] = ['key' => $key, 'label' => __('admin.psites.group_'.$key), 'count' => $counts[$key] ?? 0];
    }
    $groupLabel = $tab === 'all' ? null : (collect($groups)->firstWhere('key', $tab)['label'] ?? null);

    $colLabels = ['kh' => __('admin.psites.col_customer'), 'type' => __('admin.psites.col_type'), 'date' => __('admin.psites.col_created')];
    $show = fn (string $k): bool => in_array($k, $cols, true);
    $typeOptions = $typeList->map(fn ($t): array => ['value' => $t->key, 'label' => SiteDirectory::typeName($t), 'count' => $typeCounts[$t->id] ?? 0])->values()->all();
    $planOptions = $planList->map(fn ($p): array => [
        'value' => $p->key,
        'label' => $p->is_active ? $p->name : __('admin.customers_plan_legacy', ['plan' => $p->name]),
        'count' => $planCounts[$p->id] ?? 0,
    ])->values()->all();

    // the board's «Tên miền» filter: the row badge's states, then «Chỉ địa chỉ tạm» (SiteDirectory::domainTest)
    $domainNames = [
        'ip' => __('admin.psites.domain_ip'),
        'wait' => __('admin.psites.domain_wait'),
        'broken' => __('admin.psites.domain_broken_any'),
        'stopped' => __('admin.psites.domain_stopped'),
        'sub' => __('admin.psites.domain_sub'),
    ];
    $domainOptions = array_map(fn (string $k): array => ['value' => $k, 'label' => $domainNames[$k], 'count' => $domainCounts[$k] ?? 0], SiteDirectory::DOMAIN_STATES);

    $sections = [
        ['key' => 'status', 'label' => __('admin.psites.filter_status'), 'icon' => 'ri-flag', 'model' => 'tab', 'value' => $tab, 'default' => 'all',
            'sheet' => true, 'class' => 'min-[900px]:hidden',
            'options' => array_map(fn (array $g): array => ['value' => $g['key'], 'label' => $g['label'], 'count' => $g['count']], $groups)],
    ];
    if ($typeOptions !== []) {
        $sections[] = ['key' => 'type', 'label' => __('admin.psites.filter_type'), 'icon' => 'ri-layout-2', 'model' => 'types', 'multiple' => true, 'value' => $types, 'reset' => 'clearTypes', 'options' => $typeOptions];
    }
    if ($planOptions !== []) {
        $sections[] = ['key' => 'plan', 'label' => __('admin.psites.filter_plan'), 'icon' => 'ri-price-tag-3', 'model' => 'plans', 'multiple' => true, 'value' => $plans, 'reset' => 'clearPlans', 'options' => $planOptions];
    }
    $sections[] = ['key' => 'domain', 'label' => __('admin.psites.filter_domain'), 'icon' => 'ri-global', 'model' => 'domains', 'multiple' => true, 'value' => $domains, 'reset' => 'clearDomains', 'options' => $domainOptions];
    // a view choice, not a filter: there exactly while the rows are cards
    $sections[] = ['key' => 'card', 'label' => __('admin.psites.filter_on_card'), 'model' => 'cols', 'multiple' => true, 'value' => $cols, 'sheet' => true,
        'class' => '@min-[37.5rem]/ws:hidden', 'on' => false,
        'options' => array_map(fn (string $k, string $l): array => ['value' => $k, 'label' => $l], array_keys($colLabels), $colLabels)];

    $chosenTypes = array_values(array_filter($types, fn (string $k): bool => $typeList->contains('key', $k)));
    $chosenPlans = array_values(array_filter($plans, fn (string $k): bool => $planList->contains('key', $k)));
    $q = trim($search);
    $chosenDomains = array_values(array_intersect(SiteDirectory::DOMAIN_STATES, $domains));
    $narrowed = $searching || $chosenTypes !== [] || $chosenPlans !== [] || $chosenDomains !== [];
    // remove calls are fixed method names with Js::from() arguments, never raw input (filter-status contract)
    $chips = [];
    if ($searching) {
        $chips[] = ['label' => __('admin.psites.chip_search', ['q' => $q]), 'remove' => 'clearSearch', 'aria' => __('admin.psites.chip_search_aria')];
    }
    foreach ($chosenTypes as $key) {
        $name = SiteDirectory::typeName($typeList->firstWhere('key', $key));
        $chips[] = ['label' => __('admin.psites.chip_type', ['type' => $name]), 'remove' => 'removeType('.Js::from($key).')', 'aria' => __('admin.psites.chip_remove_aria', ['name' => $name])];
    }
    foreach ($chosenPlans as $key) {
        $name = $planList->firstWhere('key', $key)->name;
        $chips[] = ['label' => __('admin.psites.chip_plan', ['plan' => $name]), 'remove' => 'removePlan('.Js::from($key).')', 'aria' => __('admin.psites.chip_remove_aria', ['name' => $name])];
    }
    foreach ($chosenDomains as $key) {
        $chips[] = ['label' => __('admin.psites.chip_domain', ['domain' => $domainNames[$key]]), 'remove' => 'removeDomain('.Js::from($key).')', 'aria' => __('admin.psites.chip_remove_aria', ['name' => $domainNames[$key]])];
    }
    $matched = $counts[$tab] ?? 0;
    $filtering = $tab !== 'all' || $narrowed;
    $chosen = count($chosenTypes) + count($chosenPlans) + count($chosenDomains);
    $busy = 'search,tab,types,plans,domains,per,older,newer,clearFilters,clearTypes,clearPlans,clearDomains,removeType,removePlan,removeDomain,clearSearch,$refresh';
    // the board's domain note (.wn-dst): coloured words with their icon after the address, not a chip
    $domainTones = [
        'stopped' => ['text-danger-text', 'ri-close-circle'],
        'broken' => ['text-danger-text', 'ri-error-warning'],
        'wait' => ['text-warning-text', 'ri-time'],
        'ip' => ['text-info-text', 'ri-route'],
    ];
    $lostAfter = \App\Modules\Tenancy\Domains\DomainHealth::LOST_AFTER_DAYS;
    // the ticked websites of the page, and those of them each button can take
    $pageUlids = $rows->pluck('ulid')->all();
    $pickedRows = $rows->whereIn('ulid', $picked);
    $pickedUlids = $pickedRows->pluck('ulid')->all();
    $allState = $pickedUlids === [] ? false : (count($pickedUlids) === count($pageUlids) ? true : 'mixed');
    $selectCall = 'togglePick('.Js::from($pageUlids).')';
    $canSuspend = $pickedRows->where('status', 'active')->pluck('ulid')->values()->all();
    $canReopen = $pickedRows->whereIn('status', ['suspended', 'paused'])->pluck('ulid')->values()->all();
    $skipped = count($pickedUlids) - count($canSuspend);
    $skipText = $createLock ?? ($skipped === 0 ? null : __('admin.psites.bulk_skip', ['n' => $num($skipped)]));
    // the locked «Tạo website»'s click: its reason in a toast with the lock mark, kept until closed
    $createToast = $createLock === null ? null : Js::from(['text' => $createLock, 'icon' => \Illuminate\Support\Facades\Blade::render('<x-bs-admin::icon name="ri-lock" class="size-4" />'), 'stay' => true, 'close' => __('admin.close')]);
@endphp
<div class="flex flex-col gap-4">
    <x-bs-admin::screen-head :title="__('admin.platform_sites')"
        :crumb="[['label' => __('admin.platform_sites')]]"
        :desc="__('admin.psites.desc')" :mdesc="__('admin.psites.mdesc')"
        :guide="\App\Modules\Admin\Support\Guide\ScreenGuide::print('sites', __('admin.platform_sites'))">
        {{-- «Tạo website» (board 04's header button): locked with the reason for a member who may only look --}}
        @if ($createLock !== null)
            <x-bs-admin::button color="primary" class="shrink-0" data-guide="add" aria-disabled="true" :title="$createLock"
                :aria-label="__('admin.psites.wz_add').' — '.$createLock"
                x-on:click="$bsToast({{ $createToast }})"
                :label="__('admin.psites.wz_add')" :short="__('admin.psites.wz_add_short')">
                <x-bs-admin::icon name="ri-lock" class="size-4" />
            </x-bs-admin::button>
        @else
            <x-bs-admin::button color="primary" class="shrink-0" data-guide="add" :href="route('platform.sites.create')" :title="__('admin.psites.wz_add_tip')"
                :label="__('admin.psites.wz_add')" :short="__('admin.psites.wz_add_short')">
                <x-bs-admin::icon name="ri-add" class="size-4" />
            </x-bs-admin::button>
        @endif
    </x-bs-admin::screen-head>

    @if ($roleStrip !== null)
        <p role="note" class="m-0 flex items-start gap-2 rounded border border-border bg-surface-muted px-3.5 py-2.5 text-body text-text [overflow-wrap:anywhere]">
            <x-bs-admin::icon name="ri-shield-user" class="mt-0.5 size-5 shrink-0 text-text-muted" />
            <span>{{ $roleStrip }}</span>
        </p>
    @endif

    {{-- The list card: groups (from 900) · search + tools · the active-filter line · the rows · the pager. Below 600
         the card frame moves onto the rows, so the tools stand on the page and the first record comes up sooner. --}}
    <div class="@container/ws min-w-0 min-[600px]:rounded-md min-[600px]:border min-[600px]:border-border min-[600px]:bg-surface min-[600px]:shadow-card">
      <div class="@container/lt flex min-w-0 flex-col">
        <x-bs-admin::group-row :groups="$groups" :active="$tab" model="tab" :label="__('admin.psites.groups_label')" />

        <div class="flex flex-wrap items-center gap-3 pb-3 min-[600px]:px-4 min-[600px]:pt-4 min-[900px]:pt-3">
            <div class="min-w-0 flex-[1_1_12rem] text-body min-[900px]:max-w-[30em]">
                <x-bs-admin::search id="sites-search" :label="__('admin.psites.search_label')" :placeholder="__('admin.psites.search_placeholder')"
                    maxlength="{{ SiteDirectory::SEARCH_MAX }}" wire:model.live.debounce.300ms="search" data-guide="search" />
            </div>
            @if ($pageUlids !== [])
                <div class="min-w-0 @min-[48rem]/ws:hidden">
                    <x-bs-admin::list.check :checked="$allState" :label="__('admin.psites.sel_all')" :aria-label="__('admin.psites.sel_all_aria')" visible wire:click="{{ $selectCall }}" />
                </div>
            @endif
            <x-bs-admin::filter-panel opens="dropdown" class="shrink-0 flex-nowrap" data-guide="filter" :sections="$sections" :label="__('admin.list.filter')"
                :active="$chosen" :active-narrow="$chosen + ($tab !== 'all' ? 1 : 0)"
                :results="__('admin.psites.filter_see', ['n' => $num($matched)])" clear="clearFilters" />
            {{-- Sắp xếp (board 04 .wn-sortw): beside Lọc below 900, from 900 at the row's end before Cột; in a card
                 under 310px (19.37rem) the icon alone (its name and tooltip still say the order) --}}
            <x-bs-admin::sort-menu class="min-[900px]:ms-auto @max-[19.37rem]/ws:[&>button]:w-control @max-[19.37rem]/ws:[&>button]:px-0 @max-[19.37rem]/ws:[&_[data-sort-text]]:hidden" :options="array_map(fn (string $k): array => ['key' => $k, 'label' => __('admin.psites.sort_'.$k)], SiteDirectory::SORTS)"
                :active="$sort" :lit="$sort !== SiteDirectory::SORTS[0]" set="setSort" />
            {{-- Cột (from 900): Website, Trạng thái and Thao tác always show --}}
            <x-bs-admin::cols-menu class="hidden shrink-0 min-[900px]:block" id="sites-cols" :options="$colLabels" :selected="array_values(array_intersect(Index::COLS, $cols))"
                :locked="[__('admin.psites.col_site'), __('admin.psites.col_status'), __('admin.actions')]" />
        </div>

        {{-- Below 900: "Tạm ngưng · N website · Bỏ lọc" + chips. From 900 the groups say the status, so the line only
             lists the search and the filters. --}}
        <x-bs-admin::filter-status class="-mx-3 -mt-1 mb-2 min-[600px]:mx-1 min-[900px]:hidden" :group="$groupLabel"
            :summary="$filtering ? __('admin.psites.filter_summary', ['n' => $num($matched)]) : null" :chips="$chips" :clear="$filtering ? 'clearFilters' : null" />
        @if ($narrowed)
            <x-bs-admin::filter-status class="-mt-1 mb-2 min-[600px]:mx-1 max-[899.98px]:hidden" :summary="__('admin.psites.filtering')"
                :chips="$chips" clear="clearFilters" />
        @endif

        @if ($pickedUlids !== [])
            <x-bs-admin::list.bulk :label="__('admin.psites.bulk_region')" :status="__('admin.psites.bulk_selected', ['n' => $num(count($pickedUlids))])"
                clear="clearPicked" :clear-label="__('admin.psites.bulk_clear')" :skip="$skipText">
                {{-- each button opens the dialog on the ticked websites it can take, and says how many they are --}}
                <x-bs-admin::button size="sm" variant="outline" color="danger" :aria-disabled="$canSuspend === [] || $createLock !== null ? 'true' : 'false'" :title="$createLock"
                    :x-on:click="$canSuspend === [] || $createLock !== null ? null : '$dispatch(\'open-site-status\', { mode: \'suspend\', ulids: '.Js::from($canSuspend).' })'">
                    <x-bs-admin::icon name="ri-pause-circle" class="size-4" /> {{ __('admin.psites.bulk_suspend', ['n' => $num(count($canSuspend))]) }}
                </x-bs-admin::button>
                <x-bs-admin::button size="sm" variant="outline" color="secondary" :aria-disabled="$canReopen === [] || $createLock !== null ? 'true' : 'false'" :title="$createLock"
                    :x-on:click="$canReopen === [] || $createLock !== null ? null : '$dispatch(\'open-site-status\', { mode: \'resume\', ulids: '.Js::from($canReopen).' })'">
                    <x-bs-admin::icon name="ri-play-circle" class="size-4" /> {{ __('admin.psites.bulk_reopen', ['n' => $num(count($canReopen))]) }}
                </x-bs-admin::button>
            </x-bs-admin::list.bulk>
        @endif

        <p wire:loading.delay class="sr-only" role="status" wire:target="{{ $busy }}">{{ __('admin.psites.loading') }}</p>

        <div class="min-w-0 @max-[56.25rem]/lt:order-3 max-[599.98px]:rounded-md max-[599.98px]:border max-[599.98px]:border-border max-[599.98px]:bg-surface max-[599.98px]:[&_.list-g]:border-t-0">
            @if ($failed)
                <div role="alert">
                    <x-bs-admin::list.state icon="ri-wifi-off" kind="error" :title="__('admin.psites.error_title')">
                        {{ __('admin.psites.error_body') }}
                        <x-slot:action>
                            <x-bs-admin::button color="primary" wire:click="$refresh"><x-bs-admin::icon name="ri-refresh" class="size-4" />{{ __('admin.list.retry') }}</x-bs-admin::button>
                        </x-slot:action>
                    </x-bs-admin::list.state>
                </div>
            @else
                <x-bs-admin::list kind="facts" id="sites-list" tabindex="-1" data-cols="sites" :data-sup="$canImpersonate ? '1' : null" :label="__('admin.psites.list_label')" :busy="$busy">
                    @if ($rows->isNotEmpty())
                        <x-bs-admin::list.head>
                            <x-bs-admin::list.cell head col="chk">
                                <x-bs-admin::list.check :checked="$allState" :label="__('admin.psites.sel_all_aria')" wire:click="{{ $selectCall }}" />
                            </x-bs-admin::list.cell>
                            <x-bs-admin::list.cell head col="main">{{ __('admin.psites.col_site') }}</x-bs-admin::list.cell>
                            @if ($show('kh'))<x-bs-admin::list.cell head col="f1">{{ __('admin.psites.col_customer') }}</x-bs-admin::list.cell>@endif
                            @if ($show('type'))<x-bs-admin::list.cell head col="f2">{{ __('admin.psites.col_type') }}</x-bs-admin::list.cell>@endif
                            @if ($show('date'))<x-bs-admin::list.cell head col="f3">{{ __('admin.psites.col_created') }}</x-bs-admin::list.cell>@endif
                            <x-bs-admin::list.cell head col="st">{{ __('admin.psites.col_status') }}</x-bs-admin::list.cell>
                            <x-bs-admin::list.cell head col="act">{{ __('admin.actions') }}</x-bs-admin::list.cell>
                        </x-bs-admin::list.head>
                    @endif

                    @forelse ($rows as $site)
                        @php
                            $href = route('platform.sites.show', $site->ulid);
                            $statusLabel = __('admin.psites.status_'.$site->status);
                            $host = SiteDirectory::shownHost($site);
                            $served = SiteDirectory::servedHost($site);
                            $ds = SiteDirectory::domainState($site);
                            $customer = $site->tenant;
                            $customerName = $customer?->name ?? '';
                            // a customer with no plan reads «Chưa có gói» alone, not «Gói Chưa có gói»
                            $plan = $customer?->plan_id !== null && $plansById->has($customer->plan_id)
                                ? __('admin.psites.plan_of', ['plan' => $planName($customer->plan_id)])
                                : __('admin.customers_no_plan');
                            $typeName = SiteDirectory::typeName($site->siteType) ?? '—';
                            $date = $created($site->created_at);
                        @endphp
                        <x-bs-admin::list.row wire:key="ws-{{ $site->ulid }}" :selected="in_array($site->ulid, $pickedUlids, true)">
                            <x-bs-admin::list.cell col="chk">
                                <x-bs-admin::list.check :checked="in_array($site->ulid, $pickedUlids, true)" :label="__('admin.psites.sel_one', ['name' => $site->name])" wire:click="togglePick({{ Js::from([$site->ulid]) }})" />
                            </x-bs-admin::list.cell>
                            <x-bs-admin::list.cell col="main">
                                <x-bs-admin::list.name :href="$href" data-guide="row-open">{{ $site->name }}</x-bs-admin::list.name>
                                <p class="list-sub m-0">
                                    <span class="[overflow-wrap:anywhere]">{{ $host ?? __('admin.no_domain') }}</span>
                                    @if ($ds !== null)
                                        · <span class="inline-flex items-center gap-1 text-caption font-semibold {{ $domainTones[$ds['state']][0] }}"><x-bs-admin::icon :name="$domainTones[$ds['state']][1]" class="size-[calc(0.875rem+var(--user-text-boost))] shrink-0" />{{ __('admin.psites.domain_'.$ds['state'], ['days' => $num($ds['days']), 'left' => $num(max(0, $lostAfter - $ds['days']))]) }}</span>
                                    @endif
                                </p>
                                <p class="list-line m-0">
                                    <x-bs-admin::status-pill :status="$site->status">{{ $statusLabel }}</x-bs-admin::status-pill>
                                    <span>{{ $host ?? __('admin.no_domain') }}</span>
                                    @if ($show('kh'))<span>{{ $plan }}</span>@endif
                                    @if ($show('date'))<span>{{ $date }}</span>@endif
                                    @if ($show('type'))<span>{{ $typeName }}</span>@endif
                                    @if ($show('kh') && $customerName !== '' && $customerName !== $site->name)<span>{{ __('admin.psites.card_customer_is', ['name' => $customerName]) }}</span>@endif
                                </p>
                            </x-bs-admin::list.cell>
                            @if ($show('kh'))
                                <x-bs-admin::list.cell col="f1">
                                    <span class="block [overflow-wrap:anywhere]">{{ $customerName !== '' ? $customerName : '—' }}</span>
                                    <span class="block text-small text-text-muted">{{ $plan }}</span>
                                </x-bs-admin::list.cell>
                            @endif
                            @if ($show('type'))<x-bs-admin::list.cell col="f2">{{ $typeName }}</x-bs-admin::list.cell>@endif
                            @if ($show('date'))<x-bs-admin::list.cell col="f3">{{ $date }}</x-bs-admin::list.cell>@endif
                            <x-bs-admin::list.cell col="st">
                                <x-bs-admin::status-pill :status="$site->status">{{ $statusLabel }}</x-bs-admin::status-pill>
                            </x-bs-admin::list.cell>
                            <x-bs-admin::list.cell col="act">
                                <x-bs-admin::list.actions :name="$site->name" :title="__('admin.psites.row_menu_title', ['name' => $site->name])">
                                    @if ($served !== null)
                                        <x-bs-admin::button size="sm" variant="soft" color="primary" :href="'https://'.$served" :navigate="false" target="_blank" rel="noopener" data-row-btn
                                            :aria-label="__('admin.psites.open_site_aria', ['name' => $site->name])">
                                            <x-bs-admin::icon name="ri-external-link" class="size-4" /> {{ __('admin.psites.open_site') }}
                                        </x-bs-admin::button>
                                    @endif
                                    @if ($canImpersonate)
                                        <x-bs-admin::button size="sm" variant="soft" color="primary" data-row-btn data-sup-btn
                                            :aria-label="__('admin.psites.support_aria', ['name' => $site->name])" :title="__('admin.psites.support_hint')"
                                            x-on:click="$dispatch('open-support-start', { ulid: {{ Js::from($site->ulid) }} })">
                                            <x-bs-admin::icon name="ri-user-shared" class="size-4" /> {{ __('admin.support.start_title') }}
                                        </x-bs-admin::button>
                                    @endif
                                    <x-slot:menu>
                                        <p class="list-mh m-0" aria-hidden="true">{{ __('admin.psites.row_menu_title', ['name' => $site->name]) }}</p>
                                        @if ($served !== null)
                                            <x-bs-admin::list.menu-item icon="ri-external-link" :href="'https://'.$served" target="_blank" rel="noopener">{{ __('admin.psites.open_site') }}</x-bs-admin::list.menu-item>
                                        @endif
                                        @if ($canImpersonate)
                                            {{-- only while the row's own button is hidden (data-xm="rb") --}}
                                            <x-bs-admin::list.menu-item icon="ri-user-shared" data-xm="rb"
                                                x-on:click="$dispatch('open-support-start', { ulid: {{ Js::from($site->ulid) }} })">{{ __('admin.support.start_title') }}</x-bs-admin::list.menu-item>
                                        @endif
                                        <x-bs-admin::list.menu-item icon="ri-file-list-3" :href="$href" wire:navigate>{{ __('admin.psites.view_detail') }}</x-bs-admin::list.menu-item>
                                        @if ($canOpenCustomers && $customer !== null)
                                            <x-bs-admin::list.menu-item icon="ri-building-2" :href="route('platform.tenants.show', $customer->ulid)" wire:navigate>{{ __('admin.psites.view_customer') }}</x-bs-admin::list.menu-item>
                                        @endif
                                        @if ($site->status !== 'archived')
                                            <x-bs-admin::list.menu-sep />
                                            @include('admin::livewire.platform.sites.partials.status-items', ['lock' => $createLock])
                                        @endif
                                    </x-slot:menu>
                                </x-bs-admin::list.actions>
                            </x-bs-admin::list.cell>
                        </x-bs-admin::list.row>
                    @empty
                        <x-bs-admin::list.row>
                            <x-bs-admin::list.cell col="full">
                                @if ($filtering)
                                    <x-bs-admin::list.state icon="ri-search" :title="__('admin.psites.nomatch_title')">
                                        {{ __('admin.psites.nomatch_body') }}
                                        <x-slot:action>
                                            <x-bs-admin::button variant="outline" color="primary" wire:click="clearFilters">{{ __('admin.list.clear_filters') }}</x-bs-admin::button>
                                        </x-slot:action>
                                    </x-bs-admin::list.state>
                                @else
                                    <x-bs-admin::list.state icon="ri-window" :title="__('admin.psites.empty_title')">
                                        {{ __('admin.psites.empty_body') }}
                                        @if ($createLock === null)
                                            <x-slot:action>
                                                <x-bs-admin::button color="primary" :href="route('platform.sites.create')">
                                                    <x-bs-admin::icon name="ri-add" class="size-4" />{{ __('admin.psites.wz_add') }}
                                                </x-bs-admin::button>
                                            </x-slot:action>
                                        @endif
                                    </x-bs-admin::list.state>
                                @endif
                            </x-bs-admin::list.cell>
                        </x-bs-admin::list.row>
                    @endforelse
                </x-bs-admin::list>

                @if ($rows->isNotEmpty())
                    <x-bs-admin::list.pager :older="$older" :newer="$newer" :sizes="SiteDirectory::PER_PAGE" model="per"
                        :label="__('admin.psites.pager_label')" :per-label="__('admin.customers_per_page')"
                        :prev="__('admin.customers_prev')" :next="__('admin.customers_next')" />
                @endif
            @endif
        </div>
      </div>
    </div>
    @if ($canImpersonate)
        <livewire:admin.platform.support.start-dialog />
    @endif
    @if ($createLock === null)
        <livewire:admin.platform.sites.reopen-dialog />
        <livewire:admin.platform.sites.status-dialog />
    @endif
</div>
