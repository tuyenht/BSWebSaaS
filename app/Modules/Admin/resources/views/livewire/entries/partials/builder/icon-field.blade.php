{{-- A list item's icon (board 27): the icon now chosen and its name, opening the screen's one icon
     dialog (builder/icon-picker). A saved value outside the set draws no glyph. Takes $i, $prop, $j,
     $item and $iconSet from block-form. --}}
@php
    $icValue = is_array($item) && is_string($item['icon'] ?? null) ? $item['icon'] : '';
    $icGlyph = in_array($icValue, \App\Modules\Theme\Components\BlockIcons::glyphs($iconSet), true) ? $icValue : null;
    $icNone = $icValue === \App\Modules\Theme\Components\BlockIcons::none($iconSet);
    $icName = $icGlyph !== null ? __('entries.icon_name.'.$icGlyph) : __($icNone ? 'entries.icon_none' : 'entries.icon_choose');
@endphp
<div class="flex min-w-0 flex-col gap-1.5">
    <span class="text-body font-medium text-text">{{ \App\Modules\Admin\Support\Builder\PropLabel::for('icon') }}</span>
    <button type="button" class="flex min-h-11 min-w-0 items-center gap-2.5 self-start rounded border border-border-input bg-surface px-3 py-1.5 text-start text-body text-text hover:bg-surface-muted" aria-haspopup="dialog"
            aria-label="{{ __('entries.icon_choose') }}: {{ $icName }}"
            x-data x-on:click="$dispatch('bs-icon-pick', {{ \Illuminate\Support\Js::from(['i' => $i, 'prop' => $prop, 'j' => $j, 'set' => $iconSet, 'current' => $icValue]) }})">
        @if ($icGlyph !== null)
            <span class="inline-flex size-6 shrink-0 items-center justify-center [&>svg]:size-6" aria-hidden="true">
                @include($iconSet === \App\Modules\Theme\Components\BlockIcons::LINKS ? 'theme::partials.sf-icon' : 'theme::partials.icon', ['name' => $icGlyph, 'size' => 24])
            </span>
        @endif
        <span class="min-w-0 [overflow-wrap:anywhere]">{{ $icName }}</span>
    </button>
</div>
