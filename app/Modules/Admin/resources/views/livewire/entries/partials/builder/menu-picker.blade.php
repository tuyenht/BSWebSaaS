{{-- The menu listed beside the home slider (board 27): picked by name (and language, where the website has several) from the website's menus, saved as the menu's
     ulid. One that is gone says so, and its value stays until another is chosen. Takes $i, $block, $blocks and
     $idp from block-form. --}}
@php
    $mpMenus = app(\App\Modules\Admin\Support\Builder\SliderListPicker::class)->menus($blocks);
    $mpValue = $block['props']['cat_menu'] ?? '';
    $mpGone = $mpValue !== '' && ! in_array($mpValue, array_column($mpMenus, 'key'), true);
    $mpId = ($idp ?? '').'menu-'.$i;
@endphp
<fieldset class="m-0 flex min-w-0 flex-col gap-1.5 border-0 p-0" wire:key="mp-{{ $i }}"@if ($mpGone || $mpMenus === []) aria-describedby="{{ $mpId }}"@endif>
    <legend class="mb-1.5 p-0 text-body font-medium text-text">{{ \App\Modules\Admin\Support\Builder\PropLabel::for('cat_menu') }}</legend>
    @foreach ($mpMenus as $mpMenu)
        <label class="flex min-h-control min-w-0 any-pointer-coarse:min-h-hit cursor-pointer items-center gap-2.5 rounded-md border border-border-input bg-surface px-3 py-1.5 has-checked:border-primary-text has-checked:bg-surface-muted has-focus-visible:outline-2 has-focus-visible:outline-primary-text" wire:key="{{ $mpId }}-{{ $mpMenu['key'] }}">
            <input type="radio" name="{{ $mpId }}-choice" value="{{ $mpMenu['key'] }}" wire:model.live="blocks.{{ $i }}.props.cat_menu" class="tick-box">
            <span class="flex min-w-0 flex-col [overflow-wrap:anywhere]">
                <span class="text-body font-semibold text-text-strong">{{ $mpMenu['name'] }}</span>
                <span class="text-caption text-text-muted">{{ implode(' · ', [__('entries.grp.n_items', ['n' => $mpMenu['items']]), ...$mpMenu['langs']]) }}</span>
            </span>
        </label>
    @endforeach
    @if ($mpGone)
        <p id="{{ $mpId }}" class="m-0 text-caption font-semibold text-danger-text">{{ __('entries.pb.slider_menu_gone') }}</p>
    @elseif ($mpMenus === [])
        <p id="{{ $mpId }}" class="m-0 rounded-md border-2 border-dashed border-border-input p-3 text-caption text-text-muted">{{ __('entries.pb.slider_menu_empty') }}</p>
    @endif
</fieldset>
