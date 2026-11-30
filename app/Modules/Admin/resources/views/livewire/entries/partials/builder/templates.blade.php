{{-- «Mẫu trang dựng sẵn» of «Trình dựng» (board 27), opened by the card at the head of «Thêm Khối»
     (bs-tpl-pick): every template of the platform's library (PageTemplateLibrary), by group, two to a
     row, each with its glyph, name and what it holds, and a badge when it carries a note to read before
     publishing. The search ignores Vietnamese marks and ranks the templates as the library's own search
     does — the whole search in the name, then every word starting a word of the name, then each word in
     the name — the groups by their best template (CSS order; every card is drawn once, here). Alpine part bsTplPick
     (admin-builder.js, loaded lazily). A card
     inserts its template at the end of this language's layout (AppliesPageTemplates::applyPageTemplate);
     the dialog closes and the builder redraws. When nothing was inserted the dialog stays open and says
     why in plain words. Drawn while the builder is open; takes $builder (its block count) and the
     editor's $locale / $localeLabel. --}}
@php
    $tplGroups = [];
    $tplRows = [];
    foreach (app(\App\Modules\Admin\Support\Builder\PageTemplateLibrary::class)->templates() as $tplItem) {
        $tplGroup = array_search($tplItem['group'], array_column($tplGroups, 'label'), true);
        if ($tplGroup === false) {
            $tplGroup = count($tplGroups);
            $tplGroups[] = ['label' => $tplItem['group'], 'items' => []];
        }
        $tplGroups[$tplGroup]['items'][] = $tplItem;
        $tplRows[$tplItem['key']] = [
            \App\Modules\Admin\Support\Builder\PageTemplateLibrary::fold($tplItem['label']),
            \App\Modules\Admin\Support\Builder\PageTemplateLibrary::fold($tplItem['label'].' '.$tplItem['desc'].' '.$tplItem['group']),
            $tplGroup,
        ];
    }
    $tplSub = trim(($locale !== \App\Modules\Admin\Support\Builder\PageTemplateLibrary::LOCALE ? __('entries.tpl.sub_lang', ['lang' => $localeLabel]).' ' : '')
        .__($builder['count'] > 0 ? 'entries.tpl.sub_append' : 'entries.tpl.sub_empty'));
@endphp
@php
    $tplCfg = ['rows' => $tplRows, 'say' => ['none' => __('entries.tpl.none'), 'hits' => __('entries.tpl.hits'), 'going' => __('entries.tpl.going'), 'failed' => __('entries.tpl.err_title')]];
@endphp
<div x-ignore wire:ignore.self data-bs-lazy="bsTplPick" x-data="bsTplPick(@js($tplCfg))" x-on:bs-tpl-pick.window="open()" data-tpl-picker>
    <x-bs-admin::modal state="tp" close="tp = false" size="wider" :title="__('entries.tpl.title')" :subtitle="$tplSub" :close-label="__('entries.tpl.close')">
        <div class="sticky -top-4 z-1 -mt-4 bg-surface pt-4 pb-1">
            <x-bs-admin::search id="tpl-pick-q" :label="__('entries.tpl.search_label')" :placeholder="__('entries.tpl.search_ph')" x-model="q" autofocus />
        </div>
        <x-bs-admin::sr-live x-text="tp ? live() : ''" />
        <template x-if="error !== ''">
            <x-bs-admin::alert color="danger" role="none" icon="ri-error-warning" data-tpl-error>
                <b class="block">{{ __('entries.tpl.err_title') }}</b>
                <span class="block text-small" x-text="error"></span>
            </x-bs-admin::alert>
        </template>
        <p class="m-0 text-small text-text-muted" x-show="v.n === 0" style="display: none" x-text="none()" data-tpl-none></p>
        <div class="flex flex-col gap-2" x-bind:aria-busy="busy !== null ? 'true' : 'false'">
            @foreach ($tplGroups as $gi => $tplGroup)
                <section class="flex flex-col gap-2" x-show="{{ $gi }} in v.gorder" x-bind:style="'order:' + v.gorder[{{ $gi }}]" aria-labelledby="tpl-g-{{ $gi }}">
                    <h3 class="tpl-pick__gh" id="tpl-g-{{ $gi }}">{{ $tplGroup['label'] }}</h3>
                    <div class="tpl-pick__grid">
                        @foreach ($tplGroup['items'] as $tplItem)
                            <button type="button" class="tpl-pick__card" x-show="shown(@js($tplItem['key']))" x-bind:style="'order:' + v.order[@js($tplItem['key'])]"
                                    x-on:click="apply(@js($tplItem['key']))" x-bind:aria-busy="busy === @js($tplItem['key']) ? 'true' : 'false'"
                                    x-bind:class="busy !== null && busy !== @js($tplItem['key']) ? 'opacity-60' : ''" data-tpl="{{ $tplItem['key'] }}">
                                <span class="tpl-pick__ic" aria-hidden="true"><x-bs-admin::icon :name="\Illuminate\Support\Str::beforeLast($tplItem['icon'], '-line')" class="size-[calc(1.25rem+var(--user-text-boost)*0.5)]" /></span>
                                <span class="tpl-pick__tx">
                                    <span class="tpl-pick__n">{{ $tplItem['label'] }}</span>
                                    <span class="tpl-pick__d">{{ $tplItem['desc'] }}</span>
                                    @if ($tplItem['note'] !== null)
                                        <span class="tpl-pick__note"><x-bs-admin::icon name="ri-error-warning" class="size-3.5 shrink-0" />{{ __('entries.tpl.note_badge') }}</span>
                                    @endif
                                    <span class="tpl-pick__go" x-show="busy === @js($tplItem['key'])" style="display: none">{{ __('entries.tpl.going') }}</span>
                                </span>
                            </button>
                        @endforeach
                    </div>
                </section>
            @endforeach
        </div>
        <x-slot:footer>
            <x-bs-admin::button variant="outline" color="secondary" x-on:click="tp = false">{{ __('admin.cancel') }}</x-bs-admin::button>
        </x-slot:footer>
    </x-bs-admin::modal>
</div>
