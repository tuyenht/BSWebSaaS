{{-- «Chọn khối để chèn» of «Trình dựng» (board 27:931-950), opened by «Chèn khối vào đây» or «Thêm khối
     vào cuối trang» on the page (bs-ins-pick, with the place): everything goes in at that place. «Khối dùng
     chung» (when the site may place them) opens the shared block picker for the same place; «Khối trống»
     lists every block this content may hold, as «Thêm Khối» does, to fill in; «Khối dựng sẵn» are the
     platform's ready-made blocks (PageTemplateLibrary::presets), already filled with sample text, by
     group, each
     with its small picture as the template dialog's; the chips pick what is listed («Hay dùng» first: the ones
     the library puts first), and a search looks through the ready-made and the empty blocks alike; a chip ends it. A choice closes the dialog and the builder chooses what went in (bs-ins-done); when nothing
     went in the dialog stays open and says why in plain words. Alpine part bsInsPick (admin-builder.js,
     loaded lazily). Drawn while the builder is open; takes $availableTypes, $kinds and $sharedPicker. --}}
@php
    $insGroups = [];
    $insCards = [];
    $insRows = [];
    $insThumbs = [];
    $insLibrary = app(\App\Modules\Admin\Support\Builder\PageTemplateLibrary::class);
    // a block that lists product categories has nothing to show on a website without one
    $insWithout = app(\App\Modules\Admin\Support\Builder\CategoryPicker::class)->hasProductCategories() ? [] : $insLibrary->presetsReadingCategories();
    foreach ($insLibrary->presets() as $insItem) {
        if (in_array($insItem['key'], $insWithout, true)) {
            continue;
        }
        $insGroup = array_search($insItem['group'], $insGroups, true);
        if ($insGroup === false) {
            $insGroup = count($insGroups);
            $insGroups[] = $insItem['group'];
        }
        $insCards[] = $insItem;
        $insRows[$insItem['key']] = [
            \App\Modules\Admin\Support\Builder\PageTemplateLibrary::fold($insItem['label']),
            \App\Modules\Admin\Support\Builder\PageTemplateLibrary::fold($insItem['label'].' '.$insItem['desc'].' '.$insItem['group']),
            $insGroup,
            $insItem['hot'] ?? 0,
        ];
        $insThumbs[$insItem['key']] = \App\Modules\Admin\Support\Builder\PageThumbnails::outline($insLibrary->preset($insItem['key'])['blocks'] ?? []);
    }
    $insBlank = [];
    foreach ($availableTypes as $insType) {
        $insKind = $kinds[$insType] ?? \App\Modules\Admin\Support\BlockKinds::of($insType);
        $insBlank[$insType] = $insKind + ['hint' => \App\Modules\Admin\Support\BlockKinds::hint($insType)];
        $insFold = \App\Modules\Admin\Support\Builder\PageTemplateLibrary::fold($insKind['label'].' '.$insBlank[$insType]['hint']);
        $insRows['type:'.$insType] = [\App\Modules\Admin\Support\Builder\PageTemplateLibrary::fold($insKind['label']), $insFold, 'blank', 0];
    }
    $insNames = array_map(\App\Modules\Admin\Support\Builder\PageTemplateLibrary::shortGroup(...), $insGroups);
    $insChips = ['hot' => __('entries.tpl.chip_hot')] + $insNames + ['blank' => __('entries.ins.chip_blank'), 'all' => __('entries.tpl.chip_all')];
    $insIcon = 'size-[calc(1.25rem+var(--user-text-boost)*0.5)]';
    $insCfg = ['rows' => $insRows, 'thumbs' => $insThumbs, 'colours' => app(\App\Modules\Admin\Support\Builder\PageThumbnails::class)->colours(),
        'say' => ['full' => __('entries.pb.err_full', ['max' => \App\Modules\Cms\Validation\ValidPageJson::MAX_BLOCKS]), 'failed' => __('entries.ins.failed'), 'going' => __('entries.tpl.going'),
            'none' => __('entries.ins.none'), 'hits' => __('entries.ins.hits')]];
