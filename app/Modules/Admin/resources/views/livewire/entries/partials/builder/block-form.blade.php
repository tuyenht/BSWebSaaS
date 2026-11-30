{{-- The content form of one block: «Lên trên» / «Xuống dưới» (unless $moves is false: the full-screen
     builder moves blocks from «Bố cục»), its typed fields and «Trình bày». Drawn under the block's row
     (block-rows) and in the full-screen builder's properties panel: both edit the same blocks.{i}, so a
     host drawing it a second time gives $idp, a prefix that keeps every id on the page unique. Takes $i,
     $block, $blocks, $schemas, $looks, $blockImageUrls and $goneProducts from the host. --}}
@if ($moves ?? true)
<div class="flex flex-wrap gap-2">
    <x-bs-admin::button variant="outline" color="secondary" size="sm" wire:click="moveUp({{ $i }})" :disabled="$i === 0">
        <x-bs-admin::icon name="ri-arrow-up" class="size-4" /> {{ __('entries.ed.block_up') }}
    </x-bs-admin::button>
    <x-bs-admin::button variant="outline" color="secondary" size="sm" wire:click="moveDown({{ $i }})" :disabled="$i === count($blocks) - 1">
        <x-bs-admin::icon name="ri-arrow-down" class="size-4" /> {{ __('entries.ed.block_down') }}
    </x-bs-admin::button>
</div>
@endif
<div class="block-props">
    @foreach (($schemas[$block['type']] ?? []) as $prop => $spec)
        @continue(in_array($spec['group'] ?? null, ['style', 'display'], true))
        {{-- A background video is chosen in the page builder's video field (not built in this editor yet); its value is kept as saved. --}}
        @continue(($spec['type'] ?? null) === 'video')
        @if (($spec['type'] ?? 'text') === 'list')
            <fieldset class="prop-list" wire:key="list-{{ $i }}-{{ $prop }}">
                <legend>{{ $prop }}</legend>
                @foreach (($block['props'][$prop] ?? []) as $j => $item)
                    <div class="prop-list__item" wire:key="item-{{ $i }}-{{ $prop }}-{{ $j }}">
                        @if (isset($spec['of']['type']))
                            @include('admin::livewire.entries.partials.prop-input', ['fieldType' => $spec['of']['type'], 'model' => "blocks.$i.props.$prop.$j", 'fieldLabel' => $prop, 'value' => $item, 'imageUrls' => $blockImageUrls, 'options' => $spec['of']['options'] ?? [], 'describedBy' => $prop === 'product_keys' && is_string($item) && in_array(strtoupper($item), $goneProducts, true) ? ($idp ?? '')."gone-$i-$j" : null])
                        @else
                            @foreach (($spec['of'] ?? []) as $field => $fieldSpec)
                                @include('admin::livewire.entries.partials.prop-input', ['fieldType' => $fieldSpec['type'] ?? 'text', 'model' => "blocks.$i.props.$prop.$j.$field", 'fieldLabel' => $field, 'value' => $item[$field] ?? null, 'imageUrls' => $blockImageUrls, 'options' => $fieldSpec['options'] ?? []])
                            @endforeach
                        @endif
                        @if ($prop === 'product_keys' && is_string($item) && in_array(strtoupper($item), $goneProducts, true))
                            <span class="error" id="{{ $idp ?? '' }}gone-{{ $i }}-{{ $j }}">{{ __('entries.product_pick_gone') }}</span>
                        @endif
                        <button type="button" wire:click="moveItemUp({{ $i }}, '{{ $prop }}', {{ $j }})" aria-label="{{ __('entries.move_up') }}">↑</button>
                        <button type="button" wire:click="moveItemDown({{ $i }}, '{{ $prop }}', {{ $j }})" aria-label="{{ __('entries.move_down') }}">↓</button>
                        <button type="button" wire:click="removeItem({{ $i }}, '{{ $prop }}', {{ $j }})">{{ __('entries.remove_item') }}</button>
                    </div>
                @endforeach
                <button type="button" wire:click="addItem({{ $i }}, '{{ $prop }}')">{{ __('entries.add_item') }}</button>
            </fieldset>
        @else
            @include('admin::livewire.entries.partials.prop-input', ['fieldType' => ($spec['type'] ?? 'text') === 'html' ? 'textarea' : ($spec['type'] ?? 'text'), 'model' => "blocks.$i.props.$prop", 'fieldLabel' => $prop, 'value' => $block['props'][$prop] ?? null, 'imageUrls' => $blockImageUrls, 'options' => $spec['options'] ?? [], 'min' => $spec['min'] ?? null, 'max' => $spec['max'] ?? null])
        @endif
    @endforeach
</div>
@include('admin::livewire.entries.partials.block-look', ['look' => $looks[$i]])
