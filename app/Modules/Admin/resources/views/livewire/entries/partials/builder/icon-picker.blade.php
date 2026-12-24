{{-- The one icon dialog of a screen with block forms (board 27): a search in plain words (accents
     ignored), the grid of the list's icons by name, and «Không dùng biểu tượng». Opened by an item's
     icon button (builder/icon-field, `bs-icon-pick`); the choice goes to setBlockIcon. --}}
@php
    $ipSets = [];
    foreach ([\App\Modules\Theme\Components\BlockIcons::FEATURES, \App\Modules\Theme\Components\BlockIcons::LINKS] as $ipSet) {
        foreach (\App\Modules\Theme\Components\BlockIcons::glyphs($ipSet) as $ipKey) {
            $ipSets[$ipSet][$ipKey] = ['name' => (string) __('entries.icon_name.'.$ipKey), 'words' => __('entries.icon_name.'.$ipKey).' '.__('entries.icon_words.'.$ipKey)];
        }
    }
@endphp
<div x-data="{
        pick: null,
        q: '',
        words: {{ \Illuminate\Support\Js::from(array_map(static fn (array $items): array => array_values(array_column($items, 'words')), $ipSets)) }},
        fold(text) { return String(text).normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/gi, 'd').toLowerCase(); },
        hit(words) { return this.fold(this.q).split(/\s+/).every((part) => this.fold(words).includes(part)); },
        names: {{ \Illuminate\Support\Js::from(array_map(static fn (array $items): array => array_map(static fn (array $item): string => $item['name'], $items), $ipSets)) }},
        now() { return this.pick ? this.names[this.pick.set]?.[this.pick.current] ?? '' : ''; },
        none() { return !! this.pick && ! this.words[this.pick.set].some((words) => this.hit(words)); },
        choose(icon) { const at = this.pick; this.pick = null; if (at) { this.$wire.setBlockIcon(at.i, at.prop, at.j, icon); } },
    }" x-on:bs-icon-pick.window="q = ''; pick = $event.detail; setTimeout(() => $root.querySelector('[data-icon-search]').focus(), 60)" data-icon-picker>
    <x-bs-admin::modal state="pick" close="pick = null" size="md" :title="__('entries.icon_choose')" :close-label="__('entries.icon_close')">
        {{-- outside the per-set templates: it is there when the dialog takes its focus target --}}
        <x-bs-admin::search :label="__('entries.icon_search_label')" :placeholder="__('entries.icon_search')" x-model="q" autofocus data-icon-search />
        <x-bs-admin::sr-live x-text="none() ? {{ \Illuminate\Support\Js::from(__('entries.icon_no_match')) }} : ''" />
        @foreach ($ipSets as $ipSet => $ipItems)
            <template x-if="pick && pick.set === @js($ipSet)">
                <div class="flex min-w-0 flex-col gap-3">
                    <button type="button" class="min-h-control self-end rounded border border-border-input bg-surface px-3 text-body font-medium text-text hover:bg-surface-muted any-pointer-coarse:min-h-hit"
                            x-on:click="choose(@js(\App\Modules\Theme\Components\BlockIcons::none($ipSet)))" x-bind:aria-pressed="pick && pick.current === @js(\App\Modules\Theme\Components\BlockIcons::none($ipSet)) ? 'true' : 'false'">{{ __('entries.icon_none') }}</button>
                    <div class="grid grid-cols-[repeat(auto-fill,minmax(var(--spacing-hit),1fr))] gap-1.5" role="group" aria-label="{{ __('entries.icon_choose') }}">
                        @foreach ($ipItems as $ipKey => $ipItem)
                            <button type="button" class="inline-flex aspect-square min-h-control min-w-control items-center justify-center rounded-md border border-border bg-surface text-text hover:bg-surface-muted aria-pressed:border-primary-text aria-pressed:text-primary-text any-pointer-coarse:min-h-hit any-pointer-coarse:min-w-hit [&>svg]:size-6"
                                    title="{{ $ipItem['name'] }}" aria-label="{{ $ipItem['name'] }}" data-icon="{{ $ipKey }}" data-words="{{ $ipItem['words'] }}"
                                    x-show="hit($el.dataset.words)" x-bind:aria-pressed="pick && pick.current === @js($ipKey) ? 'true' : 'false'" x-on:click="choose(@js($ipKey))">
                                @include($ipSet === \App\Modules\Theme\Components\BlockIcons::LINKS ? 'theme::partials.sf-icon' : 'theme::partials.icon', ['name' => $ipKey, 'size' => 24])
                            </button>
                        @endforeach
                    </div>
                    {{-- the name of the icon in use, on touch as well, where no title shows --}}
                    <p class="m-0 text-caption text-text" x-show="now()" data-icon-now>{{ __('entries.icon_now') }} <b x-text="now()"></b></p>
                    <p class="m-0 p-4 text-center text-caption text-text-muted" x-show="none()">{{ __('entries.icon_no_match') }}</p>
                </div>
            </template>
        @endforeach
    </x-bs-admin::modal>
</div>
