{{-- «Chọn khối để chèn» of «Trình dựng» (board 27:931-950), opened by «Chèn khối vào đây» or «Thêm khối
     vào cuối trang» on the page (bs-ins-pick, with the place): everything goes in at that place. «Khối dùng
     chung» (when the site may place them) opens the shared block picker for the same place; «Khối trống»
     lists every block this content may hold, as «Thêm Khối» does, to fill in; «Khối dựng sẵn» are the
     platform's ready-made blocks (PageTemplateLibrary::presets), already filled with sample text, by
     group. A choice closes the dialog and the builder chooses what went in (bs-ins-done); when nothing
     went in the dialog stays open and says why in plain words. Alpine part bsInsPick (admin-builder.js,
     loaded lazily). Drawn while the builder is open; takes $availableTypes, $kinds and $sharedPicker. --}}
@php
    $insGroups = [];
    $insLibrary = app(\App\Modules\Admin\Support\Builder\PageTemplateLibrary::class);
    // a block that lists product categories has nothing to show on a website without one
    $insWithout = app(\App\Modules\Admin\Support\Builder\CategoryPicker::class)->hasProductCategories() ? [] : $insLibrary->presetsReadingCategories();
    foreach ($insLibrary->presets() as $insItem) {
        if (in_array($insItem['key'], $insWithout, true)) {
            continue;
        }
        $insGroup = array_search($insItem['group'], array_column($insGroups, 'label'), true);
        if ($insGroup === false) {
            $insGroup = count($insGroups);
            $insGroups[] = ['label' => $insItem['group'], 'items' => []];
        }
        $insGroups[$insGroup]['items'][] = $insItem;
    }
    $insIcon = 'size-[calc(1.125rem+var(--user-text-boost)*0.5)]';
    $insCfg = ['say' => ['full' => __('entries.pb.err_full', ['max' => \App\Modules\Cms\Validation\ValidPageJson::MAX_BLOCKS]), 'failed' => __('entries.ins.failed'), 'going' => __('entries.tpl.going')]];
@endphp
<div x-ignore wire:ignore.self data-bs-lazy="bsInsPick" x-data="bsInsPick(@js($insCfg))" x-on:bs-ins-pick.window="open($event.detail)" data-ins-picker>
    <x-bs-admin::modal state="ip" close="ip = false" size="mid" :title="__('entries.ins.title')" :subtitle="__('entries.ins.sub')" :close-label="__('entries.ins.close')">
        <x-bs-admin::sr-live x-text="ip && busy !== null ? say.going : ''" />
        <template x-if="error !== ''">
            <x-bs-admin::alert color="danger" role="none" icon="ri-error-warning" data-ins-error>
                <span class="block" x-text="error"></span>
            </x-bs-admin::alert>
        </template>
        <div class="ins-pick__grid" x-bind:aria-busy="busy !== null ? 'true' : 'false'">
            @if ($sharedPicker ?? null)
                <button type="button" class="pb-lib pb-lib--box pb-lib--ref" x-on:click="shared()" data-ins-ref>
                    <span class="pb-lib__ic bg-[color-mix(in_srgb,var(--color-primary-text)_12%,var(--color-surface))] text-primary-text" aria-hidden="true"><x-bs-admin::icon name="ri-stack" :class="$insIcon" /></span>
                    <span class="pb-lib__tx"><span class="pb-lib__n text-primary-text">{{ __('entries.block.reusable_ref') }}</span><span class="pb-lib__d">{{ __('entries.ref.add_hint') }}</span></span>
                </button>
            @endif
            <h3 class="ins-pick__gh" id="ins-g-empty">{{ __('entries.ins.empty') }}</h3>
            @foreach ($availableTypes as $insType)
                @php $insKind = $kinds[$insType] ?? \App\Modules\Admin\Support\BlockKinds::of($insType); @endphp
                <button type="button" class="pb-lib pb-lib--box" x-on:click="empty(@js($insType))" x-bind:aria-busy="busy === @js($insType) ? 'true' : 'false'"
                        x-bind:class="busy !== null && busy !== @js($insType) ? 'opacity-60' : ''" data-ins-type="{{ $insType }}">
                    <span class="pb-lib__ic {{ $insKind['tint'] }}" aria-hidden="true"><x-bs-admin::icon :name="$insKind['icon']" :class="$insIcon" /></span>
                    <span class="pb-lib__tx"><span class="pb-lib__n">{{ $insKind['label'] }}</span><span class="pb-lib__d">{{ \App\Modules\Admin\Support\BlockKinds::hint($insType) }}</span></span>
                </button>
            @endforeach
            @if ($insGroups !== [])
                <h3 class="ins-pick__h">{{ __('entries.ins.ready') }}</h3>
                @foreach ($insGroups as $insGroup)
                    <h4 class="ins-pick__gh">{{ $insGroup['label'] }}</h4>
                    @foreach ($insGroup['items'] as $insItem)
                        <button type="button" class="pb-lib pb-lib--box" x-on:click="preset(@js($insItem['key']))" x-bind:aria-busy="busy === @js($insItem['key']) ? 'true' : 'false'"
                                x-bind:class="busy !== null && busy !== @js($insItem['key']) ? 'opacity-60' : ''" data-ins-preset="{{ $insItem['key'] }}">
                            <span class="pb-lib__ic ins-pick__ic" aria-hidden="true"><x-bs-admin::icon :name="\Illuminate\Support\Str::beforeLast($insItem['icon'], '-line')" :class="$insIcon" /></span>
                            <span class="pb-lib__tx"><span class="pb-lib__n">{{ $insItem['label'] }}</span><span class="pb-lib__d">{{ $insItem['desc'] }}@if ($insItem['note'] !== null) · ⚠ {{ __('entries.tpl.note_badge') }}@endif</span></span>
                        </button>
                    @endforeach
                @endforeach
            @endif
        </div>
    </x-bs-admin::modal>
</div>
