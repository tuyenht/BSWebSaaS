{{-- The one icon dialog of a screen with block forms (board 27): a search in plain words (accents
     ignored), the grid of the list's icons by name, and «Không dùng biểu tượng». Opened by an item's
     icon button (builder/icon-field, `bs-icon-pick`); the choice goes to setBlockIcon. With `ipButtons`
     (the page builder) the bar over a button's words opens a second one (admin-builder-type.js), so each has
     its own title and ✕: «Vị trí» and «Bỏ biểu tượng» over the search, a place written at once with the
     dialog left open; the choice goes to setButtonIcon, and `bs-icon-shut` says the dialog closed. --}}
@php
    $ipButtons = $ipButtons ?? false;
    $ipSets = [];
    $ipOffered = [\App\Modules\Theme\Components\BlockIcons::FEATURES, \App\Modules\Theme\Components\BlockIcons::LINKS];
    if ($ipButtons) {
        $ipOffered[] = \App\Modules\Theme\Components\BlockIcons::BUTTONS;
    }
    foreach ($ipOffered as $ipSet) {
        foreach (\App\Modules\Theme\Components\BlockIcons::glyphs($ipSet) as $ipKey) {
            // a glyph of the menus' picker is named as that picker names it
            $ipOwn = trans()->has('entries.icon_name.'.$ipKey);
            $ipName = (string) __($ipOwn ? 'entries.icon_name.'.$ipKey : 'menus.icon_'.$ipKey);
            $ipSets[$ipSet][$ipKey] = ['name' => $ipName, 'words' => $ipName.' '.__($ipOwn ? 'entries.icon_words.'.$ipKey : 'menus.icon_kw_'.$ipKey)];
        }
    }
    $ipDialogs = ['list' => ['open' => 'pick && ! pick.button', 'title' => 'entries.icon_choose', 'close' => 'entries.icon_close']];
    if ($ipButtons) {
        $ipDialogs['button'] = ['open' => 'pick && pick.button', 'title' => 'entries.icon_button_title', 'close' => 'entries.icon_button_close'];
    }
