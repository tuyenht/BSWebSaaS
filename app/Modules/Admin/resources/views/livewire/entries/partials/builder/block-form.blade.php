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
     panel) the form has two tabs, «Nội dung» and «Trình bày» (the tab stays from block to block:
     inspTab in admin-builder-panel.js), the fields go in board 27's groups (FieldGroups), the choices
     about how the block looks move to «Trình bày» (LookRows), and a list of items with several fields
     shows its items as rows, one opened at a time; the inputs are the same either way. --}}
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
            $fgSpec = is_array($fgSpec) ? $fgSpec : [];
            if (($grouped ?? false)
                ? \App\Modules\Admin\Support\Builder\FieldGroups::onContent($block['type'], (string) $fgProp, $fgSpec)
                : \App\Modules\Admin\Support\Builder\FieldGroups::drawn($block['type'], (string) $fgProp, $fgSpec)) {
                $fgProps[] = (string) $fgProp;
            }
        }
        $fgGroups = [['key' => '', 'label' => '', 'icon' => '', 'props' => $fgProps, 'places' => $fgProps, 'summary' => '']];
    }
@endphp
@if ($grouped ?? false)
<div class="pb-itabs" role="tablist" aria-label="{{ __('entries.pb.panel') }}" x-on:keydown="inspKey($event)">
    @foreach (['content' => ['ri-edit-2', 'entries.pb.tab_content'], 'look' => ['ri-palette', 'entries.look_heading']] as $tabKey => [$tabIcon, $tabLabel])
        <button type="button" role="tab" class="pb-itab" id="pb-itab-{{ $tabKey }}-{{ $i }}" aria-controls="pb-ipane-{{ $tabKey }}-{{ $i }}" data-pb-itab="{{ $tabKey }}"
                aria-selected="{{ $tabKey === 'content' ? 'true' : 'false' }}" x-bind:aria-selected="inspTab === {{ \Illuminate\Support\Js::from($tabKey) }} ? 'true' : 'false'"
                tabindex="{{ $tabKey === 'content' ? 0 : -1 }}" x-bind:tabindex="inspTab === {{ \Illuminate\Support\Js::from($tabKey) }} ? 0 : -1" x-on:click="inspTab = {{ \Illuminate\Support\Js::from($tabKey) }}">
            <x-bs-admin::icon :name="$tabIcon" class="size-[calc(1rem+var(--user-text-boost)*0.5)]" />{{ __($tabLabel) }}
        </button>
    @endforeach
