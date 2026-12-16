{{-- «Thuộc tính trang» › «Loại trang» (design 07 «Trình sửa trang»; pages only). What the page is, and so the
     layout it gets: a button that opens the kinds in the board's order, each with the name of its layout
     («Mẫu: …») and a tick on the one picked (Editor::kindChoices: «Trang chủ» only on the Home page). A pick
     goes to the server at once (updatedPageKind), which checks it and puts a refused one back with the reason
     under the field; the save writes it. Under the button, the layout the kind gives («Mẫu gán theo loại
     trang»), read only, and for a legal text how its table of contents is made. Arrows, Home and End walk the
     list, Enter picks, Esc closes; the focus comes back to the button. The kind is shared by every language: in
     another language the button is locked and says where to change it.
     Needs: $pageKinds, $pageKind, $sharedLock, $sharedWhy, $label, $error, $glyph. --}}
@php
    use App\Modules\Admin\Support\Entries\PageKindNames;
    use App\Modules\Cms\Enums\PageKind;
    use Illuminate\Support\Js;

    $lockMark = \Illuminate\Support\Facades\Blade::render('<x-bs-admin::icon name="ri-lock" class="size-4" />');
@endphp
<div x-data="{
        open: false, pick: null,
        locked: {{ Js::from($sharedLock) }},
        toggle() {
            if (this.locked) { this.$bsToast({{ Js::from(['text' => $sharedWhy, 'icon' => $lockMark, 'stay' => true, 'close' => __('admin.close')]) }}); return; }
            if (this.open) { this.close(true); return; }
            this.open = true;
            this.$nextTick(() => this.focusAt(this.items().findIndex((b) => b.getAttribute('aria-selected') === 'true')));
        },
        close(back) { this.open = false; if (back) this.$nextTick(() => this.$refs.btn.focus()); },
        items() { return this.$refs.list ? [...this.$refs.list.querySelectorAll('[role=option]')] : []; },
        focusAt(i) { const L = this.items(); if (! L.length) return; const t = L[Math.max(0, Math.min(i, L.length - 1))]; L.forEach((b) => b.setAttribute('tabindex', b === t ? '0' : '-1')); t.focus({ preventScroll: true }); },
        key(e) {
            const L = this.items(), at = L.indexOf(document.activeElement);
            if (e.key === 'ArrowDown') { e.preventDefault(); this.focusAt(at + 1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); this.focusAt(at - 1); }
            else if (e.key === 'Home') { e.preventDefault(); this.focusAt(0); }
            else if (e.key === 'End') { e.preventDefault(); this.focusAt(L.length - 1); }
            else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); this.close(true); }
            else if (e.key === 'Tab') { this.close(false); }
        },
        choose(value, name) {
            this.close(true);
            if (value === this.$wire.pageKind) return;
            this.pick = name;
            this.$wire.set('pageKind', value).finally(() => { this.pick = null; });
        },
     }" x-on:click.outside="open && close(false)" x-on:keydown.escape="if (open) { $event.stopPropagation(); close(true); }" data-kind-field>
    <div class="relative mb-0.5 flex items-center gap-1" x-data="{ q: false }" x-on:keydown.escape="q = false" x-on:click.outside="q = false">
        <span id="entry-kind-l" class="{{ $label }}">{{ __('entries.ed.kind_label') }}</span>
        <button type="button" class="entry-alt__q" x-on:click="q = ! q" x-bind:aria-expanded="q ? 'true' : 'false'" aria-expanded="false" aria-controls="entry-kind-q"
                title="{{ __('entries.ed.kind_help') }}" aria-label="{{ __('entries.ed.kind_q') }}">
            <x-bs-admin::icon name="ri-question" class="size-[min(24px,calc(1rem+var(--user-text-boost)))]" />
        </button>
        <p id="entry-kind-q" role="note" class="entry-alt__pop" x-show="q" x-cloak>{{ __('entries.ed.kind_help') }}</p>
    </div>
    <span id="entry-kind-h" class="mb-1.5 block text-caption text-text-muted">{{ __('entries.ed.kind_hint') }}</span>
    <div class="relative">
        <button type="button" x-ref="btn" data-kind-btn aria-haspopup="listbox" x-bind:aria-expanded="open ? 'true' : 'false'" aria-labelledby="entry-kind-l entry-kind-v"
                @if ($sharedLock) aria-disabled="true" @endif
                aria-describedby="entry-kind-h entry-kind-t @error('pageKind') entry-kind-e @enderror" @error('pageKind') aria-invalid="true" @enderror
                x-on:click="toggle()" x-on:keydown.arrow-down.prevent="open || toggle()"
                class="field flex w-full items-center gap-2 rounded-md border border-border-input bg-surface-muted px-3 text-start aria-expanded:bg-surface text-text transition-colors focus:border-primary-text aria-expanded:border-primary-text aria-invalid:border-danger-text aria-disabled:cursor-not-allowed aria-disabled:opacity-60">
            <x-bs-admin::icon name="ri-price-tag-3" :class="$glyph.' text-text-muted'" />
            <span id="entry-kind-v" class="min-w-0 flex-1 truncate">
                <span x-show="pick === null">{{ PageKindNames::labelOfValue($pageKind) }}</span><span x-show="pick !== null" x-cloak x-text="pick"></span>
            </span>
            <x-bs-admin::icon name="ri-arrow-down-s" :class="$glyph.' text-text-muted transition-transform'" x-bind:class="open && 'rotate-180'" />
        </button>
        <div wire:ignore x-ref="panel" x-show="open" x-cloak class="absolute inset-x-0 top-[calc(100%+6px)] z-30 rounded-md border border-border bg-surface py-1 shadow-card">
            <div x-ref="list" role="listbox" aria-labelledby="entry-kind-l" x-on:keydown="key($event)" class="max-h-[min(250px,55vh)] overflow-y-auto overscroll-contain">
                @foreach ($pageKinds as $kind)
                    <button type="button" role="option" data-kind="{{ $kind['value'] }}"
                            class="flex min-h-menu-row w-full items-center gap-2 border-0 bg-transparent px-3 py-2 any-pointer-coarse:min-h-menu-row-touch text-start text-body text-text hover:bg-surface-hover focus-visible:bg-surface-hover aria-selected:bg-primary-soft aria-selected:font-semibold aria-selected:text-primary-text"
                            x-bind:aria-selected="$wire.pageKind === {{ Js::from($kind['value']) }} ? 'true' : 'false'" x-bind:tabindex="$wire.pageKind === {{ Js::from($kind['value']) }} ? '0' : '-1'"
                            x-on:click="choose({{ Js::from($kind['value']) }}, {{ Js::from($kind['label']) }})">
                        <span class="flex min-w-0 flex-1 flex-col gap-px">
                            <span class="[overflow-wrap:anywhere]">{{ $kind['label'] }}</span>
                            <span class="text-small font-normal text-text-muted [overflow-wrap:anywhere]">{{ __('entries.meta_tpl', ['name' => $kind['tpl']]) }}</span>
                        </span>
                        <span x-show="$wire.pageKind === {{ Js::from($kind['value']) }}" class="inline-flex shrink-0 text-primary-text" aria-hidden="true"><x-bs-admin::icon name="ri-check" :class="$glyph" /></span>
                    </button>
                @endforeach
            </div>
        </div>
    </div>
    {{-- the layout the kind gives: read only, it follows the kind --}}
    <div id="entry-kind-t" class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1">
        <span class="inline-flex items-center gap-1.5 rounded-full bg-primary-soft px-2.5 py-0.5 text-small font-medium text-primary-text" data-kind-tpl>
            <x-bs-admin::icon name="ri-layout-2" class="size-[min(24px,calc(0.8125rem+var(--user-text-boost)))]" />{{ PageKindNames::templateOfValue($pageKind) }}
        </span>
        <span class="text-small text-text-muted">{{ __('entries.ed.kind_tpl_note') }}</span>
    </div>
    @if ($pageKind === PageKind::Legal->value)
        <p class="mt-2 mb-0 text-small leading-normal text-text-muted" data-kind-toc>{{ __('entries.ed.kind_toc') }}</p>
    @endif
    @error('pageKind') <p id="entry-kind-e" class="{{ $error }}">{{ $message }}</p> @enderror
</div>
