{{-- The hand-picked items of a grid (board 27): the chosen ones numbered and named, in the order shown
     (↑ ↓ ✕), and a search to add more. The saved value stays the list of ulids; none is ever typed. Only the
     grid whose search is open searches. Drawn by product-picker and entry-picker, which give every $pl*
     value; a chosen item marked `out` is one the website hides while out of stock. $plPlan (products only) says
     the website's plan shows none of them: the list is kept, and only an item that is really gone asks to be dropped. --}}
@php
    $plPlan ??= null;
    $plFull = count($plKeys) >= $plMax;
    $plOut = count(array_filter($plUpper, static fn (string $key): bool => $plChosen[$key]['out'] ?? false));
    $plId = ($idp ?? '').$plPrefix.'-'.$i;
    $ppBtn = 'inline-flex h-control w-8.5 shrink-0 items-center justify-center rounded text-text-muted hover:bg-surface-muted disabled:opacity-40 any-pointer-coarse:h-hit';
@endphp
<fieldset id="{{ $plId }}-list" tabindex="-1" class="{{ $plClass }} m-0 flex min-w-0 flex-col gap-2 border-0 p-0" wire:key="{{ $plPrefix }}-{{ $i }}">
    <legend class="mb-1 p-0 text-body font-semibold text-text-strong">{{ __('entries.pick_products_chosen') }}</legend>
    @if ($plKeys === [])
        <p class="m-0 rounded-md border-2 border-dashed border-border-input p-3 text-caption text-text-muted">{{ $plPlan ?? $plText['none'] }}</p>
    @else
        <ol class="m-0 flex list-none flex-col gap-1.5 p-0">
            @foreach ($plKeys as $j => $plKey)
                @php
                    $plItem = $plChosen[$plUpper[$j]] ?? ['name' => null, 'gone' => true];
                    $ppGone = $plItem['gone'];
                    // kept and drawn again later: not shown for now, which is no reason to drop it
                    $ppOff = $plItem['off'] ?? false;
                    $ppName = $plItem['name'] ?? $plText[$ppGone && ! $ppOff ? 'removed' : 'hidden'];
                    $ppOut = $plItem['out'] ?? false;
                    // why the row does not show on the page, when it does not
                    $ppWhy = match (true) {
                        $ppGone && ! $ppOff => $plText['gone'],
                        $plPlan !== null => $plPlan,
                        $plItem['untranslated'] ?? false => $plText['untranslated'],
                        $ppOff => $plText['off'],
                        default => null,
                    };
                    // what the row's buttons are called after: the state is said, not only drawn
                    $ppSaid = $ppOut ? $ppName.' ('.__('entries.pick_products_out').')' : $ppName;
                @endphp
                <li @class(['flex min-w-0 flex-col rounded-md border px-2 py-1', 'border-border bg-surface' => ! $ppOut, 'border-dashed border-border-strong bg-surface-muted' => $ppOut]) wire:key="{{ $plPrefix }}-{{ $i }}-{{ $j }}" data-pb-item="{{ $i }}.{{ $plProp }}.{{ $j }}">
                    <div class="flex min-w-0 items-center gap-1">
                        <span class="w-6 shrink-0 text-center text-caption font-semibold text-text-muted" aria-hidden="true">{{ $j + 1 }}</span>
                        <span class="flex min-w-0 flex-1 flex-col items-start [overflow-wrap:anywhere]">
                            <span @class(['text-body', $ppOut ? 'text-text-muted' : 'text-text'])>{{ $ppName }}</span>
                            @if ($ppOut)
                                <span class="mt-0.5 inline-flex items-start gap-1 text-caption font-semibold text-warning-text"><x-bs-admin::icon name="ri-eye-off" class="mt-0.5 size-3.5 shrink-0" />{{ __('entries.pick_products_out') }}</span>
                            @endif
                        </span>
                        <button type="button" class="{{ $ppBtn }}" id="{{ $plId }}-{{ $j }}-up" wire:click="{{ $plMove }}({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($j) }}, -1)" aria-label="{{ __('entries.move_up') }}: {{ $ppSaid }}" title="{{ __('entries.move_up') }}" @disabled($j === 0)><x-bs-admin::icon name="ri-arrow-up" class="size-4" /></button>
                        <button type="button" class="{{ $ppBtn }}" id="{{ $plId }}-{{ $j }}-down" wire:click="{{ $plMove }}({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($j) }}, 1)" aria-label="{{ __('entries.move_down') }}: {{ $ppSaid }}" title="{{ __('entries.move_down') }}" @disabled($j === count($plKeys) - 1)><x-bs-admin::icon name="ri-arrow-down" class="size-4" /></button>
                        <button type="button" class="{{ $ppBtn }} text-danger-text!" id="{{ $plId }}-{{ $j }}-del" wire:click="{{ $plRemove }}({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($j) }})" aria-label="{{ __('entries.pick_products_remove') }}: {{ $ppSaid }}" title="{{ __('entries.pick_products_remove') }}"@if ($ppWhy !== null) aria-describedby="{{ $idp ?? '' }}gone-{{ $i }}-{{ $j }}"@endif><x-bs-admin::icon name="ri-close" class="size-4" /></button>
                    </div>
                    @if ($ppWhy !== null)
                        <span class="error" id="{{ $idp ?? '' }}gone-{{ $i }}-{{ $j }}">{{ $ppWhy }}</span>
                    @endif
                </li>
            @endforeach
        </ol>
        @if ($plOut > 0)
            <p class="m-0 text-caption text-text-muted">{{ __('entries.pick_products_out_note', ['n' => $plOut]) }}</p>
        @endif
    @endif
    @if ($plFull && $plPlan === null)
        <p class="m-0 text-caption text-text-muted">{{ __('entries.pick_products_full', ['max' => $plMax]) }}</p>
    @endif
    @if ($plMay)
        <div class="mt-1 flex min-w-0 flex-col gap-1.5">
            <label class="text-body font-medium text-text" for="{{ $plId }}">{{ $plText['add'] }}</label>
            <x-bs-admin::search :label="$plText['add']" :placeholder="__('entries.pick_products_placeholder')" id="{{ $plId }}" maxlength="100"
                wire:model.live.debounce.300ms="{{ $plQuery }}.{{ $i }}" x-on:focus="if ($wire.{{ $plOpen }} !== {{ (int) $i }}) $wire.{{ $plOpener }}({{ (int) $i }})" />
        </div>
        <x-bs-admin::sr-live>{{ $plSearch && $plResults === [] ? __('entries.pick_products_no_match') : '' }}</x-bs-admin::sr-live>
        @if ($plSearch)
            <div class="flex max-h-72 min-w-0 flex-col overflow-y-auto" role="group" aria-label="{{ $plText['add'] }}">
                @forelse ($plResults as $plResult)
                    <button type="button" class="flex min-h-control w-full min-w-0 shrink-0 items-center gap-2.5 rounded px-2.5 py-2 text-start text-body text-text-strong hover:bg-surface-muted disabled:opacity-40 any-pointer-coarse:min-h-hit" wire:key="{{ $plPrefix }}-r-{{ $i }}-{{ $plResult['ulid'] }}"
                            wire:click="{{ $plAdd }}({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($plResult['ulid']) }})" @disabled($plFull)>
                        <x-bs-admin::icon name="ri-add" class="size-4 shrink-0 text-primary-text" />
                        <span class="flex min-w-0 flex-col [overflow-wrap:anywhere]"><span>{{ $plResult['name'] }}</span>
                            @if ($plResult['meta'] !== '')
                                <span class="text-caption text-text-muted">{{ $plResult['meta'] }}</span>
                            @endif
                        </span>
                    </button>
                @empty
                    <p class="m-0 rounded-md border-2 border-dashed border-border-input p-3 text-caption text-text-muted">{{ __('entries.pick_products_no_match') }}</p>
                @endforelse
            </div>
        @endif
    @endif
</fieldset>
