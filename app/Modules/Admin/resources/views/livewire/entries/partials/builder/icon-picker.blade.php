{{-- The one icon dialog of a screen with block forms (board 27): a search in plain words (accents
     ignored), the grid of the list's icons by name, and «Không dùng biểu tượng». Opened by an item's
     icon button (builder/icon-field, `bs-icon-pick`); the choice goes to setBlockIcon. --}}
<div x-data="{
        ip: null,
        q: '',
        fold(text) { return String(text).normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/gi, 'd').toLowerCase(); },
        hit(words) { return this.fold(this.q).split(/\s+/).every((part) => this.fold(words).includes(part)); },
        choose(icon) { const at = this.ip; this.ip = null; if (at) { this.$wire.setBlockIcon(at.i, at.prop, at.j, icon); } },
    }" x-on:bs-icon-pick.window="q = ''; ip = $event.detail" data-icon-picker>
    <x-bs-admin::modal state="ip" close="ip = null" size="md" :title="__('entries.icon_choose')" :close-label="__('entries.icon_close')">
        @foreach ([\App\Modules\Theme\Components\BlockIcons::FEATURES, \App\Modules\Theme\Components\BlockIcons::LINKS] as $ipSet)
            @php
                $ipItems = [];
                foreach (\App\Modules\Theme\Components\BlockIcons::glyphs($ipSet) as $ipKey) {
                    $ipItems[$ipKey] = ['name' => (string) __('entries.icon_name.'.$ipKey), 'words' => __('entries.icon_name.'.$ipKey).' '.__('entries.icon_words.'.$ipKey)];
                }
            @endphp
            <template x-if="ip && ip.set === @js($ipSet)">
                <div class="flex min-w-0 flex-col gap-3">
                    <input type="search" x-model="q" autofocus autocomplete="off" aria-label="{{ __('entries.icon_search_label') }}" placeholder="{{ __('entries.icon_search') }}"
                           class="field block w-full rounded border border-border-input bg-surface px-3 text-body text-text focus:border-primary-text">
                    <button type="button" class="min-h-11 self-end rounded border border-border-input bg-surface px-3 text-body font-medium text-text hover:bg-surface-muted"
                            x-on:click="choose(@js(\App\Modules\Theme\Components\BlockIcons::none($ipSet)))" x-bind:aria-pressed="ip && ip.current === @js(\App\Modules\Theme\Components\BlockIcons::none($ipSet)) ? 'true' : 'false'">{{ __('entries.icon_none') }}</button>
                    <div class="grid grid-cols-[repeat(auto-fill,minmax(2.75rem,1fr))] gap-1.5" role="group" aria-label="{{ __('entries.icon_choose') }}">
                        @foreach ($ipItems as $ipKey => $ipItem)
                            <button type="button" class="inline-flex aspect-square min-h-11 min-w-11 items-center justify-center rounded-md border border-border bg-surface text-text hover:bg-surface-muted aria-pressed:border-primary-text aria-pressed:text-primary-text [&>svg]:size-6"
                                    title="{{ $ipItem['name'] }}" aria-label="{{ $ipItem['name'] }}" data-icon="{{ $ipKey }}" data-words="{{ $ipItem['words'] }}"
                                    x-show="hit($el.dataset.words)" x-bind:aria-pressed="ip && ip.current === @js($ipKey) ? 'true' : 'false'" x-on:click="choose(@js($ipKey))">
                                @include($ipSet === \App\Modules\Theme\Components\BlockIcons::LINKS ? 'theme::partials.sf-icon' : 'theme::partials.icon', ['name' => $ipKey, 'size' => 24])
                            </button>
                        @endforeach
                    </div>
                    <p class="m-0 p-4 text-center text-caption text-text-muted" role="status" x-show="! @js(array_values(array_column($ipItems, 'words'))).some((words) => hit(words))">{{ __('entries.icon_no_match') }}</p>
                </div>
            </template>
        @endforeach
    </x-bs-admin::modal>
</div>
