{{-- The audit log's screen, for the console and (with $onSite) for a website's own log: that one has no
     Website column, filter or detail, no «Dọn nhật ký», and its own name, line, guide and empty words. --}}
@php
    use App\Modules\Admin\Livewire\Platform\Audit\Index;
    use App\Modules\Admin\Support\AuditCatalog;
    use Illuminate\Support\Js;

    $time = fn ($at): string => $siteTime->forDisplay($at)?->format('d/m/Y H:i') ?? '—';
    $day = fn (string $date): string => $date === '' ? '…' : implode('/', array_reverse(explode('-', $date)));
    $whenLabels = [
        '' => __('admin.audit.when_all'), 'today' => __('admin.audit.when_today'),
        '7' => __('admin.audit.when_days', ['n' => 7]), '30' => __('admin.audit.when_days', ['n' => 30]), '90' => __('admin.audit.when_days', ['n' => 90]),
    ];
    $whenText = $when === Index::RANGE ? __('admin.audit.range', ['from' => $day($from), 'to' => $day($to)]) : ($when !== '' ? $whenLabels[$when] : '');
    $groupNames = [];
    foreach ($onSite ? AuditCatalog::siteGroups() : array_keys(AuditCatalog::GROUPS) as $g) {
        $groupNames[$g] = $catalog->groupLabel($g);
    }
    $sites = $onSite ? [] : $sites;
    $siteLabels = array_column($siteChoices, 'label', 'value');
    $personLabels = array_column($peopleChoices, 'label', 'value');

    $sections = [
        ['key' => 'groups', 'label' => __('admin.audit.f_groups'), 'icon' => 'ri-list-check-2', 'model' => 'groups', 'multiple' => true, 'value' => $groups,
            'options' => array_map(fn (string $g): array => ['value' => $g, 'label' => $groupNames[$g]], array_keys($groupNames))],
        ['key' => 'sites', 'label' => __('admin.audit.f_sites'), 'icon' => 'ri-global', 'model' => 'sites', 'multiple' => true, 'value' => $sites, 'options' => $siteChoices,
            'search' => ['model' => 'siteQuery', 'label' => __('admin.audit.site_search'), 'placeholder' => __('admin.audit.site_search_hint')]],
        ['key' => 'people', 'label' => __('admin.audit.f_people'), 'icon' => 'ri-user-3', 'model' => 'people', 'multiple' => true, 'value' => $people, 'options' => $peopleChoices],
        ['key' => 'when', 'label' => __('admin.audit.f_when'), 'icon' => 'ri-calendar-schedule', 'model' => 'when', 'value' => $when, 'default' => '',
            'options' => array_map(fn (string $v): array => ['value' => $v, 'label' => $whenLabels[$v]], Index::WHEN),
            'range' => ['from' => 'from', 'to' => 'to', 'from_label' => __('admin.audit.from'), 'to_label' => __('admin.audit.to')]]
            + ($when === Index::RANGE ? ['on' => true, 'summary' => $whenText, 'suffix' => ': '.$whenText] : []),
        ['key' => 'support', 'label' => __('admin.audit.f_support'), 'icon' => 'ri-user-shared', 'model' => 'support',
            'toggle' => ['call' => '$toggle(\'support\')', 'on' => $support, 'label' => __('admin.audit.support_only')]],
    ];
    if ($onSite) {
        $sections = array_values(array_filter($sections, fn (array $section): bool => $section['key'] !== 'sites'));
    }
    $active = count($groups) + count($sites) + count($people) + ($when !== '' ? 1 : 0) + ($support ? 1 : 0);

    // remove calls are fixed method names with Js::from() arguments, never raw input (filter-status contract)
    $chips = [];
    if (trim($q) !== '') {
        $chips[] = ['label' => __('admin.audit.chip_search', ['q' => trim($q)]), 'remove' => 'clearSearch'];
    }
    if ($whenText !== '') {
        $chips[] = ['label' => __('admin.audit.chip_when', ['when' => $whenText]), 'remove' => 'clearWhen'];
    }
    foreach ($people as $p) {
        $chips[] = ['label' => __('admin.audit.chip_person', ['name' => $personLabels[$p] ?? '—']), 'remove' => 'removePerson('.Js::from($p).')'];
    }
    foreach ($sites as $s) {
        $chips[] = ['label' => __('admin.audit.chip_site', ['name' => $siteLabels[$s] ?? '—']), 'remove' => 'removeSite('.Js::from($s).')'];
    }
    foreach ($groups as $g) {
        $chips[] = ['label' => $groupNames[$g], 'remove' => 'removeGroup('.Js::from($g).')'];
    }
    if ($support) {
        $chips[] = ['label' => __('admin.audit.support_only'), 'remove' => 'clearSupport'];
    }
    if ($session !== '') {
        $chips[] = ['label' => __('admin.audit.session_only'), 'remove' => 'clearSession'];
    }

    $site = fn ($row): string => $row->site_id === null ? __('admin.audit.no_site') : ($siteNames[$row->site_id] ?? '—');
    $cell = 'min-w-0 shrink-0 [overflow-wrap:anywhere]';
    // the card's facts, a dot between two of them: it hangs in the gap before its piece, so one that would
    // open a line falls outside the line and is clipped away (as .list-line does)
    $dot = "@max-[47.9375rem]:relative @max-[47.9375rem]:before:absolute @max-[47.9375rem]:before:content-['·'] @max-[47.9375rem]:before:-start-[calc(0.5em+0.5rem)] @max-[47.9375rem]:before:w-[0.5em] @max-[47.9375rem]:before:text-center";
    $exportWhy = match ($exportLock) {
        'support' => __('admin.support.locked'),
        'empty' => __('admin.audit.export_empty'),
        default => null,
    };
