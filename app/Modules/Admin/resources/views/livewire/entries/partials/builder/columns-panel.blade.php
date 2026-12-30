{{-- «Nội dung» of a «Bố cục cột» block in the builder's panel (board 27 colPanel). With no part chosen: the
     number of columns, and a card per column listing its parts, each opening its own fields; «Thêm phần tử»
     lists the kinds. With a part chosen: the way back, the fields of its kind only, and its moves. Which part
     is chosen is kept in the browser (itemAt, list `items`); every change goes through the editor
     (EditsColumnsBlock). Every view is drawn and only one shown. Takes $i, $block, $blocks, $schemas,
     $blockImageUrls and $idp from block-form. --}}
@php
    $cpProps = is_array($block['props'] ?? null) ? $block['props'] : [];
    $cpItems = is_array($cpProps['items'] ?? null) ? array_values($cpProps['items']) : [];
    $cpCols = \App\Modules\Admin\Support\Builder\ColumnsParts::count($cpProps);
    $cpView = \App\Modules\Admin\Support\Builder\ColumnsParts::view($cpItems, $cpCols);
    $cpMax = \App\Modules\Theme\Components\SectionProps::COLUMNS_MAX_PARTS;
    $cpTotal = count($cpItems) >= \App\Modules\Theme\Components\SectionProps::COLUMNS_MAX_ITEMS;
    $cpId = ($idp ?? '').'cols-'.$i;
    $cpI = \Illuminate\Support\Js::from($i);
    $cpAt = "itemAt($i, 'items')";
    // the parts of the columns a smaller number would drop, with the new last one's own
    $cpBlocked = [];
    foreach (\App\Modules\Theme\Components\SectionProps::COLUMNS_COUNTS as $cpN) {
        if ((int) $cpN < $cpCols && count(array_merge(...array_slice($cpView, (int) $cpN - 1))) > $cpMax) {
            $cpBlocked[$cpN] = __('entries.pb.col_blocked', ['n' => $cpN, 'max' => $cpMax]);
        }
    }
    $cpKindName = static fn (string $kind): string => __('entries.opt_kind_'.$kind);
    $cpBox = 'inline-flex min-h-11 min-w-0 items-center gap-1.5 rounded border bg-surface px-3 text-start text-body hover:bg-surface-muted disabled:opacity-40';
    $cpBtn = $cpBox.' border-border-input text-text';
    $cpNote = 'm-0 text-caption text-text-muted';
