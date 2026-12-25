{{-- The formatting bar of a block's simple text (board 27 .pb3-pe-tb), in the panel (text-area) and on its
     card in «Soạn thảo» (builder/prose): Đậm · Nghiêng · Danh sách chấm · Danh sách số · Liên kết, one row
     that never wraps. The buttons are commands of proseAreas (admin-rich-editor.js); aria-pressed is the
     engine's (it follows the caret), so a redraw leaves it as it is.
     Takes $barLabel (what a screen reader calls the bar), $barLarge (the block's place for «Mở khung lớn», or null). --}}
@php
    $barGlyph = 'size-[calc(1rem+var(--user-text-boost)*0.5)]';
    $barTools = [
        ['bold', __('entries.pb.pv_bold'), ' (Ctrl+B)', 'ri-bold'], ['italic', __('entries.pb.pv_italic'), ' (Ctrl+I)', 'ri-italic'],
        ['ul', __('entries.pb.tx_ul'), '', 'ri-list-unordered'], ['ol', __('entries.pb.pv_ol'), '', 'ri-list-ordered-2'],
        ['link', __('entries.prop.url'), ' (Ctrl+K)', 'ri-link'],
    ];
@endphp
<div class="tx__bar" role="group" aria-label="{{ $barLabel }}">
    @foreach ($barTools as [$barCmd, $barSay, $barKeys, $barIcon])
        <button type="button" class="tx__b" wire:ignore.self aria-pressed="false" data-pv-cmd="{{ $barCmd }}" title="{{ $barSay.$barKeys }}" aria-label="{{ $barSay }}">
            <x-bs-admin::icon :name="$barIcon" :class="$barGlyph" />
        </button>
    @endforeach
    @if ($barLarge !== null)
        <button type="button" class="tx__b tx__b--words" x-on:click="openProse({{ \Illuminate\Support\Js::from($barLarge) }}, $el)" data-pv-open="{{ $barLarge }}" title="{{ __('entries.pb.tx_large_tip') }}">
            <span class="tx__ic"><x-bs-admin::icon name="ri-fullscreen" :class="$barGlyph" /></span><span class="tx__say">{{ __('entries.pb.tx_large') }}</span>
        </button>
    @endif
</div>
