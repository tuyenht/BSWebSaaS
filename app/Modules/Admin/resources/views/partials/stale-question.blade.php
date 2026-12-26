{{-- Somebody else saved since this form was loaded (askBeforeOverwrite of the post and the product editor;
     design 07, the stale question). «Xem khác biệt» shows each value that differs; «Lấy bản mới» takes the
     saved version; «Giữ bản của tôi» saves over it. Below 600px it is a sheet from the bottom. Escape or the
     backdrop hide it at once (`shut`) without saving and focus goes back; the server then drops it without
     drawing the page again (it leaves with the next redraw). `asked` gives the same question asked again a new
     key, so it shows instead of the hidden one.
     $item: entry | product. $keptKey: where this form's text is kept on this device before «Lấy bản mới» (the
     «Khôi phục» band), null in an editor that keeps none and offers «Hoàn tác» instead. --}}
@php
    $glyph = 'size-[1.15em] shrink-0';
    $take = $keptKey !== null ? 'if (keep()) { $wire.takeNewer(); }' : '$wire.takeNewer()';
@endphp
<div wire:key="{{ $item }}-stale-{{ $asked }}-{{ md5(json_encode($stale['print'])) }}" data-{{ $item }}-stale
     x-data="{
        diff: false,
        keepFailed: false,
        shut: false,
        opener: null,
        left: false,
        init() { this.opener = window.bsOpener?.(this.$root) ?? document.activeElement; },
        // once: on the close (the question is only hidden then) or when it leaves the page
        back() { if (this.left) { return; } this.left = true; const o = this.opener; window.bsFocusBack?.(this.$root, () => o); },
        destroy() { this.back(); },
@if ($keptKey !== null)
        // True when the text is on this device now; false (a full or blocked store) keeps the
        // question open, because taking the new version would lose it.
        keep() {
            const k = window.bsKept;
            const rec = k ? k.write(@js($keptKey), k.valuesOf($wire)) : null;
            this.keepFailed = !rec;
            if (rec) { window.dispatchEvent(new CustomEvent('bs-entry-kept', { detail: { key: @js($keptKey), rec: rec } })); }

            return !!rec;
        },
@endif
     }">
    <x-bs-admin::modal state="! shut" close="shut = true; back(); $wire.closeStale()" size="narrow" compact alert :close-label="__('admin.dismiss')">
        <x-slot:heading>
            <span class="flex items-center gap-2.5">
                <span class="inline-flex size-9 shrink-0 items-center justify-center rounded-full bg-[color-mix(in_srgb,var(--color-warning-text)_12%,var(--color-surface))] text-warning-text" aria-hidden="true">
                    <x-bs-admin::icon name="ri-user-shared" class="size-[min(1.5rem,calc(1.125rem+var(--user-text-boost)))]" />
                </span>
                <span>{{ $stale['title'] }}</span>
            </span>
        </x-slot:heading>
        <div class="flex items-start gap-2">
            <x-bs-admin::icon name="ri-information" class="mt-[3px] size-[1.15em] shrink-0 text-text-muted" />
            <span>{{ $stale['line'] }}</span>
        </div>
@if ($keptKey !== null)
        <x-bs-admin::alert color="danger" icon="ri-error-warning" x-show="keepFailed" x-cloak>{{ __('entries.ed.stale_keep_failed') }}</x-bs-admin::alert>
@endif
        @foreach ($stale['rows'] as $row)
            <div x-show="diff" x-cloak class="flex flex-col gap-[3px] rounded-sm border border-[color-mix(in_srgb,var(--color-warning-text)_40%,var(--color-surface))] bg-[color-mix(in_srgb,var(--color-warning-text)_8%,var(--color-surface))] px-2.5 py-2">
                <span class="text-[calc(0.78125rem+var(--user-text-boost))] font-semibold text-text-muted">{{ $row['label'] }}</span>
                <span class="text-text-strong">{{ __('entries.ed.stale_mine', ['value' => $row['mine']]) }}</span>
                <span class="text-[calc(0.78125rem+var(--user-text-boost))] text-text-muted">{{ __('entries.ed.stale_theirs', ['value' => $row['theirs']]) }}</span>
            </div>
        @endforeach
        <x-slot:footer>
            <x-bs-admin::button variant="outline" color="secondary" size="sm" x-on:click="diff = !diff" x-bind:aria-expanded="diff ? 'true' : 'false'">
                <x-bs-admin::icon name="ri-git-commit" :class="$glyph" />
                <span x-text="diff ? @js(__('entries.ed.stale_diff_hide')) : @js(__('entries.ed.stale_diff_show'))">{{ __('entries.ed.stale_diff_show') }}</span>
            </x-bs-admin::button>
            <x-bs-admin::button variant="outline" color="secondary" size="sm" x-on:click="{{ $take }}" wire:loading.attr="disabled" wire:target="takeNewer,keepMine">
                <x-bs-admin::icon name="ri-download-2" :class="$glyph" /> {{ __('entries.ed.stale_take') }}
            </x-bs-admin::button>
            <x-bs-admin::button color="primary" size="sm" wire:click="keepMine" wire:loading.attr="disabled" wire:target="takeNewer,keepMine">
                <x-bs-admin::icon name="ri-save-3" :class="$glyph" /> {{ __('entries.ed.stale_keep') }}
            </x-bs-admin::button>
        </x-slot:footer>
    </x-bs-admin::modal>
</div>
