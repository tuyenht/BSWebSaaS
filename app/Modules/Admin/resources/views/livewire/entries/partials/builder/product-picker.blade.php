{{-- A product grid's hand-picked products (board 27): the chosen ones numbered and named, in the order
     shown (↑ ↓ ✕, the list's own actions), those the website hides while out of stock marked, and a search by name to add more (ProductPicker). The saved
     value stays the list of product ulids; none is ever typed. Only the grid whose search is open
     searches. Takes $i, $block, $blocks, $spec and $idp from block-form. --}}
@php
    $ppLocale = isset($this) && is_string($this->locale ?? null) && $this->locale !== '' ? $this->locale : app(\App\Modules\Tenancy\Context\SiteLocale::class)->default();
    $ppPicker = app(\App\Modules\Admin\Support\Builder\ProductPicker::class);
    $ppKeys = array_values(is_array($block['props']['product_keys'] ?? null) ? $block['props']['product_keys'] : []);
    $ppUpper = array_map(static fn ($key): string => is_string($key) ? strtoupper($key) : '', $ppKeys);
    $ppChosen = $ppPicker->chosen($blocks, $ppLocale);
    $ppHidden = count(array_filter($ppUpper, static fn (string $key): bool => $ppChosen[$key]['out'] ?? false));
    $ppMay = $ppPicker->allowed();
    $ppMax = is_int($spec['max'] ?? null) ? $spec['max'] : \App\Modules\Theme\Components\SectionProps::PRODUCT_PICK_MAX;
    $ppFull = count($ppKeys) >= $ppMax;
    $ppQuery = isset($this) && is_string($this->productQuery[$i] ?? null) ? $this->productQuery[$i] : '';
    $ppSearch = $ppMay && isset($this) && ($this->productOpen ?? null) === $i;
    $ppResults = $ppSearch ? $ppPicker->results($ppQuery, $ppUpper, $ppLocale) : [];
    $ppId = ($idp ?? '').'pp-'.$i;
    $ppBtn = 'inline-flex h-control w-8.5 shrink-0 items-center justify-center rounded text-text-muted hover:bg-surface-muted disabled:opacity-40 any-pointer-coarse:h-hit';
@endphp
<fieldset class="product-pick m-0 flex min-w-0 flex-col gap-2 border-0 p-0" wire:key="pp-{{ $i }}">
    <legend class="mb-1 p-0 text-body font-semibold text-text-strong">{{ __('entries.pick_products_chosen') }}</legend>
    @if ($ppKeys === [])
        <p class="m-0 rounded-md border-2 border-dashed border-border-input p-3 text-caption text-text-muted">{{ __('entries.pick_products_none') }}</p>
    @else
        <ol class="m-0 flex list-none flex-col gap-1.5 p-0">
            @foreach ($ppKeys as $j => $ppKey)
                @php
                    $ppItem = $ppChosen[$ppUpper[$j]] ?? ['name' => null, 'gone' => true, 'out' => false];
                    $ppGone = $ppItem['gone'];
                    $ppName = $ppItem['name'] ?? __($ppGone ? 'entries.pick_products_removed' : 'entries.pick_products_hidden');
                    $ppOut = $ppItem['out'];
                    // what the row's buttons are called after: the state is said, not only drawn
                    $ppSaid = $ppOut ? $ppName.' ('.__('entries.pick_products_out').')' : $ppName;
                @endphp
                <li @class(['flex min-w-0 flex-col rounded-md border px-2 py-1', 'border-border bg-surface' => ! $ppOut, 'border-dashed border-border-strong bg-surface-muted' => $ppOut]) wire:key="pp-{{ $i }}-{{ $j }}" data-pb-item="{{ $i }}.product_keys.{{ $j }}">
                    <div class="flex min-w-0 items-center gap-1">
                        <span class="w-6 shrink-0 text-center text-caption font-semibold text-text-muted" aria-hidden="true">{{ $j + 1 }}</span>
                        <span class="flex min-w-0 flex-1 flex-col items-start [overflow-wrap:anywhere]">
                            <span @class(['text-body', $ppOut ? 'text-text-muted' : 'text-text'])>{{ $ppName }}</span>
                            @if ($ppOut)
                                <span class="mt-0.5 inline-flex items-start gap-1 text-caption font-semibold text-warning-text"><x-bs-admin::icon name="ri-eye-off" class="mt-0.5 size-3.5 shrink-0" />{{ __('entries.pick_products_out') }}</span>
                            @endif
                        </span>
                        <button type="button" class="{{ $ppBtn }}" id="{{ $ppId }}-{{ $j }}-up" wire:click="movePickedProduct({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($j) }}, -1)" aria-label="{{ __('entries.move_up') }}: {{ $ppSaid }}" title="{{ __('entries.move_up') }}" @disabled($j === 0)><x-bs-admin::icon name="ri-arrow-up" class="size-4" /></button>
                        <button type="button" class="{{ $ppBtn }}" id="{{ $ppId }}-{{ $j }}-down" wire:click="movePickedProduct({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($j) }}, 1)" aria-label="{{ __('entries.move_down') }}: {{ $ppSaid }}" title="{{ __('entries.move_down') }}" @disabled($j === count($ppKeys) - 1)><x-bs-admin::icon name="ri-arrow-down" class="size-4" /></button>
                        <button type="button" class="{{ $ppBtn }} text-danger-text!" id="{{ $ppId }}-{{ $j }}-del" wire:click="removePickedProduct({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($j) }})" aria-label="{{ __('entries.pick_products_remove') }}: {{ $ppSaid }}" title="{{ __('entries.pick_products_remove') }}"@if ($ppGone) aria-describedby="{{ $idp ?? '' }}gone-{{ $i }}-{{ $j }}"@endif><x-bs-admin::icon name="ri-close" class="size-4" /></button>
                    </div>
                    @if ($ppGone)
                        <span class="error" id="{{ $idp ?? '' }}gone-{{ $i }}-{{ $j }}">{{ __('entries.product_pick_gone') }}</span>
                    @endif
                </li>
            @endforeach
        </ol>
        @if ($ppHidden > 0)
            <p class="m-0 text-caption text-text-muted">{{ __('entries.pick_products_out_note', ['n' => $ppHidden]) }}</p>
        @endif
    @endif
    @if ($ppFull)
        <p class="m-0 text-caption text-text-muted">{{ __('entries.pick_products_full', ['max' => $ppMax]) }}</p>
    @endif
    @if ($ppMay)
        <div class="mt-1 flex min-w-0 flex-col gap-1.5">
            <label class="text-body font-medium text-text" for="{{ $ppId }}">{{ __('entries.pick_products_add') }}</label>
            <x-bs-admin::search :label="__('entries.pick_products_add')" :placeholder="__('entries.pick_products_placeholder')" id="{{ $ppId }}" maxlength="100"
                wire:model.live.debounce.300ms="productQuery.{{ $i }}" x-on:focus="if ($wire.productOpen !== {{ (int) $i }}) $wire.openProductSearch({{ (int) $i }})" />
        </div>
        <x-bs-admin::sr-live>{{ $ppSearch && $ppResults === [] ? __('entries.pick_products_no_match') : '' }}</x-bs-admin::sr-live>
        @if ($ppSearch)
            <div class="flex max-h-72 min-w-0 flex-col overflow-y-auto" role="group" aria-label="{{ __('entries.pick_products_add') }}">
                @forelse ($ppResults as $ppResult)
                    <button type="button" class="flex min-h-control w-full min-w-0 shrink-0 items-center gap-2.5 rounded px-2.5 py-2 text-start text-body text-text-strong hover:bg-surface-muted disabled:opacity-40 any-pointer-coarse:min-h-hit" wire:key="pp-r-{{ $i }}-{{ $ppResult['ulid'] }}"
                            wire:click="addPickedProduct({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($ppResult['ulid']) }})" @disabled($ppFull)>
                        <x-bs-admin::icon name="ri-add" class="size-4 shrink-0 text-primary-text" />
                        <span class="flex min-w-0 flex-col [overflow-wrap:anywhere]"><span>{{ $ppResult['name'] }}</span>
                            @if ($ppResult['meta'] !== '')
                                <span class="text-caption text-text-muted">{{ $ppResult['meta'] }}</span>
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
