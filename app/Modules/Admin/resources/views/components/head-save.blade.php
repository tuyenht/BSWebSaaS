@props([
    // Alpine expressions of the screen's own state: whether something is unsaved, whether a save is running,
    // and what «Lưu thay đổi» and «Bỏ thay đổi» call
    'dirty' => 'false',
    'busy' => 'false',
    'save' => 'save()',
    'reset' => 'reset()',
    // why saving is not possible now (an Alpine expression giving a string, or '' when it is)
    'why' => "''",
    // what «Lưu thay đổi» reads while the save runs (plain text; null keeps the label)
    'saving' => null,
    // «Lưu thay đổi»'s tooltip while saving is possible (an Alpine expression giving a string; null = none)
    // and «Bỏ thay đổi»'s (plain text)
    'tip' => null,
    'resetTip' => null,
    // how many fields are in error (an Alpine expression giving a number) and what «Xem lỗi đầu tiên» calls:
    // «N lỗi · Xem lỗi đầu tiên» shows while it is above 0, as the shell's cluster draws it
    'invalid' => '0',
    'firstError' => '',
])
@php
    // The unsaved cluster of an editing screen's head (design shell-header.js saveHtml, board «Khung quản trị»):
    // «Chưa lưu» while something is unsaved, «N lỗi · Xem lỗi đầu tiên» while a field is in error, the screen's
    // own secondary button (the slot, e.g. «Xem trên website»), «Bỏ thay đổi» and «Lưu thay đổi», both off until
    // there is a change. Below 600 only the secondary button stays in the head: saving moves to the screen's
    // bar at the bottom.
    $glyph = 'size-[min(1.5rem,calc(0.9375rem+var(--user-text-boost)))] shrink-0';
@endphp
<div {{ $attributes->merge(['class' => 'flex min-w-0 flex-[0_1_auto] flex-wrap items-center gap-2.5 max-[599.98px]:[&>:not([data-head-save-keep])]:hidden']) }} data-head-save>
    <span class="inline-flex items-center gap-1.5 whitespace-nowrap text-caption text-warning-text" x-show="{{ $dirty }}" x-cloak role="status">
        <x-bs-admin::icon name="ri-error-warning" :class="$glyph" />{{ __('admin.head.unsaved') }}
    </span>
    @if ($firstError !== '')
        <span class="inline-flex items-center gap-1.5 whitespace-nowrap text-caption font-semibold text-danger-text" x-show="({{ $invalid }}) > 0" x-cloak role="status" data-head-errs>
            <x-bs-admin::icon name="ri-close-circle" :class="$glyph" /><span x-text="{{ \Illuminate\Support\Js::from(__('admin.savebar.errs', ['count' => '__N__'])) }}.replace('__N__', ({{ $invalid }}).toLocaleString(document.documentElement.lang || undefined))"></span>
        </span>
        <button type="button" x-show="({{ $invalid }}) > 0" x-cloak x-on:click="{{ $firstError }}" data-guide="first-error"
                class="inline-flex min-h-9 items-center whitespace-nowrap rounded px-1.5 text-caption font-semibold text-primary-text underline underline-offset-2 any-pointer-coarse:min-h-hit">{{ __('admin.savebar.first_error') }}</button>
    @endif
    @if ($slot->isNotEmpty())
        <span data-head-save-keep class="contents">{{ $slot }}</span>
    @endif
    {{-- PHP-valued attributes: a component escapes its attributes once more, so {{ }} inside one would turn && into &amp;amp; --}}
    <x-bs-admin::button variant="outline" color="secondary" data-guide="reset" disabled :x-on:click="$reset" :x-bind:disabled="'!('.$dirty.') || ('.$busy.')'" :title="$resetTip">
        {{ __('admin.head.discard') }}
    </x-bs-admin::button>
    <x-bs-admin::button data-guide="save" disabled :x-on:click="$save" :x-bind:disabled="'!('.$dirty.') || ('.$busy.') || ('.$why.') !== \'\''" :x-bind:title="'('.$why.') || '.($tip ?? 'null')">
        <x-bs-admin::icon name="ri-save-3" class="size-4" /><span @if ($saving !== null) x-text="({{ $busy }}) ? {{ \Illuminate\Support\Js::from($saving) }} : {{ \Illuminate\Support\Js::from(__('admin.head.save')) }}" @endif>{{ __('admin.head.save') }}</span>
    </x-bs-admin::button>
</div>
