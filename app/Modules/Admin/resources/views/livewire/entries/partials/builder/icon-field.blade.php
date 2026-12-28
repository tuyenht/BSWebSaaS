{{-- A list item's icon (board 27): the icon now chosen and its name, opening the screen's one icon
     dialog (builder/icon-picker). A missing or unknown value reads as what the website draws for it (the
     first icon of a link tile, none for a feature); the saved value stays. Takes $i, $prop, $j, $item
     and $iconSet from block-form. --}}
@php
    $icValue = is_array($item) && is_string($item['icon'] ?? null) ? $item['icon'] : '';
    $icDrawn = $iconSet === \App\Modules\Theme\Components\BlockIcons::LINKS
        ? \App\Modules\Theme\Components\SectionProps::choice(['icon' => $icValue], 'icon', \App\Modules\Theme\Components\SectionProps::QUICK_LINK_ICONS)
        : $icValue;
    $icGlyph = in_array($icDrawn, \App\Modules\Theme\Components\BlockIcons::glyphs($iconSet), true) ? $icDrawn : null;
    $icName = $icGlyph !== null ? __('entries.icon_name.'.$icGlyph) : __('entries.icon_none');
@endphp
<div class="flex min-w-0 flex-col gap-1.5">
    <span class="text-body font-medium text-text">{{ \App\Modules\Admin\Support\Builder\PropLabel::for('icon') }}</span>
    <button type="button" class="flex min-h-control min-w-0 items-center gap-2.5 self-start any-pointer-coarse:min-h-hit rounded border border-border-input bg-surface px-3 py-1.5 text-start text-body text-text hover:bg-surface-muted" aria-haspopup="dialog"
            aria-label="{{ __('entries.icon_choose') }}: {{ $icName }}"
            x-data x-on:click="$el.focus(); $dispatch('bs-icon-pick', {{ \Illuminate\Support\Js::from(['i' => $i, 'prop' => $prop, 'j' => $j, 'set' => $iconSet, 'current' => $icGlyph ?? \App\Modules\Theme\Components\BlockIcons::none($iconSet)]) }})">
        @if ($icGlyph !== null)
            <span class="inline-flex size-6 shrink-0 items-center justify-center [&>svg]:size-6" aria-hidden="true">
                @include($iconSet === \App\Modules\Theme\Components\BlockIcons::LINKS ? 'theme::partials.sf-icon' : 'theme::partials.icon', ['name' => $icGlyph, 'size' => 24])
            </span>
        @endif
        <span class="min-w-0 [overflow-wrap:anywhere]">{{ $icName }}</span>
    </button>
</div>
