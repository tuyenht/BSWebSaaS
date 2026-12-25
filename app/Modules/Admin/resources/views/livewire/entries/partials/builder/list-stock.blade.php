{{-- What a product grid does with a product that is out of stock (board 27): three choices in a row, as an article
     grid's source is (entry-source). A block saved without the key, or with a value that is none of the three,
     shows «Vẫn hiện» chosen, as the page draws it; such a value is refused by the save, so pressing «Vẫn hiện»
     writes it.
     A website that hides such products everywhere leaves nothing to choose: one line says so. Takes $i, $block
     and $idp from block-form. --}}
@if (app(\App\Modules\Catalog\Support\CatalogMode::class)->hidesOutOfStock())
<p class="m-0 text-caption text-text-muted" wire:key="ls-{{ $i }}-site">{{ __('entries.pb.out_of_stock_site') }}</p>
@else
@php
    $lsUnsaved = ! in_array($block['props']['out_of_stock'] ?? null, \App\Modules\Theme\Components\SectionProps::PRODUCT_OUT_OF_STOCK, true);
    $lsId = ($idp ?? '').'ls-'.$i;
@endphp
<fieldset class="m-0 min-w-0 border-0 p-0" role="radiogroup" aria-labelledby="{{ $lsId }}-label" wire:key="ls-{{ $i }}">
    <legend class="mb-1.5 p-0 text-body font-medium text-text" id="{{ $lsId }}-label">{{ \App\Modules\Admin\Support\Builder\PropLabel::for('out_of_stock') }}</legend>
    <div class="flex flex-wrap gap-1 rounded-md bg-surface-muted p-1">
        @foreach (\App\Modules\Theme\Components\SectionProps::PRODUCT_OUT_OF_STOCK as $lsOption)
            {{-- unbound until a choice is made: a binding would leave all three unticked --}}
            @php $lsImplied = $lsUnsaved && $lsOption === 'show'; @endphp
            <label class="flex min-h-11 min-w-0 flex-1 cursor-pointer items-center justify-center rounded px-2 text-center text-body leading-tight text-text-muted has-checked:bg-surface has-checked:font-semibold has-checked:text-primary-text has-checked:shadow-sm has-focus-visible:outline-2 has-focus-visible:outline-primary-text" wire:key="{{ $lsId }}-{{ $lsOption }}{{ $lsImplied ? '-implied' : '' }}">
                <input type="radio" class="sr-only" name="{{ $lsId }}" value="{{ $lsOption }}" @if (! $lsImplied) wire:model.live="blocks.{{ $i }}.props.out_of_stock" @elseif (isset($block['props']['out_of_stock'])) wire:click="$set({{ \Illuminate\Support\Js::from('blocks.'.$i.'.props.out_of_stock') }}, 'show')" @endif @checked($lsImplied || ($block['props']['out_of_stock'] ?? null) === $lsOption)>
                {{ __('entries.opt_out_of_stock_'.$lsOption) }}
            </label>
        @endforeach
    </div>
</fieldset>
@endif