@endphp
<div x-data="{
        pick: null,
        done: false, // an icon was chosen, the dialog not just closed ($watch hands over an earlier copy of `pick`)
        q: '',
        words: {{ \Illuminate\Support\Js::from(array_map(static fn (array $items): array => array_values(array_column($items, 'words')), $ipSets)) }},
        fold(text) { return String(text).normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/gi, 'd').toLowerCase(); },
        hit(words) { return this.fold(this.q).split(/\s+/).every((part) => this.fold(words).includes(part)); },
        names: {{ \Illuminate\Support\Js::from(array_map(static fn (array $items): array => array_map(static fn (array $item): string => $item['name'], $items), $ipSets)) }},
        now() { return this.pick ? this.names[this.pick.set]?.[this.pick.current] ?? '' : ''; },
        none() { return !! this.pick && ! this.words[this.pick.set].some((words) => this.hit(words)); },
        choose(icon) { const at = this.pick; if (at) { this.done = true; } this.pick = null; if (at?.button) { this.$wire.setButtonIcon(at.button, 'icon', icon); } else if (at) { this.$wire.setBlockIcon(at.i, at.prop, at.j, icon); } },
        place(pos) { if (this.pick?.button && this.pick.pos !== pos) { this.pick.pos = pos; this.$wire.setButtonIcon(this.pick.button, 'pos', pos); } },
    }" x-init="$watch('pick', (now, was) => { if (! now && (was?.button || was?.page)) { window.dispatchEvent(new CustomEvent('bs-icon-shut', { detail: { i: was.i, path: was.path, done } })); } })" x-on:bs-icon-pick.window="q = ''; done = false; pick = $event.detail; setTimeout(() => $root.querySelector(pick?.button ? '[data-icon-dialog=button] [data-icon-search]' : '[data-icon-search]').focus(), 60)" data-icon-picker>
    @foreach ($ipDialogs as $ipKind => $ipDialog)
    <x-bs-admin::modal :state="$ipDialog['open']" close="pick = null" size="md" :close-label="__($ipDialog['close'])" :data-icon-dialog="$ipKind">
        {{-- as tall as the ✕ beside it, so the two stand on one line --}}
        <x-slot:heading><span class="flex min-h-control items-center">{{ __($ipDialog['title']) }}</span></x-slot:heading>
        @if ($ipKind === 'button')
            <template x-if="pick && pick.button">
                <div class="flex min-w-0 flex-wrap items-center gap-2" data-icon-place>
                    <span class="text-caption font-semibold text-text">{{ __('entries.icon_place') }}</span>
                    @foreach (\App\Modules\Theme\Components\BlockIcons::POSITIONS as $ipPos)
                        <button type="button" class="min-h-control rounded border border-border-input bg-surface px-3 text-body font-semibold text-text hover:bg-surface-muted aria-pressed:border-primary-text aria-pressed:bg-primary-soft aria-pressed:text-primary-text any-pointer-coarse:min-h-hit"
                                data-icon-pos="{{ $ipPos }}" x-bind:aria-pressed="pick && pick.pos === @js($ipPos) ? 'true' : 'false'" x-on:click="place(@js($ipPos))">{{ __('entries.icon_'.$ipPos) }}</button>
                    @endforeach
                    <button type="button" class="ms-auto inline-flex min-h-control items-center gap-1.5 rounded border border-border-input bg-surface px-3 text-body font-medium text-text hover:bg-surface-muted any-pointer-coarse:min-h-hit"
                            data-icon-remove x-on:click="choose('')"><x-bs-admin::icon name="ri-forbid" class="size-4" />{{ __('entries.icon_remove') }}</button>
                </div>
            </template>
        @endif
        {{-- outside the per-set templates: it is there when the dialog takes its focus target --}}
        <x-bs-admin::search :label="__('entries.icon_search_label')" :placeholder="__('entries.icon_search')" x-model="q" autofocus data-icon-search />
        <x-bs-admin::sr-live x-text="none() ? {{ \Illuminate\Support\Js::from(__('entries.icon_no_match')) }} : ''" />
        @foreach (array_filter($ipSets, static fn (string $ipSet): bool => ($ipSet === \App\Modules\Theme\Components\BlockIcons::BUTTONS) === ($ipKind === 'button'), ARRAY_FILTER_USE_KEY) as $ipSet => $ipItems)
            <template x-if="pick && pick.set === @js($ipSet)">
                <div class="flex min-w-0 flex-col gap-3">
                    @if ($ipSet !== \App\Modules\Theme\Components\BlockIcons::BUTTONS)
                        <button type="button" class="min-h-control self-end rounded border border-border-input bg-surface px-3 text-body font-medium text-text hover:bg-surface-muted any-pointer-coarse:min-h-hit"
                                x-on:click="choose(@js(\App\Modules\Theme\Components\BlockIcons::none($ipSet)))" x-bind:aria-pressed="pick && pick.current === @js(\App\Modules\Theme\Components\BlockIcons::none($ipSet)) ? 'true' : 'false'">{{ __('entries.icon_none') }}</button>
                    @endif
                    <div class="grid grid-cols-[repeat(auto-fill,minmax(var(--spacing-hit),1fr))] gap-1.5" role="group" aria-label="{{ __($ipDialog['title']) }}">
                        @foreach ($ipItems as $ipKey => $ipItem)
                            <button type="button" class="inline-flex aspect-square min-h-control min-w-control items-center justify-center rounded-md border border-border bg-surface text-text hover:bg-surface-muted aria-pressed:border-primary-text aria-pressed:text-primary-text any-pointer-coarse:min-h-hit any-pointer-coarse:min-w-hit [&>svg]:size-6"
                                    title="{{ $ipItem['name'] }}" aria-label="{{ $ipItem['name'] }}" data-icon="{{ $ipKey }}" data-words="{{ $ipItem['words'] }}"
                                    x-show="hit($el.dataset.words)" x-bind:aria-pressed="pick && pick.current === @js($ipKey) ? 'true' : 'false'" x-on:click="choose(@js($ipKey))">
                                @include($ipSet === \App\Modules\Theme\Components\BlockIcons::FEATURES ? 'theme::partials.icon' : 'theme::partials.sf-icon', ['name' => $ipKey, 'size' => 24])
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
    @endforeach
</div>