@endphp
<div x-ignore wire:ignore.self data-bs-lazy="bsInsPick" x-data="bsInsPick(@js($insCfg))" x-on:bs-ins-pick.window="open($event.detail)" data-ins-picker>
    <x-bs-admin::modal state="ip" close="ip = false" size="xmid" :title="__('entries.ins.title')" :subtitle="__('entries.ins.sub')" :close-label="__('entries.ins.close')">
        <x-bs-admin::sr-live x-text="ip ? live() : ''" />
        <template x-if="error !== ''">
            <x-bs-admin::alert color="danger" role="none" icon="ri-error-warning" data-ins-error>
                <span class="block" x-text="error"></span>
            </x-bs-admin::alert>
        </template>
        @if ($sharedPicker ?? null)
            <button type="button" class="pb-lib pb-lib--ref shrink-0" x-on:click="shared()" data-ins-ref>
                <span class="pb-lib__ic bg-[color-mix(in_srgb,var(--color-primary-text)_12%,var(--color-surface))] text-primary-text" aria-hidden="true"><x-bs-admin::icon name="ri-stack" :class="$insIcon" /></span>
                <span class="pb-lib__tx"><span class="pb-lib__n text-primary-text">{{ __('entries.block.reusable_ref') }}</span><span class="pb-lib__d">{{ __('entries.ref.add_hint') }}</span></span>
            </button>
        @endif
        <div class="pick-chips" role="group" aria-label="{{ __('entries.ins.chips_label') }}">
            @foreach ($insChips as $insChip => $insChipName)
                <button type="button" class="pick-chip" x-on:click="q = ''; chip = @js((string) $insChip)" x-bind:aria-pressed="chip === @js((string) $insChip) ? 'true' : 'false'" data-ins-chip="{{ $insChip }}">{{ $insChipName }}</button>
            @endforeach
        </div>
        <x-bs-admin::search id="ins-pick-q" :label="__('entries.ins.search_label')" :placeholder="__('entries.ins.search_ph')" x-model="q" />
        <p class="m-0 text-small text-text-muted" x-show="q.trim() !== '' && v.n === 0" style="display: none" x-text="none()" data-ins-none></p>
        <div class="pick-grid" wire:ignore x-effect="place($el, v.sections)" x-bind:aria-busy="busy !== null ? 'true' : 'false'">
            <h3 class="pick-grid__h" data-head="hot">{{ __('entries.ins.hot') }}</h3>
            <h3 class="pick-grid__h" data-head="results">{{ __('entries.ins.results') }}</h3>
            @foreach ($insNames as $insGroup => $insName)
                <h3 class="pick-grid__h" data-head="{{ $insGroup }}">{{ $insName }}</h3>
            @endforeach
            <h3 class="pick-grid__h" data-head="blank">{{ __('entries.ins.empty') }}</h3>
            @foreach ($insCards as $insItem)
                <button type="button" class="pick-card" x-on:click="preset(@js($insItem['key']))" x-bind:aria-busy="busy === @js($insItem['key']) ? 'true' : 'false'"
                        x-bind:class="busy !== null && busy !== @js($insItem['key']) ? 'opacity-60' : ''" data-key="{{ $insItem['key'] }}" data-ins-preset="{{ $insItem['key'] }}">
                    <span class="pick-card__th" x-bind:style="pic(@js($insItem['key']))" aria-hidden="true"></span>
                    <span class="pick-card__tx"><span class="pick-card__n">{{ $insItem['label'] }}</span><span>{{ $insItem['desc'] }}@if ($insItem['note'] !== null) · ⚠ {{ __('entries.tpl.note_badge') }}@endif</span></span>
                </button>
            @endforeach
            @foreach ($insBlank as $insType => $insKind)
                <button type="button" class="pick-card pick-card--blank" x-on:click="empty(@js($insType))" x-bind:aria-busy="busy === @js($insType) ? 'true' : 'false'"
                        x-bind:class="busy !== null && busy !== @js($insType) ? 'opacity-60' : ''" data-key="type:{{ $insType }}" data-ins-type="{{ $insType }}">
                    <span class="pick-card__ic" aria-hidden="true"><x-bs-admin::icon :name="$insKind['icon']" :class="$insIcon" /></span>
                    <span class="pick-card__tx"><span class="pick-card__n">{{ $insKind['label'] }}</span><span>{{ $insKind['hint'] }}</span></span>
                </button>
            @endforeach
        </div>
    </x-bs-admin::modal>
</div>