</div>
<div role="tabpanel" id="pb-ipane-content-{{ $i }}" aria-labelledby="pb-itab-content-{{ $i }}" data-pb-pane="content" x-show="inspTab === 'content'">
@endif
{{-- the panel of a columns block draws its parts column by column (builder/columns-panel); the form under a
     block's row keeps the typed fields --}}
@if (($grouped ?? false) && $block['type'] === 'columns')
    @include('admin::livewire.entries.partials.builder.columns-panel')
@else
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
    @if ($fg['key'] === 'show')
        {{-- what each card shows (board 27, «Hiện trên mỗi thẻ»): ticked as the page draws it now --}}
        <div class="pb-cks">
            @foreach (\App\Modules\Admin\Support\Builder\LookRows::ticks($block['type'], $fgSchema, $block['props']) as $tick)
                <button type="button" role="checkbox" class="pb-ck" aria-checked="{{ $tick['on'] ? 'true' : 'false' }}" wire:click="setBlockTick({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($tick['prop']) }}, {{ \Illuminate\Support\Js::from(! $tick['on']) }})">
                    <x-bs-admin::icon :name="$tick['on'] ? 'ri-checkbox-circle-fill' : 'ri-checkbox-blank-circle'" class="size-[calc(1.0625rem+var(--user-text-boost)*0.5)] shrink-0" /><span>{{ $tick['label'] }}</span>
                </button>
            @endforeach
        </div>
    @endif
    @foreach ($fg['key'] === 'show' ? [] : $fg['places'] as $prop)
        @php $spec = is_array($fgSchema[$prop] ?? null) ? $fgSchema[$prop] : []; @endphp
        {{-- an @if, not @continue: Livewire then keeps each field's place, so a field that comes or goes with
             the source never hands its input to the next one --}}
        @if (! \App\Modules\Admin\Support\Builder\FieldGroups::idle($block['type'], $prop, is_array($block['props'] ?? null) ? $block['props'] : []))
        @if (\App\Modules\Admin\Support\Builder\ProductPicker::picks($block['type'], $prop))
            {{-- only a hand-picked grid shows its list (board 27); the saved keys stay under any other source --}}
            @if (\App\Modules\Theme\Components\SectionProps::choice($block['props'] ?? [], 'source', \App\Modules\Theme\Components\SectionProps::PRODUCT_SOURCES) === 'picked')
                @include('admin::livewire.entries.partials.builder.product-picker')
            @endif
        @elseif (\App\Modules\Admin\Support\Builder\EntryPicker::picks($block['type'], $prop))
            @if (\App\Modules\Cms\Components\EntryGridComponent::picked(is_array($block['props'] ?? null) ? $block['props'] : []))
                @include('admin::livewire.entries.partials.builder.entry-picker')
            @endif
        @elseif ($block['type'] === \App\Modules\Admin\Support\Builder\SliderListPicker::TYPE && $prop === 'cat_from')
            @include('admin::livewire.entries.partials.builder.slider-source')
        @elseif ($block['type'] === \App\Modules\Admin\Support\Builder\SliderListPicker::TYPE && $prop === 'cat_menu')
            @include('admin::livewire.entries.partials.builder.menu-picker')
        @elseif ($block['type'] === 'entry_grid' && $prop === 'source')
            @include('admin::livewire.entries.partials.builder.entry-source')
        @elseif (in_array($block['type'], ['entry_grid', 'product_grid'], true) && $prop === 'offset')
            @include('admin::livewire.entries.partials.builder.list-offset')
        @elseif ($block['type'] === 'product_grid' && $prop === 'out_of_stock')
            @include('admin::livewire.entries.partials.builder.list-stock')
        @elseif (\App\Modules\Admin\Support\Builder\FieldGroups::filters($prop, $spec))
            @include('admin::livewire.entries.partials.builder.list-filter')
        @elseif (($spec['type'] ?? 'text') === 'list')
            @php
                $listItems = is_array($block['props'][$prop] ?? null) ? $block['props'][$prop] : [];
                $listMax = is_int($spec['max'] ?? null) ? $spec['max'] : null;
                $listFull = $listMax !== null && count($listItems) >= $listMax;
                // the builder's panel: an item with several fields is a row, opened one at a time (board 27:846)
                $rows = ($grouped ?? false) && is_array($spec['of'] ?? null) && ! isset($spec['of']['type']);
                $rowImage = null;
                foreach ($rows ? $spec['of'] : [] as $ofKey => $ofSpec) {
                    $rowImage ??= is_array($ofSpec) && ($ofSpec['type'] ?? null) === 'image' ? $ofKey : null;
                }
                $isStat = is_array($spec['of'] ?? null) && ! isset($spec['of']['type']) && isset($spec['of']['kind'], $spec['of']['value']);
                $adPhotos = $block['type'] === \App\Modules\Admin\Support\Builder\SliderListPicker::TYPE && $prop === 'ads';
                $listHintId = ($idp ?? '').'lh-'.$i.'-'.$prop;
            @endphp
            <fieldset class="prop-list m-0 flex min-w-0 flex-col gap-2.5 border-0 p-0" wire:key="list-{{ $i }}-{{ $prop }}"@if ($adPhotos) aria-describedby="{{ $listHintId }}"@endif>
                {{-- a group of one list is named after it: the legend is then only read --}}
                <legend @class(['mb-1 p-0 text-body font-semibold text-text-strong', 'sr-only' => $fgChrome && $fg['key'] === 'list' && count($fg['props']) === 1])>{{ \App\Modules\Admin\Support\Builder\PropLabel::for($prop, $block['type']) }}</legend>
                @if ($rows)
                    <div x-show="itemAt({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }}) >= 0" style="display: none">
                        <button type="button" class="pb-ib" x-on:click="itemsAll({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }})">
                            <x-bs-admin::icon name="ri-arrow-left" class="size-[calc(0.875rem+var(--user-text-boost)*0.5)]" />{{ __('entries.pb.all_items') }}
                        </button>
                    </div>
                @endif
                @foreach ($listItems as $j => $item)
                    @php
                        $itemName = '';
                        foreach ($rows ? ['label', 'title', 'name', 'q', 'heading', 'caption'] : ['label', 'title', 'name', 'q'] as $nameKey) {
                            if (is_array($item) && is_string($item[$nameKey] ?? null) && trim($item[$nameKey]) !== '') {
                                $itemName = trim($item[$nameKey]);
                                break;
                            }
                        }
                        $itemHead = $itemName !== '' ? $itemName : __('entries.item_n', ['n' => $j + 1]);
                        $stat = $isStat && is_array($item) ? \App\Modules\Admin\Support\Builder\StatItemForm::describe($item) : null;
                    @endphp
                    <div class="prop-list__item flex min-w-0 flex-col gap-3 rounded-md border border-border bg-surface p-3" wire:key="item-{{ $i }}-{{ $prop }}-{{ $j }}" data-pb-item="{{ $i }}.{{ $prop }}.{{ $j }}"@if ($rows) x-show="[-1, {{ \Illuminate\Support\Js::from((int) $j) }}].includes(itemAt({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }}))"@endif>
                      @if ($rows)
                        @php
                            $rowId = "pb-it-$i-$prop-$j";
                            $rowUrl = $rowImage !== null && is_array($item) && is_int($item[$rowImage] ?? null) ? ($blockImageUrls[$item[$rowImage]] ?? null) : null;
                        @endphp
                        <div class="pb-it">
                            <button type="button" class="pb-it__o" data-pb-itb="open" aria-expanded="false" aria-controls="{{ $rowId }}" x-bind:aria-expanded="itemAt({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }}) === {{ \Illuminate\Support\Js::from((int) $j) }} ? 'true' : 'false'" x-on:click="itemOpen({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }}, {{ \Illuminate\Support\Js::from((int) $j) }})">
                                <span class="pb-it__no" aria-hidden="true">{{ $j + 1 }}</span>
                                @if ($rowUrl)
                                    <img src="{{ $rowUrl }}" alt="" class="pb-it__pic" loading="lazy">
                                @elseif ($rowImage !== null)
                                    <span class="pb-it__pic" aria-hidden="true"><x-bs-admin::icon name="ri-image" class="size-ic" /></span>
                                @endif
                                <span class="pb-it__n">{{ $itemHead }}</span>
                            </button>
                            <span class="pb-it__acts">
                                <button type="button" class="pb-it__b" data-pb-itb="up" x-on:click="itemMove({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }}, {{ \Illuminate\Support\Js::from((int) $j) }}, -1)" aria-label="{{ __('entries.move_up') }}: {{ $itemHead }}" title="{{ __('entries.move_up') }}" @disabled($j === 0)>
                                    <x-bs-admin::icon name="ri-arrow-up" class="size-ic" />
                                </button>
                                <button type="button" class="pb-it__b" data-pb-itb="down" x-on:click="itemMove({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }}, {{ \Illuminate\Support\Js::from((int) $j) }}, 1)" aria-label="{{ __('entries.move_down') }}: {{ $itemHead }}" title="{{ __('entries.move_down') }}" @disabled($j === count($listItems) - 1)>
                                    <x-bs-admin::icon name="ri-arrow-down" class="size-ic" />
                                </button>
                                <button type="button" class="pb-it__b pb-it__b--del" data-pb-itb="del" x-on:click="itemDrop({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }}, {{ \Illuminate\Support\Js::from((int) $j) }})" aria-label="{{ __('entries.remove_item') }}: {{ $itemHead }}" title="{{ __('entries.remove_item') }}">
                                    <x-bs-admin::icon name="ri-close" class="size-ic" />
                                </button>
                            </span>
                        </div>
                        <div class="flex min-w-0 flex-col gap-3" id="{{ $rowId }}" x-show="itemAt({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }}) === {{ \Illuminate\Support\Js::from((int) $j) }}" style="display: none">
                      @else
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
                      @endif
                        @if (isset($spec['of']['type']))
                            @include('admin::livewire.entries.partials.prop-input', ['fieldType' => $spec['of']['type'], 'model' => "blocks.$i.props.$prop.$j", 'fieldLabel' => \App\Modules\Admin\Support\Builder\PropLabel::for($prop), 'fieldKey' => $prop, 'value' => $item, 'imageUrls' => $blockImageUrls, 'options' => $spec['of']['options'] ?? []])
                        @else
                            {{-- of a list with several kinds of items, only what this one's kind draws; another kind chosen draws its own --}}
                            @foreach (\App\Modules\Theme\Components\ItemFields::of($spec, is_array($item) ? $item : []) as $field => $fieldSpec)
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
                                    'live' => $stat !== null ? ['kind' => 'live', 'value' => 'blur'][$field] ?? false : $field === ($spec['uses'][0] ?? null),
                                    'hint' => $stat !== null && $field === 'value' ? $stat['hint'] : ($stat !== null && $field === 'suffix' ? __('entries.stat_hint_suffix') : ''),
                                    'hintWarn' => $stat !== null && $field === 'value' && $stat['warn'],
                                    'maxlength' => $stat !== null && $field === 'suffix' ? 8 : null,
                                    'min' => $fieldSpec['min'] ?? null,
                                    'max' => $fieldSpec['max'] ?? null,
                                    // an advertising photo's link is what a press on the photo opens, not a button's
                                    'btnTitle' => $adPhotos && $field === 'url' ? __('entries.pb.slider_ad_opens') : null,
                                ])
                            @endforeach
                        @endif
                      @if ($rows)
                        </div>
                      @endif
                    </div>
                @endforeach
                @if ($listFull)
                    <p class="m-0 text-caption text-text-muted">{{ __('entries.list_full', ['max' => $listMax]) }}</p>
                @elseif ($rows)
                    <div x-show="itemAt({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }}) < 0">
                        <x-bs-admin::button variant="outline" color="secondary" size="sm" x-on:click="itemAdd({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }})" data-pb-item-add="{{ $i }}.{{ $prop }}">
                            <x-bs-admin::icon name="ri-add" class="size-4" /> {{ __('entries.add_item') }}
                        </x-bs-admin::button>
                    </div>
                @else
                    <div>
                        <x-bs-admin::button variant="outline" color="secondary" size="sm" wire:click="addItem({{ \Illuminate\Support\Js::from($i) }}, {{ \Illuminate\Support\Js::from($prop) }})">
                            <x-bs-admin::icon name="ri-add" class="size-4" /> {{ __('entries.add_item') }}
                        </x-bs-admin::button>
                    </div>
                @endif
                @if ($adPhotos)
                    <p id="{{ $listHintId }}" class="m-0 text-caption text-text-muted">{{ __('entries.pb.hint_slider_ads') }}</p>
                @endif
            </fieldset>
        @elseif (\App\Modules\Admin\Support\Builder\CategoryPicker::picks($block['type'], $prop))
            @include('admin::livewire.entries.partials.builder.category-picker')
        @elseif (\App\Modules\Admin\Support\Builder\FormPicker::picks($block['type'], $prop))
            @include('admin::livewire.entries.partials.builder.form-picker')
        @elseif (($spec['type'] ?? 'text') === 'html')
            {{-- formatted text is never shown as code: one writing area, with «Soạn thảo» one press away in the panel --}}
            @include('admin::livewire.entries.partials.text-area', ['large' => $grouped ?? false])
        @else
            @php
                // the title over the slider's list: sent when left, so its advice comes and goes with the words
                $listTitle = $block['type'] === \App\Modules\Admin\Support\Builder\SliderListPicker::TYPE && $prop === 'cat_title';
            @endphp
            @include('admin::livewire.entries.partials.prop-input', ['fieldType' => $spec['type'] ?? 'text', 'model' => "blocks.$i.props.$prop", 'fieldLabel' => \App\Modules\Admin\Support\Builder\PropLabel::for($prop), 'fieldKey' => $prop, 'value' => $block['props'][$prop] ?? null, 'imageUrls' => $blockImageUrls,
                // a website that shows no price has no order by price to offer; a saved one stays, to be changed
                'options' => $block['type'] === 'product_grid' && $prop === 'sort' && ! app(\App\Modules\Catalog\Support\CatalogMode::class)->showsPrice()
                    ? array_values(array_diff($spec['options'] ?? [], array_diff(\App\Modules\Theme\Components\SectionProps::PRICE_SORTS, [$block['props'][$prop] ?? null])))
                    : $spec['options'] ?? [],
                'min' => $spec['min'] ?? null, 'max' => $spec['max'] ?? null, 'live' => $listTitle ? 'blur' : in_array($block['type'], ['entry_grid', 'product_grid'], true) && in_array($prop, ['source', 'sort'], true),
                // board 27: what the chosen source of a product grid puts in the list; sorted oldest first, a
                // new product comes last and may find no room; another order, what it puts first
                'hint' => $listTitle && trim(\App\Modules\Shared\Support\Cast::string($block['props'][$prop] ?? '')) === '' ? __('entries.pb.hint_slider_title') : (($grouped ?? false) && $block['type'] === 'product_grid' && $prop === 'source'
                    ? __('entries.pb.src_hint_'.\App\Modules\Theme\Components\SectionProps::choice($block['props'] ?? [], 'source', \App\Modules\Theme\Components\SectionProps::PRODUCT_SOURCES)
                        .(\App\Modules\Theme\Components\SectionProps::choice($block['props'] ?? [], 'source', \App\Modules\Theme\Components\SectionProps::PRODUCT_SOURCES) === 'picked' ? '' : match (\App\Modules\Theme\Components\SectionProps::choice($block['props'] ?? [], 'sort', \App\Modules\Theme\Components\SectionProps::PRODUCT_SORTS)) {
                            'oldest' => '_oldest',
                            'price_asc', 'price_desc' => match (true) {
                                ! app(\App\Modules\Catalog\Support\CatalogMode::class)->showsPrice() => '',
                                \App\Modules\Catalog\Components\ProductGridComponent::soldOut($block['props'] ?? []) === 'last' => '_price_last',
                                default => '_price',
                            },
                            'featured' => '_featured',
                            'title' => '_title',
                            default => '',
                        }))
                        // an order by price says where they stand in its own sentence
                        .(\App\Modules\Catalog\Components\ProductGridComponent::soldOut($block['props'] ?? []) === 'last'
                            && ! in_array($block['props']['sort'] ?? null, \App\Modules\Theme\Components\SectionProps::PRICE_SORTS, true)
                            ? ' '.__('entries.pb.src_hint_out_of_stock_last') : '')
                    : '')])
            @if ($block['type'] === 'about' && $prop === 'image_url' && ! in_array($block['props'][$prop] ?? null, [null, '', 0], true))
                @include('admin::livewire.entries.partials.builder.picture-frame')
            @endif
        @endif
        @endif
    @endforeach
    @if ($fgChrome)
            </div>
        </div>
    @endif
  @endforeach
  @if (($grouped ?? false) && $block['type'] === 'branches')
      <p class="m-0 text-caption text-text-muted">{{ __('entries.pb.branches_from') }}</p>
  @endif
</div>
@endif
@if ($grouped ?? false)
</div>
<div role="tabpanel" id="pb-ipane-look-{{ $i }}" aria-labelledby="pb-itab-look-{{ $i }}" data-pb-pane="look" x-show="inspTab === 'look'" style="display: none">
    @include('admin::livewire.entries.partials.block-look', ['look' => $looks[$i]])
</div>
@else
@include('admin::livewire.entries.partials.block-look', ['look' => $looks[$i]])
@endif