@endphp
<div class="flex min-w-0 flex-col gap-3" wire:key="{{ $cpId }}">
    <div class="flex min-w-0 flex-col gap-3" x-show="{{ $cpAt }} < 0">
        <fieldset class="m-0 flex min-w-0 flex-col gap-1.5 border-0 p-0">
            <legend class="mb-1.5 p-0 text-body font-medium text-text">{{ __('entries.pb.col_count') }}</legend>
            <div class="flex flex-wrap gap-1 rounded-md bg-surface-muted p-1" data-pb-cols="{{ $i }}">
                @foreach (\App\Modules\Theme\Components\SectionProps::COLUMNS_COUNTS as $cpN)
                    <label class="flex min-h-11 min-w-11 flex-1 cursor-pointer items-center justify-center rounded px-2 text-body text-text-muted has-checked:bg-surface has-checked:font-semibold has-checked:text-primary-text has-checked:shadow-sm has-disabled:cursor-default has-disabled:opacity-40 has-focus-visible:outline-2 has-focus-visible:outline-primary-text">
                        <input type="radio" class="sr-only" name="{{ $cpId }}" value="{{ $cpN }}" @checked((int) $cpN === $cpCols) @disabled(isset($cpBlocked[$cpN]))
                               x-bind:checked="String($wire.blocks?.[{{ $i }}]?.props?.cols ?? '2') === '{{ $cpN }}'"
                               x-on:change="colsSet({{ $i }}, '{{ $cpN }}')"
                               @if (isset($cpBlocked[$cpN])) aria-describedby="{{ $cpId }}-why-{{ $cpN }}" @endif>
                        {{ $cpN }}
                    </label>
                @endforeach
            </div>
            <p class="{{ $cpNote }}">{{ __('entries.pb.col_merge_hint') }}</p>
            @foreach ($cpBlocked as $cpN => $cpWhy)
                <p class="{{ $cpNote }} flex items-start gap-1.5" id="{{ $cpId }}-why-{{ $cpN }}"><x-bs-admin::icon name="ri-information" class="size-ic shrink-0" />{{ $cpWhy }}</p>
            @endforeach
        </fieldset>

        @foreach ($cpView as $cpCol => $cpPlaces)
            @php
                $cpFull = count($cpPlaces) >= $cpMax;
                $cpOpen = "colOpen?.i === $i && colOpen?.col === $cpCol";
                $cpHead = $cpId.'-c'.$cpCol;
            @endphp
            <section class="flex min-w-0 flex-col gap-2 rounded-md border border-border bg-surface p-2.5" aria-labelledby="{{ $cpHead }}" wire:key="{{ $cpHead }}" data-pb-col="{{ $i }}.{{ $cpCol }}">
                <h3 class="m-0 text-body font-semibold text-text-strong" id="{{ $cpHead }}">{{ __('entries.pb.col_title', ['n' => $cpCol, 'count' => count($cpPlaces)]) }}</h3>
                @if ($cpPlaces === [])
                    <p class="{{ $cpNote }}">{{ __('entries.pb.col_empty') }}</p>
                @endif
                @foreach ($cpPlaces as $cpN)
                    @php $cpKind = \App\Modules\Admin\Support\Builder\ColumnsParts::kind($cpItems[$cpN]); @endphp
                    <button type="button" class="{{ $cpBox }} w-full border-border text-text" wire:key="{{ $cpHead }}-p{{ $cpN }}" data-pb-colpart="{{ $i }}.{{ $cpN }}" x-on:click="colChoose({{ $i }}, {{ $cpN }})">
                        <x-bs-admin::icon :name="\App\Modules\Admin\Support\Builder\ColumnsParts::glyph($cpKind)" class="size-ic shrink-0 text-text-muted" />
                        <span class="flex min-w-0 flex-1 flex-col">
                            <span class="font-semibold [overflow-wrap:anywhere]">{{ $cpKindName($cpKind) }}</span>
                            <span class="truncate text-caption text-text-muted">{{ \App\Modules\Admin\Support\Builder\ColumnsParts::summary($cpItems[$cpN]) }}</span>
                        </span>
                        <x-bs-admin::icon name="ri-arrow-right-s" class="size-ic shrink-0 text-text-muted" />
                    </button>
                @endforeach
                <button type="button" class="{{ $cpBtn }}" data-pb-coladd="{{ $i }}.{{ $cpCol }}" aria-controls="{{ $cpHead }}-kinds" aria-expanded="false"
                        x-bind:aria-expanded="{{ $cpOpen }} ? 'true' : 'false'" x-on:click="colToggle({{ $i }}, {{ $cpCol }})"
                        @if ($cpFull || $cpTotal) aria-describedby="{{ $cpHead }}-full" @endif @disabled($cpFull || $cpTotal)>
                    <x-bs-admin::icon name="ri-add" class="size-ic shrink-0" />{{ __('entries.pb.col_add') }}
                </button>
                @if ($cpFull)
                    <p class="{{ $cpNote }}" id="{{ $cpHead }}-full">{{ __('entries.pb.col_full', ['max' => $cpMax]) }}</p>
                @elseif ($cpTotal)
                    <p class="{{ $cpNote }}" id="{{ $cpHead }}-full">{{ __('entries.list_full', ['max' => \App\Modules\Theme\Components\SectionProps::COLUMNS_MAX_ITEMS]) }}</p>
                @else
                    <div class="grid grid-cols-[repeat(auto-fill,minmax(110px,1fr))] gap-1.5" id="{{ $cpHead }}-kinds" x-show="{{ $cpOpen }}" style="display: none">
                        @foreach (\App\Modules\Theme\Components\SectionProps::COLUMNS_KINDS as $cpKind)
                            <button type="button" class="{{ $cpBtn }}" x-on:click="colAdd({{ $i }}, {{ $cpCol }}, '{{ $cpKind }}')">
                                <x-bs-admin::icon :name="\App\Modules\Admin\Support\Builder\ColumnsParts::glyph($cpKind)" class="size-ic shrink-0" /><span class="min-w-0 [overflow-wrap:anywhere]">{{ $cpKindName($cpKind) }}</span>
                            </button>
                        @endforeach
                    </div>
                @endif
            </section>
        @endforeach
    </div>

    @foreach ($cpView as $cpCol => $cpPlaces)
        @foreach ($cpPlaces as $cpPlace => $cpN)
            @php
                $cpItem = is_array($cpItems[$cpN]) ? $cpItems[$cpN] : [];
                $cpKind = \App\Modules\Admin\Support\Builder\ColumnsParts::kind($cpItem);
                $cpPart = $cpId.'-p'.$cpN;
                $cpModel = "blocks.$i.props.items.$cpN";
                $cpLeftFull = $cpCol > 1 && count($cpView[$cpCol - 1]) >= $cpMax;
                $cpRightFull = $cpCol < $cpCols && count($cpView[$cpCol + 1]) >= $cpMax;
                $cpMoves = [
                    'up' => ['ri-arrow-up', $cpPlace === 0, false],
                    'down' => ['ri-arrow-down', $cpPlace === count($cpPlaces) - 1, false],
                    'left' => ['ri-arrow-left', $cpCol === 1 || $cpLeftFull, $cpLeftFull],
                    'right' => ['ri-arrow-right', $cpCol === $cpCols || $cpRightFull, $cpRightFull],
                ];
                // [field, control, label, choices]. A picture whose link was set as a button's action (a stored
                // layout may hold one) keeps that control: the action counts before the plain address
                $cpFields = match ($cpKind) {
                    'heading' => [['text', 'text', 'col_f_heading', []], ['level', 'seg', 'col_f_level', \App\Modules\Theme\Components\SectionProps::COLUMNS_LEVELS]],
                    'text' => [['text', 'textarea', 'col_f_text', []]],
                    'button' => [['label', 'text', 'col_f_button', []], ['url', 'url', '', []], ['style', 'seg', 'col_f_style', \App\Modules\Theme\Components\SectionProps::COLUMNS_STYLES]],
                    'image' => [['image', 'image', '', []], ['alt', 'text', 'col_f_alt', []], ['url', is_array($cpItem['url_do'] ?? null) ? 'url' : 'text', 'col_f_picture_link', []]],
                    'icon_box' => [['icon', 'icon', '', []], ['title', 'text', 'col_f_box_title', []], ['text', 'textarea', 'col_f_box_text', []]],
                    'spacer' => [['size', 'seg', 'col_f_size', \App\Modules\Theme\Components\SectionProps::COLUMNS_SIZES]],
                    default => [],
                };
            @endphp
            <div class="flex min-w-0 flex-col gap-3" wire:key="{{ $cpPart }}-{{ $cpKind }}" data-pb-item="{{ $i }}.items.{{ $cpN }}" x-show="{{ $cpAt }} === {{ $cpN }}" style="display: none">
                <button type="button" class="{{ $cpBtn }} self-start" data-pb-colback x-on:click="colBack({{ $i }})">
                    <x-bs-admin::icon name="ri-arrow-left-s" class="size-ic shrink-0" />{{ __('entries.pb.col_back') }}
                </button>
                <h3 class="m-0 text-body font-bold text-text-strong">{{ __('entries.pb.col_part', ['n' => $cpCol, 'kind' => $cpKindName($cpKind)]) }}</h3>
                @foreach ($cpFields as [$cpField, $cpControl, $cpLabel, $cpChoices])
                    @if ($cpControl === 'seg')
                        @php $cpNow = \App\Modules\Theme\Components\SectionProps::choice($cpItem, $cpField, $cpChoices, ['level' => 'h3', 'style' => 'solid', 'size' => 'm'][$cpField]); @endphp
                        <div class="flex min-w-0 flex-col gap-1.5" role="group" aria-labelledby="{{ $cpPart }}-{{ $cpField }}">
                            <span class="text-body font-medium text-text" id="{{ $cpPart }}-{{ $cpField }}">{{ __('entries.pb.'.$cpLabel) }}</span>
                            <div class="seg seg-soft">
                                @foreach ($cpChoices as $cpChoice)
                                    <button type="button" class="min-h-11" x-on:click="colPick({{ $i }}, {{ $cpN }}, '{{ $cpField }}', '{{ $cpChoice }}')" aria-pressed="{{ $cpNow === $cpChoice ? 'true' : 'false' }}">{{ __('entries.opt_'.$cpField.'_'.$cpChoice) }}</button>
                                @endforeach
                            </div>
                        </div>
                    @elseif ($cpControl === 'icon')
                        @include('admin::livewire.entries.partials.builder.icon-field', ['prop' => 'items', 'j' => $cpN, 'item' => $cpItem, 'iconSet' => \App\Modules\Theme\Components\BlockIcons::FEATURES])
                    @else
                        @include('admin::livewire.entries.partials.prop-input', [
                            'fieldType' => $cpControl,
                            'model' => "$cpModel.$cpField",
                            'fieldLabel' => $cpLabel === '' ? \App\Modules\Admin\Support\Builder\PropLabel::for($cpField) : __('entries.pb.'.$cpLabel),
                            'fieldKey' => $cpField,
                            'value' => $cpItem[$cpField] ?? null,
                            'imageUrls' => $blockImageUrls,
                            'options' => [],
                        ])
                    @endif
                @endforeach
                @if ($cpKind === 'divider')
                    <p class="{{ $cpNote }}">{{ __('entries.pb.col_divider') }}</p>
                @endif
                <div class="flex flex-wrap gap-1.5">
                    @foreach ($cpMoves as $cpWay => [$cpGlyph, $cpOff, $cpBeside])
                        <button type="button" class="{{ $cpBtn }}" data-pb-colmove="{{ $cpWay }}" x-on:click="colMove({{ $i }}, {{ $cpN }}, '{{ $cpWay }}')"
                                @if ($cpBeside) aria-describedby="{{ $cpPart }}-side" @endif @disabled($cpOff)>
                            <x-bs-admin::icon :name="$cpGlyph" class="size-ic shrink-0" />{{ __('entries.pb.col_'.$cpWay) }}
                        </button>
                    @endforeach
                    <button type="button" class="{{ $cpBox }} border-current text-danger-text" x-on:click="colDrop({{ $i }}, {{ $cpN }})">
                        <x-bs-admin::icon name="ri-delete-bin" class="size-ic shrink-0" />{{ __('entries.pb.col_remove') }}
                    </button>
                </div>
                @if ($cpLeftFull || $cpRightFull)
                    <p class="{{ $cpNote }}" id="{{ $cpPart }}-side">{{ __('entries.pb.col_side_full', ['max' => $cpMax]) }}</p>
                @endif
            </div>
        @endforeach
    @endforeach
</div>
