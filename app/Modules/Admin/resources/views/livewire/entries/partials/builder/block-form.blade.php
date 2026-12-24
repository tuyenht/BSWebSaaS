{{-- The content form of one block: «Lên trên» / «Xuống dưới» (unless $moves is false: the full-screen
     builder moves blocks from «Bố cục»), its typed fields and «Trình bày». Drawn under the block's row
     (block-rows) and in the full-screen builder's properties panel: both edit the same blocks.{i}, so a
     host drawing it a second time gives $idp, a prefix that keeps every id on the page unique. Takes $i,
     $block, $blocks, $schemas, $looks and $blockImageUrls from the host.
     Every field reads its label (PropLabel: never the prop's own name, board 27); a list's items are
     cards headed by their own name («Mục N» while empty) with ↑ ↓ ✕ in the head (each card names its
     place, data-pb-item: a slider's card chosen here shows that slide in the builder's page); a full list says so
     in place of «Thêm mục»; a «Số liệu» item draws its fields by kind (StatItemForm); a grid's category
     is chosen from the site's categories (CategoryPicker), never typed. With $grouped (the builder's
     panel) the fields go in board 27's groups (FieldGroups); the inputs are the same either way. --}}
@if ($moves ?? true)
<div class="flex flex-wrap gap-2">
    <x-bs-admin::button variant="outline" color="secondary" size="sm" wire:click="moveUp({{ \Illuminate\Support\Js::from($i) }})" :disabled="$i === 0">
        <x-bs-admin::icon name="ri-arrow-up" class="size-4" /> {{ __('entries.ed.block_up') }}
    </x-bs-admin::button>
    <x-bs-admin::button variant="outline" color="secondary" size="sm" wire:click="moveDown({{ \Illuminate\Support\Js::from($i) }})" :disabled="$i === count($blocks) - 1">
        <x-bs-admin::icon name="ri-arrow-down" class="size-4" /> {{ __('entries.ed.block_down') }}
    </x-bs-admin::button>
</div>
@endif
@php
    $fgSchema = $schemas[$block['type']] ?? [];
    // The builder's panel ($grouped) draws the fields in board 27's groups (FieldGroups): a button per
    // group with its summary while closed, the group of a field clicked on the page opened (bsFieldGroups,
    // admin-builder.js). The form under a block's row, and a block whose fields make one group, stay flat.
    $fgGroups = [];
    if ($grouped ?? false) {
        $fgLocale = isset($this) && is_string($this->locale ?? null) && $this->locale !== '' ? $this->locale : app(\App\Modules\Tenancy\Context\SiteLocale::class)->default();
        $fgGroups = \App\Modules\Admin\Support\Builder\FieldGroups::build($block, $fgSchema, $fgLocale);
    }
    $fgChrome = count($fgGroups) > 1;
    if (! $fgChrome) {
        // a background video is chosen in the page builder's video field (not built in this editor yet), its
        // value kept as saved; an article grid's old slug is never typed (its category is picked): FieldGroups::drawn
        $fgProps = [];
        foreach ($fgSchema as $fgProp => $fgSpec) {
            if (\App\Modules\Admin\Support\Builder\FieldGroups::drawn($block['type'], (string) $fgProp, is_array($fgSpec) ? $fgSpec : [])) {
                $fgProps[] = (string) $fgProp;
            }
        }
        $fgGroups = [['key' => '', 'label' => '', 'icon' => '', 'props' => $fgProps, 'summary' => '']];
    }
@endphp
<div class="block-props flex min-w-0 flex-col gap-4"@if ($fgChrome) x-data="bsFieldGroups(@js($fgGroups[0]['key']))" x-on:pb-grp="only($event.detail)" data-pb-groups="{{ $i }}"@endif>
  @foreach ($fgGroups as $fg)
    @if ($fgChrome)
        @php $fgId = ($idp ?? '').'grp-'.$i.'-'.$fg['key']; @endphp
        <div class="pb-grp" data-pb-grp="{{ $fg['key'] }}" wire:key="grp-{{ $i }}-{{ $fg['key'] }}">
            <button type="button" class="pb-grp__h" aria-controls="{{ $fgId }}" aria-expanded="{{ $loop->first ? 'true' : 'false' }}" x-bind:aria-expanded="isOpen(@js($fg['key'])) ? 'true' : 'false'" x-on:click="toggle(@js($fg['key']))">
                <span class="pb-grp__ic" aria-hidden="true"><x-bs-admin::icon :name="$fg['icon']" class="size-[calc(1rem+var(--user-text-boost)*0.5)]" /></span>
                <span class="pb-grp__t">
                    <span class="pb-grp__n">{{ $fg['label'] }}</span>
                    <span class="pb-grp__s" x-show="! isOpen(@js($fg['key']))"@if ($loop->first) style="display: none"@endif>{{ $fg['summary'] }}</span>
                </span>
                <x-bs-admin::icon name="ri-arrow-down-s" class="pb-grp__chev size-[calc(1.125rem+var(--user-text-boost)*0.5)]" />
            </button>
            <div class="pb-grp__b flex min-w-0 flex-col gap-4" id="{{ $fgId }}" x-show="isOpen(@js($fg['key']))"@unless ($loop->first) style="display: none"@endunless>
    @endif
    @foreach ($fg['props'] as $prop)
        @php $spec = is_array($fgSchema[$prop] ?? null) ? $fgSchema[$prop] : []; @endphp
        {{-- an @if, not @continue: Livewire then keeps each field's place, so a field that comes or goes with
             the source never hands its input to the next one --}}
        @if (! \App\Modules\Admin\Support\Builder\ProductPicker::idle($block['type'], $prop, is_array($block['props'] ?? null) ? $block['props'] : []))
        @if (\App\Modules\Admin\Support\Builder\ProductPicker::picks($block['type'], $prop))
            {{-- only a hand-picked grid shows its list (board 27); the saved keys stay under any other source --}}
            @if (\App\Modules\Theme\Components\SectionProps::choice($block['props'] ?? [], 'source', \App\Modules\Theme\Components\SectionProps::PRODUCT_SOURCES) === 'picked')
                @include('admin::livewire.entries.partials.builder.product-picker')
            @endif
        @elseif (($spec['type'] ?? 'text') === 'list')
            @php
                $listItems = is_array($block['props'][$prop] ?? null) ? $block['props'][$prop] : [];
                $listMax = is_int($spec['max'] ?? null) ? $spec['max'] : null;
                $listFull = $listMax !== null && count($listItems) >= $listMax;
                $isStat = is_array($spec['of'] ?? null) && ! isset($spec['of']['type']) && isset($spec['of']['kind'], $spec['of']['value']);
            @endphp
            <fieldset class="prop-list m-0 flex min-w-0 flex-col gap-2.5 border-0 p-0" wire:key="list-{{ $i }}-{{ $prop }}">
                <legend class="mb-1 p-0 text-body font-semibold text-text-strong">{{ \App\Modules\Admin\Support\Builder\PropLabel::for($prop) }}</legend>
                @foreach ($listItems as $j => $item)
                    @php
                        $itemName = '';
                        foreach (['label', 'title', 'name', 'q'] as $nameKey) {
                            if (is_array($item) && is_string($item[$nameKey] ?? null) && trim($item[$nameKey]) !== '') {
                                $itemName = trim($item[$nameKey]);
                                break;
                            }
                        }
                        $itemHead = $itemName !== '' ? $itemName : __('entries.item_n', ['n' => $j + 1]);
                        $stat = $isStat && is_array($item) ? \App\Modules\Admin\Support\Builder\StatItemForm::describe($item) : null;
                    @endphp
                    <div class="prop-list__item flex min-w-0 flex-col gap-3 rounded-md border border-border bg-surface p-3" wire:key="item-{{ $i }}-{{ $prop }}-{{ $j }}" data-pb-item="{{ $i }}.{{ $prop }}.{{ $j }}">
                        <div class="flex min-w-0 items-center gap-1">
                            <span class="min-w-0 flex-1 truncate text-body font-semibold text-text-strong" title="{{ $itemHead }}">{{ $itemHead }}</span>
                            <button type="button" class="inline-flex size-11 items-center justify-center rounded text-text-muted hover:bg-surface-muted disabled:opacity-40" wire:click="moveItemUp({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }}, {{ \Illuminate\Support\Js::from($j) }})" aria-label="{{ __('entries.move_up') }}: {{ $itemHead }}" title="{{ __('entries.move_up') }}" @disabled($j === 0)>
                                <x-bs-admin::icon name="ri-arrow-up" class="size-4" />
                            </button>
                            <button type="button" class="inline-flex size-11 items-center justify-center rounded text-text-muted hover:bg-surface-muted disabled:opacity-40" wire:click="moveItemDown({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }}, {{ \Illuminate\Support\Js::from($j) }})" aria-label="{{ __('entries.move_down') }}: {{ $itemHead }}" title="{{ __('entries.move_down') }}" @disabled($j === count($listItems) - 1)>
                                <x-bs-admin::icon name="ri-arrow-down" class="size-4" />
                            </button>
                            <button type="button" class="inline-flex size-11 items-center justify-center rounded text-danger-text hover:bg-surface-muted" wire:click="removeItem({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }}, {{ \Illuminate\Support\Js::from($j) }})" aria-label="{{ __('entries.remove_item') }}: {{ $itemHead }}" title="{{ __('entries.remove_item') }}">
                                <x-bs-admin::icon name="ri-close" class="size-4" />
                            </button>
                        </div>
                        @if (isset($spec['of']['type']))
                            @include('admin::livewire.entries.partials.prop-input', ['fieldType' => $spec['of']['type'], 'model' => "blocks.$i.props.$prop.$j", 'fieldLabel' => \App\Modules\Admin\Support\Builder\PropLabel::for($prop), 'fieldKey' => $prop, 'value' => $item, 'imageUrls' => $blockImageUrls, 'options' => $spec['of']['options'] ?? []])
                        @else
                            @foreach (($spec['of'] ?? []) as $field => $fieldSpec)
                                {{-- a year kind prints no unit: its unit field is hidden, its value kept --}}
                                @continue($stat !== null && $field === 'suffix' && ! $stat['suffix'])
                                @if ($field === 'icon' && ($iconSet = \App\Modules\Theme\Components\BlockIcons::setFor($block['type'], $prop)) !== null)
                                    @include('admin::livewire.entries.partials.builder.icon-field')
                                    @continue
                                @endif
                                @include('admin::livewire.entries.partials.prop-input', [
                                    'fieldType' => $fieldSpec['type'] ?? 'text',
                                    'model' => "blocks.$i.props.$prop.$j.$field",
                                    'fieldLabel' => $stat !== null && $field === 'value' ? $stat['value_label'] : \App\Modules\Admin\Support\Builder\PropLabel::for($field),
                                    'fieldKey' => $field,
                                    'value' => $item[$field] ?? null,
                                    'imageUrls' => $blockImageUrls,
                                    'options' => $fieldSpec['options'] ?? [],
                                    'segmented' => $stat !== null && $field === 'kind',
                                    'live' => $stat !== null ? ['kind' => 'live', 'value' => 'blur'][$field] ?? false : false,
                                    'hint' => $stat !== null && $field === 'value' ? $stat['hint'] : ($stat !== null && $field === 'suffix' ? __('entries.stat_hint_suffix') : ''),
                                    'hintWarn' => $stat !== null && $field === 'value' && $stat['warn'],
                                    'maxlength' => $stat !== null && $field === 'suffix' ? 8 : null,
                                    'min' => $fieldSpec['min'] ?? null,
                                    'max' => $fieldSpec['max'] ?? null,
                                ])
                            @endforeach
                        @endif
                    </div>
                @endforeach
                @if ($listFull)
                    <p class="m-0 text-caption text-text-muted">{{ __('entries.list_full', ['max' => $listMax]) }}</p>
                @else
                    <div>
                        <x-bs-admin::button variant="outline" color="secondary" size="sm" wire:click="addItem({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }})">
                            <x-bs-admin::icon name="ri-add" class="size-4" /> {{ __('entries.add_item') }}
                        </x-bs-admin::button>
                    </div>
                @endif
            </fieldset>
        @elseif (\App\Modules\Admin\Support\Builder\CategoryPicker::picks($block['type'], $prop))
            @include('admin::livewire.entries.partials.builder.category-picker')
        @elseif (\App\Modules\Admin\Support\Builder\FormPicker::picks($block['type'], $prop))
            @include('admin::livewire.entries.partials.builder.form-picker')
        @elseif (($spec['type'] ?? 'text') === 'html' && ($grouped ?? false))
            {{-- formatted text is never shown as code in the builder's panel (board 27 f.isHtml): one button
                 opens «Soạn thảo» (builder/prose) at this block --}}
            <div class="flex min-w-0 flex-col gap-1.5" wire:key="pv-open-{{ $i }}-{{ $prop }}">
                <span class="text-body font-medium text-text">{{ \App\Modules\Admin\Support\Builder\PropLabel::for($prop) }}</span>
                <div>
                    <button type="button" class="pb-pv-open" x-on:click="openProse({{ \Illuminate\Support\Js::from($i) }}, $el)" data-pv-open="{{ $i }}">
                        <x-bs-admin::icon name="ri-edit-2" class="size-[calc(0.875rem+var(--user-text-boost)*0.5)]" />{{ __('entries.pb.pv_open') }}
                    </button>
                </div>
            </div>
        @else
            @include('admin::livewire.entries.partials.prop-input', ['fieldType' => ($spec['type'] ?? 'text') === 'html' ? 'textarea' : ($spec['type'] ?? 'text'), 'model' => "blocks.$i.props.$prop", 'fieldLabel' => \App\Modules\Admin\Support\Builder\PropLabel::for($prop), 'fieldKey' => $prop, 'value' => $block['props'][$prop] ?? null, 'imageUrls' => $blockImageUrls, 'options' => $spec['options'] ?? [], 'min' => $spec['min'] ?? null, 'max' => $spec['max'] ?? null, 'live' => $block['type'] === 'product_grid' && $prop === 'source'])
        @endif
        @endif
    @endforeach
    @if ($fgChrome)
            </div>
        </div>
    @endif
  @endforeach
</div>
@include('admin::livewire.entries.partials.block-look', ['look' => $looks[$i]])