@endphp
<div class="flex flex-col gap-4">
    <x-bs-admin::screen-head :title="$title" :crumb="[['label' => $title]]"
        :desc="$onSite ? __('admin.activity.desc') : __('admin.audit.intro')" :mdesc="$onSite ? null : __('admin.audit.mdesc')"
        :guide="\App\Modules\Admin\Support\Guide\ScreenGuide::print($onSite ? 'activity' : 'audit', $title)">
        @if ($canPurge)
            <x-slot:more>
                {{-- ⋮ «Việc khác» of the log, for the platform super-admin only: «Dọn nhật ký» (its dialog
                     gives the focus back to this ⋮ through the opener's id) --}}
                <x-bs-admin::list.actions head name="" :label="__('admin.audit.more')" :title="__('admin.audit.more_title')" more-id="audit-cleanup-open">
                    <x-slot:menu>
                        <x-bs-admin::list.menu-item icon="ri-delete-bin" aria-haspopup="dialog" x-on:click="$dispatch('open-audit-cleanup')">{{ __('admin.audit.purge.open') }}</x-bs-admin::list.menu-item>
                    </x-slot:menu>
                </x-bs-admin::list.actions>
            </x-slot:more>
        @endif
        {{-- the main button: the rows the search and filters select, in the order shown. Locked (kept
             focusable, with why under the head) during a support session and while no row is selected. --}}
        @if ($exportLock === null)
            <x-bs-admin::button color="primary" id="audit-export" data-guide="export" class="shrink-0" :href="$exportUrl" :navigate="false"
                :title="__('admin.audit.export_title')" :label="__('admin.audit.export')" :short="__('admin.audit.export_short')">
                <x-bs-admin::icon name="ri-download-2" class="size-4" />
            </x-bs-admin::button>
        @else
            <x-bs-admin::button color="primary" id="audit-export" data-guide="export" class="shrink-0" aria-disabled="true" aria-describedby="audit-export-why"
                :title="$exportWhy" :label="__('admin.audit.export')" :short="__('admin.audit.export_short')">
                <x-bs-admin::icon :name="$exportLock === 'support' ? 'ri-lock' : 'ri-download-2'" class="size-4" />
            </x-bs-admin::button>
        @endif
    </x-bs-admin::screen-head>
    @if ($exportLock !== null)
        <p id="audit-export-why" class="-mt-2 flex max-w-[62ch] items-start gap-1.5 text-small text-text-muted">
            <x-bs-admin::icon name="ri-lock" class="mt-0.5 size-4 shrink-0" /><span>{{ $exportWhy }}</span>
        </p>
    @endif

    <div class="flex flex-wrap items-center gap-3">
        <div class="min-w-0 max-w-[26rem] flex-[1_1_16rem]">
            <x-bs-admin::search :label="__('admin.audit.search_label')" :placeholder="__('admin.audit.search_hint')" wire:model.live.debounce.400ms="q" data-guide="search" />
        </div>
        <x-bs-admin::filter-panel opens="dropdown" :sections="$sections" :active="$active" :results="__('admin.audit.show_results')" clear="clearFilters" />
        <x-bs-admin::sort-menu :options="[['key' => Index::SORT_NEW, 'label' => __('admin.audit.sort_new')], ['key' => Index::SORT_OLD, 'label' => __('admin.audit.sort_old')]]" :active="$sort" :lit="$sort !== Index::SORT_NEW" set="setSort" named />
    </div>

    <x-bs-admin::filter-status class="-mx-3 -mt-2" :chips="$chips" :clear="$chips === [] ? null : 'clearFilters'" />

    <div class="@container min-w-0 rounded-md border border-border bg-surface shadow-card">
        <div aria-hidden="true" class="hidden items-center gap-3 rounded-t-md border-b border-border bg-surface-muted px-4 py-2 text-small font-semibold text-text-muted @min-[48rem]:flex">
            <span class="w-33 shrink-0">{{ __('admin.audit.col_when') }}</span>
            <span class="min-w-50 flex-1">{{ __('admin.audit.col_what') }}</span>
            <span class="w-57.5 shrink-0 @max-[73.75rem]:w-50">{{ __('admin.audit.col_who') }}</span>
            @unless ($onSite)
                <span class="w-42.5 shrink-0">{{ __('admin.audit.col_site') }}</span>
            @endunless
            <span class="hidden w-37.5 shrink-0 @min-[73.8125rem]:block">{{ __('admin.audit.col_device') }}</span>
            <span class="w-5 shrink-0"></span>
        </div>

        <p wire:loading.delay class="sr-only" role="status">{{ __('admin.audit.loading') }}</p>

        @if ($failed !== null)
            <div class="flex flex-col items-start gap-3 px-4 py-5" role="alert">
                <h2 class="m-0 text-[calc(1rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __('admin.audit.error_title') }}</h2>
                <p class="m-0 max-w-[62ch]">{{ __($failed === 'timeout' ? ($onSite ? 'admin.activity.timeout_text' : 'admin.audit.timeout_text') : 'admin.audit.error_text') }}</p>
                <x-bs-admin::button wire:click="$refresh"><x-bs-admin::icon name="ri-refresh" class="size-4" />{{ __('admin.audit.retry') }}</x-bs-admin::button>
            </div>
        @elseif ($rows->isEmpty() && ! $filtering)
            <div class="flex flex-col items-start gap-3 px-4 py-5">
                <h2 class="m-0 text-[calc(1rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __('admin.audit.empty_title') }}</h2>
                <p class="m-0 max-w-[62ch]">{{ $onSite ? __('admin.activity.empty_text') : __('admin.audit.empty_text') }}</p>
            </div>
        @elseif ($rows->isEmpty())
            <div class="flex flex-col items-start gap-3 px-4 py-5">
                <h2 class="m-0 text-[calc(1rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __('admin.audit.nomatch_title') }}</h2>
                <p class="m-0 max-w-[62ch]">{{ __('admin.audit.nomatch_text') }}</p>
                <x-bs-admin::button variant="outline" color="secondary" wire:click="clearFilters">{{ __('admin.list.clear_filters') }}</x-bs-admin::button>
            </div>
        @else
            <ul class="m-0 list-none p-0" wire:loading.delay.class="opacity-60">
                @foreach ($rows as $row)
                    @php
                        $what = $catalog->label($row->action, $onSite);
                        $who = $entries->who($row);
                        $target = $entries->target($row);
                    @endphp
                    <li wire:key="audit-{{ $row->ulid }}" class="border-b border-border last:border-b-0">
                        <button type="button" id="audit-row-{{ $row->ulid }}" wire:click="openDetail({{ Js::from($row->ulid) }})" @if ($loop->first) data-guide="row-open" @endif
                                class="flex w-full min-w-0 items-center gap-3 px-4 py-2.5 text-start text-body text-text transition-colors hover:bg-surface-hover @max-[47.9375rem]:flex-wrap @max-[47.9375rem]:gap-x-2 @max-[47.9375rem]:gap-y-0.5 @max-[47.9375rem]:p-3">
                            <span class="w-33 shrink-0 tabular-nums @max-[47.9375rem]:order-2 @max-[47.9375rem]:w-auto @max-[47.9375rem]:text-small @max-[47.9375rem]:text-text-muted">{{ $time($row->created_at) }}</span>
                            <span class="min-w-50 flex-1 @max-[47.9375rem]:order-1 @max-[47.9375rem]:min-w-0">
                                <span class="block font-semibold leading-snug text-text-strong [overflow-wrap:anywhere]">{{ $what }}</span>
                                @if ($target !== '')
                                    <span class="block text-small text-text-muted [overflow-wrap:anywhere] @max-[47.9375rem]:hidden">{{ $target }}</span>
                                @endif
                            </span>
                            <span class="contents @max-[47.9375rem]:order-3 @max-[47.9375rem]:flex @max-[47.9375rem]:basis-full @max-[47.9375rem]:flex-wrap @max-[47.9375rem]:items-center @max-[47.9375rem]:gap-x-[calc(0.5em+1rem)] @max-[47.9375rem]:text-small @max-[47.9375rem]:text-text-muted @max-[47.9375rem]:[clip-path:inset(-100vh_-100vw_-100vh_-0.5rem)]">
                                <span class="{{ $cell }} {{ $dot }} w-57.5 @max-[73.75rem]:w-50 @max-[47.9375rem]:w-auto @max-[47.9375rem]:max-w-full @max-[47.9375rem]:shrink">
                                    <span class="inline-flex max-w-full flex-wrap items-center gap-x-1.5 gap-y-1">
                                        @if ($entries->isSupport($row))
                                            <x-bs-admin::badge color="warning" soft pill><x-bs-admin::icon name="ri-user-shared" class="size-3.5" />{{ __('admin.audit.support_badge') }}</x-bs-admin::badge>
                                        @endif
                                        <span class="min-w-0">{{ $who }}</span>
                                    </span>
                                </span>
                                @unless ($onSite)
                                    <span class="{{ $cell }} {{ $dot }} w-42.5 @max-[47.9375rem]:w-auto @max-[47.9375rem]:max-w-full @max-[47.9375rem]:shrink">{{ $site($row) }}</span>
                                @endunless
                                <span class="{{ $cell }} {{ $dot }} hidden w-37.5 @min-[73.8125rem]:block @max-[47.9375rem]:block @max-[47.9375rem]:w-auto @max-[47.9375rem]:max-w-full @max-[47.9375rem]:shrink">{{ str_replace(' ·', "\u{A0}·", ($entries->ip($row) ?? '—').' · '.$entries->device($row)) }}</span>
                            </span>
                            <span class="sr-only">{{ __('admin.audit.open_row') }}</span>
                            <x-bs-admin::icon name="chevron-right" class="size-5 shrink-0 text-text-muted @max-[47.9375rem]:hidden" />
                        </button>
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($failed === null && $rows->isNotEmpty())
            <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-t border-border px-4 py-2.5">
                <label class="flex items-center gap-2 text-small">
                    {{ __('admin.audit.per_page') }}
                    <select wire:model.live="per" class="field rounded border border-border-input bg-surface px-2 text-text-strong">
                        @foreach (Index::PER_PAGE as $n)
                            <option value="{{ $n }}">{{ $n }}</option>
                        @endforeach
                    </select>
                </label>
                <nav class="flex gap-2" aria-label="{{ __('admin.audit.pager') }}">
                    <x-bs-admin::button size="sm" variant="outline" color="secondary" :disabled="$newer === null" wire:click="newer({{ Js::from((string) $newer) }})">
                        <x-bs-admin::icon name="chevron-left" class="size-4" />{{ __('admin.audit.'.($sort === Index::SORT_OLD ? 'prev_old' : 'prev')) }}
                    </x-bs-admin::button>
                    <x-bs-admin::button size="sm" variant="outline" color="secondary" :disabled="$older === null" wire:click="older({{ Js::from((string) $older) }})">
                        {{ __('admin.audit.'.($sort === Index::SORT_OLD ? 'next_old' : 'next')) }}<x-bs-admin::icon name="chevron-right" class="size-4" />
                    </x-bs-admin::button>
                </nav>
            </div>
        @endif
    </div>

    @if ($openRow !== null)
        @php
            $group = $catalog->groupOf($openRow->action);
            $staff = $entries->staff($openRow);
            $details = $entries->details($openRow);
            $openTarget = $entries->target($openRow);
            $rowSession = (string) $openRow->getAttribute('support_session_ulid');
        @endphp
        <x-bs-admin::drawer :title="$catalog->label($openRow->action, $onSite)"
                            :subtitle="$time($openRow->created_at).($group !== null ? ' · '.$catalog->groupLabel($group) : '')"
                            close="closeDetail" :return-to="'audit-row-'.$openRow->ulid" :close-label="__('admin.audit.detail_close')"
                            wire:key="audit-detail-{{ $openRow->ulid }}">
            @if ($staff !== null)
                <div role="note" class="flex items-start gap-2 rounded bg-warning-soft px-3.5 py-3 text-warning-text">
                    <x-bs-admin::icon name="ri-user-shared" class="mt-0.5 size-5 shrink-0" />
                    <span class="min-w-0 [overflow-wrap:anywhere]">{{ __('admin.audit.support_note', ['staff' => $staff, 'brand' => app(\App\Modules\Shared\Support\PlatformBrand::class)->name(), 'member' => $entries->member($openRow)]) }}@if ($reason !== null) {{ __('admin.audit.support_reason', ['reason' => $reason]) }}@endif</span>
                </div>
            @endif
            <dl class="m-0 grid grid-cols-[minmax(0,8.125rem)_minmax(0,1fr)] gap-x-4 gap-y-2 @max-[25rem]:grid-cols-1 @max-[25rem]:gap-y-0.5">
                @foreach (array_filter([
                    'd_who' => $entries->who($openRow),
                    'd_site' => $onSite ? null : $site($openRow),
                    'd_target' => $openTarget !== '' ? $openTarget : '—',
                    'd_ip' => $entries->ip($openRow) ?? '—',
                    'd_device' => $entries->device($openRow),
                ], fn (?string $value): bool => $value !== null) as $key => $value)
                    <dt class="text-text-muted @max-[25rem]:mt-2">{{ __('admin.audit.'.$key) }}</dt>
                    <dd class="m-0 text-text-strong [overflow-wrap:anywhere]">{{ $value }}</dd>
                @endforeach
            </dl>
            @if ($details !== [])
                <div>
                    <h3 class="m-0 mb-1.5 text-small font-semibold text-text-strong">{{ __('admin.audit.d_detail') }}</h3>
                    <dl class="m-0 grid grid-cols-[minmax(0,8.125rem)_minmax(0,1fr)] gap-x-4 gap-y-2 @max-[25rem]:grid-cols-1 @max-[25rem]:gap-y-0.5">
                        @foreach ($details as $detail)
                            <dt class="text-text-muted @max-[25rem]:mt-2">{{ $detail['label'] }}</dt>
                            <dd class="m-0 text-text-strong [overflow-wrap:anywhere]">{{ $detail['value'] }}</dd>
                        @endforeach
                    </dl>
                </div>
            @endif
            <x-slot:footer>
                @if ($rowSession !== '' && $rowSession !== $session)
                    <x-bs-admin::button variant="outline" color="secondary" wire:click="showSession">
                        <x-bs-admin::icon name="ri-filter-3" class="size-4" />{{ __('admin.audit.d_session') }}
                    </x-bs-admin::button>
                @endif
                <x-bs-admin::button @click="hide()">{{ __('admin.audit.close') }}</x-bs-admin::button>
            </x-slot:footer>
        </x-bs-admin::drawer>
    @endif

    @if ($canPurge)
        <livewire:admin.platform.audit.cleanup-dialog />
    @endif
</div>
