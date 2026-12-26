{{-- The «⋯» of invoice $r, beside its main button when it has one ($main, the name of a partial or null). $entries: its
     entries, each [the method that opens the dialog, icon, words, why it cannot be used now or '']; such an entry stays,
     locked, and says why inside itself (a menu holds only items). $said, $title: what the «⋯» and its menu are called; $on: 'row' or 'card'. --}}
@php
    $alone = $on === 'card' && ($main ?? null) === null;
@endphp
<div @class(['[&_.list-menu]:whitespace-normal' => $on === 'row',
    // on a card the menu is as wide as the card, whichever side the «⋯» stands on; below a 600 screen it is a sheet
    'relative [&_.list-acts]:justify-start [&_.list-menu]:inset-x-0 [&_.list-menu]:w-auto [&_.list-menu]:min-w-0 [&_.list-menu]:max-w-none [&_.list-more]:static' => $on === 'card'])>
    <x-bs-admin::list.actions head :name="$title" :label="$said" :text="$alone ? __('admin.list.more') : null" :title="$title" more-id="inv-more-{{ $on }}-{{ $r['ulid'] }}">
        @isset($main) @include('admin::livewire.platform.payments.partials.'.$main, ['wide' => $on === 'card']) @endisset
        <x-slot:menu>
            @foreach ($entries as [$call, $icon, $words, $why])
                @if ($why !== '')
                    <x-bs-admin::list.menu-item icon="ri-lock" aria-disabled="true" class="list-mi-locked">{{ __($words) }}<span class="list-mwhy">{{ $why }}</span></x-bs-admin::list.menu-item>
                @else
                    <x-bs-admin::list.menu-item :icon="$icon" aria-haspopup="dialog" wire:click="{{ $call }}('{{ $r['ulid'] }}')">{{ __($words) }}</x-bs-admin::list.menu-item>
                @endif
            @endforeach
        </x-slot:menu>
    </x-bs-admin::list.actions>
</div>
