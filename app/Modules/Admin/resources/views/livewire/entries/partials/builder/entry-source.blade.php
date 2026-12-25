{{-- Where an article grid's posts come from (board 27): two choices in a row, the sentence of the chosen one under
     them. A block saved without the key shows its category chosen, as the page draws it. Takes $i, $block and
     $idp from block-form. --}}
@php
    $esNow = \App\Modules\Theme\Components\SectionProps::choice(is_array($block['props'] ?? null) ? $block['props'] : [], 'source', \App\Modules\Theme\Components\SectionProps::ENTRY_SOURCES);
    $esUnsaved = ! isset($block['props']['source']);
    $esId = ($idp ?? '').'es-'.$i;
@endphp
<div class="flex min-w-0 flex-col gap-1.5" wire:key="es-{{ $i }}">
    <fieldset class="m-0 min-w-0 border-0 p-0" aria-describedby="{{ $esId }}-hint">
        <legend class="mb-1.5 p-0 text-body font-medium text-text">{{ \App\Modules\Admin\Support\Builder\PropLabel::for('source') }}</legend>
        <div class="flex flex-wrap gap-1 rounded-md bg-surface-muted p-1">
            @foreach (\App\Modules\Theme\Components\SectionProps::ENTRY_SOURCES as $esOption)
                {{-- a block saved without a source shows the category as chosen, unbound until a choice is made: a binding would leave both unticked --}}
                @php $esImplied = $esUnsaved && $esOption === 'category'; @endphp
                <label class="flex min-h-11 min-w-0 flex-1 cursor-pointer items-center justify-center rounded px-2 text-center text-body leading-tight text-text-muted has-checked:bg-surface has-checked:font-semibold has-checked:text-primary-text has-checked:shadow-sm has-focus-visible:outline-2 has-focus-visible:outline-primary-text" wire:key="{{ $esId }}-{{ $esOption }}{{ $esImplied ? '-implied' : '' }}">
                    <input type="radio" class="sr-only" name="{{ $esId }}" value="{{ $esOption }}" @if (! $esImplied) wire:model.live="blocks.{{ $i }}.props.source" @endif wire:change="setEntrySource({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($esOption) }})" @checked($esNow === $esOption)>
                    {{ __('entries.opt_entry_source_'.$esOption) }}
                </label>
            @endforeach
        </div>
    </fieldset>
    <p id="{{ $esId }}-hint" class="m-0 text-caption text-text-muted">{{ __('entries.pb.src_hint_posts_'.$esNow.($esNow !== 'category' ? '' : ['oldest' => '_oldest', 'title' => '_title'][\App\Modules\Theme\Components\SectionProps::choice($block['props'] ?? [], 'sort', \App\Modules\Theme\Components\SectionProps::ENTRY_SORTS)] ?? '')) }}</p>
</div>
