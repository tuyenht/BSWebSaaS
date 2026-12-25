{{-- A switch that narrows or widens what a list block shows (board 27): «Gồm cả chuyên mục con» under the category, the
     others under «Lọc». It says what the page does now, saved or not. Takes $i, $block, $prop, $idp and $fgLocale
     from block-form. Tabs hold one sub-category each, so where the page draws them the first has nothing to say. --}}
@php
    $lfProps = is_array($block['props'] ?? null) ? $block['props'] : [];
    $lfChildren = $prop === 'include_children';
    $lfOn = $lfChildren ? \App\Modules\Cms\Components\EntryGridComponent::includesChildren($lfProps) : ($lfProps[$prop] ?? null) === true;
@endphp
@unless ($lfChildren && app(\App\Modules\Admin\Support\Builder\ListCount::class)->drawsTabs($lfProps, $fgLocale))
<div class="flex min-w-0 flex-col gap-1.5" wire:key="lf-{{ $i }}-{{ $prop }}">
    @if (in_array($prop, ['has_cover', 'featured_only'], true))
        <span class="text-body font-medium text-text">{{ __('entries.pb.filter') }}</span>
    @endif
    <x-bs-admin::switch row :checked="$lfOn" id="{{ ($idp ?? '').'lf-'.$i.'-'.$prop }}" wire:click="setListFilter({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }}, {{ \Illuminate\Support\Js::from(! $lfOn) }})"><span>{{ \App\Modules\Admin\Support\Builder\PropLabel::for($prop, $block['type']) }}</span></x-bs-admin::switch>
</div>
@endunless
