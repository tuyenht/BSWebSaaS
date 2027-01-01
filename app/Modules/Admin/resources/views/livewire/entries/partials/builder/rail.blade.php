{{-- The builder's left panel (board 27:470-537): «Thêm Khối» — the hint, «Mẫu trang dựng sẵn» (opens the
     template dialog, builder/templates), «Khối dùng chung» (opens «Chèn khối dùng chung», for a host that offers it), then every kind by group with a search that ignores
     Vietnamese marks; a click adds the block at the end of the page and selects it — and «Bố cục»: one
     row per block, its whole name shown, a click selects it (its form opens on the right); the chosen row has «Lên» / «Xuống» / «Xóa»
     on a line under its name. Written text (a post's document) is one row that is not selected: it is
     written in the editor's «Soạn thảo». A drawer at 1023px and below. Takes $blocks, $kinds,
     $availableTypes, $sharedPicker, $refs, $prose, $proseBlank, $askDelete, $localeLabel and $unit. --}}
@php
    $groups = \App\Modules\Admin\Support\BlockKinds::groups($availableTypes);
    $libIcon = 'size-[calc(1.0625rem+var(--user-text-boost)*0.5)]';
    $miniGlyph = 'size-[calc(0.9375rem+var(--user-text-boost)*0.5)]';
    $last = count($blocks) - 1;
@endphp
<div class="pb-left" id="pb-left" role="complementary" aria-label="{{ __('entries.pb.rail') }}">
    <div class="pb-tabs">
        <span class="pb-dclose">
            <button type="button" class="pb-ib pb-ib--sq border-0" x-ref="leftClose" x-on:click="closeDrawer()" title="{{ __('entries.pb.close_panel') }}" aria-label="{{ __('entries.pb.close_panel') }}">
                <x-bs-admin::icon name="ri-close" class="size-5" />
            </button>
        </span>
        <div role="tablist" class="contents" aria-label="{{ __('entries.pb.rail') }}">
            <button type="button" role="tab" class="pb-tab" id="pb-tab-lib" x-ref="tabLib" aria-controls="pb-pane-lib"
                    x-on:click="tab = 'lib'" x-bind:aria-selected="tab === 'lib' ? 'true' : 'false'" aria-selected="true" x-bind:tabindex="tab === 'lib' ? 0 : -1"
                    x-on:keydown.right.prevent="tab = 'outline'; $nextTick(() => $refs.tabOutline.focus())" x-on:keydown.left.prevent="tab = 'outline'; $nextTick(() => $refs.tabOutline.focus())">
                <x-bs-admin::icon name="ri-add-box" :class="$miniGlyph" />{{ __('entries.pb.tab_lib') }}
            </button>
            <button type="button" role="tab" class="pb-tab" id="pb-tab-outline" x-ref="tabOutline" aria-controls="pb-pane-outline"
                    x-on:click="tab = 'outline'" x-bind:aria-selected="tab === 'outline' ? 'true' : 'false'" aria-selected="false" x-bind:tabindex="tab === 'outline' ? 0 : -1" tabindex="-1"
                    x-on:keydown.right.prevent="tab = 'lib'; $nextTick(() => $refs.tabLib.focus())" x-on:keydown.left.prevent="tab = 'lib'; $nextTick(() => $refs.tabLib.focus())">
                <x-bs-admin::icon name="ri-node-tree" :class="$miniGlyph" />{{ __('entries.pb.tab_outline') }}
                @if (($preflight['badge'] ?? null) !== null)
                    {{-- errors before publishing, else items to look at (board 27 `pfBadge`) --}}
                    <span class="pb-pf-badge" data-pf-badge="{{ $preflight['badge']['err'] ? 'err' : 'warn' }}" role="img" aria-label="{{ $preflight['badge']['label'] }}" title="{{ __('entries.pf.badge_view', ['label' => $preflight['badge']['label']]) }}">{{ $preflight['badge']['n'] }}</span>
                @endif
            </button>
        </div>
    </div>

    <div class="pb-sc px-3 pt-2.5 pb-4" id="pb-pane-lib" role="tabpanel" aria-labelledby="pb-tab-lib" x-show="tab === 'lib'">
        <p class="pb-hint">{{ __('entries.pb.lib_hint') }}</p>
        <button type="button" class="pb-lib pb-lib--tpl" x-on:click="$dispatch('bs-tpl-pick')" data-tpl-open>
            <span class="pb-lib__ic" aria-hidden="true"><x-bs-admin::icon name="ri-layout-grid" :class="$libIcon" /></span>
            <span class="pb-lib__tx"><span class="pb-lib__n">{{ __('entries.pb.tpl_card') }}</span><span class="pb-lib__d">{{ __('entries.pb.tpl_card_d') }}</span></span>
        </button>
        <button type="button" class="pb-lib pb-lib--ref mb-2.5" x-on:click="$dispatch('bs-ins-pick', { at: null })" data-ready-open>
            <span class="pb-lib__ic bg-[color-mix(in_srgb,var(--color-primary-text)_12%,var(--color-surface))] text-primary-text" aria-hidden="true"><x-bs-admin::icon name="ri-layout-masonry" :class="$libIcon" /></span>
            <span class="pb-lib__tx"><span class="pb-lib__n text-primary-text">{{ __('entries.pb.ready_card') }}</span><span class="pb-lib__d">{{ __('entries.pb.ready_card_d') }}</span></span>
        </button>
        @if ($sharedPicker ?? null)
            <button type="button" class="pb-lib pb-lib--ref mb-2.5" x-on:click="$dispatch('bs-ref-pick')" data-ref-open="rail">
                <span class="pb-lib__ic bg-[color-mix(in_srgb,var(--color-primary-text)_12%,var(--color-surface))] text-primary-text" aria-hidden="true"><x-bs-admin::icon name="ri-stack" :class="$libIcon" /></span>
                <span class="pb-lib__tx"><span class="pb-lib__n text-primary-text">{{ __('entries.block.reusable_ref') }}</span><span class="pb-lib__d">{{ __('entries.ref.add_hint') }}</span></span>
            </button>
        @endif
        @if ($hasClip)
            {{-- «Dán khối đã sao chép» (board 27:492-495): only while this member has a block copied on this
                 website (kept on the server, 24 hours); the block goes at the end of the page, chosen --}}
            <button type="button" class="pb-lib pb-lib--clip" x-on:click="paste()" x-bind:disabled="busy" data-pb-paste>
                <span class="pb-lib__ic" aria-hidden="true"><x-bs-admin::icon name="ri-clipboard" :class="$libIcon" /></span>
                <span class="pb-lib__tx"><span class="pb-lib__n">{{ __('entries.pb.paste') }}</span><span class="pb-lib__d pb-lib__d--one">{{ $clipName }}</span></span>
            </button>
        @endif
        <p class="pb-div" aria-hidden="true">{{ __('entries.pb.each') }}</p>
        <label class="pb-search">
            <x-bs-admin::icon name="ri-search" class="size-4 shrink-0 text-text-muted" />
            <span class="sr-only">{{ __('entries.pb.search_label') }}</span>
            <input type="search" class="field border-0 bg-transparent" x-model="q" placeholder="{{ __('entries.pb.search') }}" autocomplete="off" x-on:keydown.escape.stop="q = ''">
        </label>
        <div class="flex flex-col gap-2">
            @foreach ($groups as $group)
                <div x-data="{ fold: false }" x-show="hits(@js($group['types'])) > 0">
                    <button type="button" class="pb-libgrp" x-on:click="fold = ! fold" x-bind:aria-expanded="fold ? 'false' : 'true'" aria-expanded="true" aria-controls="pb-grp-{{ $group['key'] }}">
                        <span>{{ $group['label'] }}</span>
                        <span class="pb-libgrp__n">· <span x-text="hits(@js($group['types']))">{{ count($group['types']) }}</span></span>
                        <x-bs-admin::icon name="ri-arrow-down-s" class="ms-auto size-4 shrink-0 transition-transform" x-bind:class="fold && '-rotate-90'" />
                    </button>
                    <ul class="pb-items" id="pb-grp-{{ $group['key'] }}" x-show="! fold">
                        @foreach ($group['types'] as $type)
                            @php $kind = $kinds[$type] ?? \App\Modules\Admin\Support\BlockKinds::of($type); @endphp
                            <li x-show="hit('{{ $type }}')">
                                <button type="button" class="pb-lib" x-on:click="add('{{ $type }}')" x-bind:disabled="busy">
                                    <span class="pb-lib__ic {{ $kind['tint'] }}" aria-hidden="true"><x-bs-admin::icon :name="$kind['icon']" :class="$libIcon" /></span>
                                    <span class="pb-lib__tx"><span class="pb-lib__n">{{ $kind['label'] }}</span><span class="pb-lib__d">{{ \App\Modules\Admin\Support\BlockKinds::hint($type) }}</span></span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
            <p class="pb-hint text-center" role="status" x-show="q.trim() !== '' && hits(@js($availableTypes)) === 0" style="display: none"
               x-text="say('search_none', { q: q.trim() })"></p>
        </div>
    </div>

    <div class="pb-sc px-2.5 pt-2.5 pb-4" id="pb-pane-outline" role="tabpanel" aria-labelledby="pb-tab-outline" x-show="tab === 'outline'" style="display: none">
        @if ($preflight !== null)
            {{-- «Kiểm tra trước khi đăng» (board 27): ready, or the errors that stop publishing and the items to
                 look at; an item chooses its block, in another language opens that language's builder on it --}}
            <section class="pb-pf" data-pf="{{ $preflight['state'] }}" aria-label="{{ __('entries.pf.section') }}">
                <div class="pb-pf__h">
                    <x-bs-admin::icon :name="['ok' => 'ri-checkbox-circle-fill', 'err' => 'ri-error-warning-fill', 'warn' => 'ri-alert'][$preflight['state']]" class="pb-pf__ic size-[calc(1rem+var(--user-text-boost)*0.5)] shrink-0" />
                    <span>{{ $preflight['title'] }}</span>
                </div>
                @if (($builder['main']['live'] ?? false) && $preflight['ask'] > 0)
                    {{-- while the bar's button reads «Vẫn đăng» (board 27 `pfArm`). The button is described by the one
                         sentence that holds: a reader takes every word of a part named while it is out of sight --}}
                    <p class="pb-pf__arm" x-show="armed" style="display: none">
                        <span id="pb-pf-arm" x-show="! paused">{{ __($preflight['soft'] ? 'entries.pb.arm_note_err' : 'entries.pb.arm_note', ['what' => $preflight['what'], 'button' => $builder['main']['label']]) }}</span>
                        <span id="pb-pf-held" x-show="paused" style="display: none"><x-bs-admin::icon name="ri-pause-circle" class="me-1 inline-block size-[calc(0.875rem+var(--user-text-boost)*0.5)] align-[-0.15em]" />{{ __('entries.pb.arm_held', ['what' => $preflight['what']]) }}</span>
                    </p>
                @endif
                @if ($preflight['items'] !== [])
                    {{-- the browser keeps the list it has (wire:ignore) while its key stays the same: an answer that
                         changes no item sends the empty list --}}
                    <ul class="pb-pf__l" wire:key="pb-pf-{{ $preflight['print'] }}" wire:ignore>
                        @foreach ($preflight['shown'] ? [] : $preflight['items'] as $n => $item)
                            @php
                                $pfIcon = $item['err'] ? 'ri-error-warning' : 'ri-alert';
                                $pfLine = '<span class="pb-pf__t">'.e($item['tag']).'</span> — '.e($item['text']);
                            @endphp
                            <li wire:key="pb-pf-{{ $n }}" data-pf-item="{{ $item['err'] ? 'err' : 'warn' }}">
                                @if ($item['pick'] !== null)
                                    <button type="button" class="pb-pf__i" x-on:click="pfGo({{ $item['pick'] }}{{ $item['at'] !== null ? ', '.\Illuminate\Support\Js::from($item['at']) : '' }})"><x-bs-admin::icon :name="$pfIcon" class="pb-pf__ii size-4 shrink-0" /><span>{!! $pfLine !!}</span></button>
                                @elseif ($item['href'] !== null)
                                    <a href="{{ $item['href'] }}" class="pb-pf__i" wire:navigate><x-bs-admin::icon :name="$pfIcon" class="pb-pf__ii size-4 shrink-0" /><span>{!! $pfLine !!}</span></a>
                                @else
                                    <div class="pb-pf__i"><x-bs-admin::icon :name="$pfIcon" class="pb-pf__ii size-4 shrink-0" /><span>{!! $pfLine !!}</span></div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endif
        @if ($prose)
            @if ($proseBlank)
                <p class="pb-hint p-4 text-center">{{ __('entries.pb.outline_empty') }}</p>
            @else
                <ol class="pb-rows">
                    {{-- a row that is never chosen: its one button is always there, after the name --}}
                    <li class="pb-row pb-row--one">
                        <span class="pb-row__b cursor-default">
                            <x-bs-admin::icon name="ri-text-block" class="size-4 shrink-0 text-warning-text" />
                            <span>{{ __('entries.ed.builder_prose_label') }}</span>
                        </span>
                        <span class="pb-act">
                            <button type="button" class="pb-mini pb-mini--del" x-bind:disabled="busy" title="{{ __('entries.pb.remove') }}" aria-label="{{ __('entries.pb.remove') }}: {{ __('entries.ed.builder_prose_label') }}"
                                    x-on:click="{{ $askDelete(__('entries.ed.del_prose_text', ['lang' => $localeLabel])) }}.then(ok => ok && $wire.clearProse())">
                                <x-bs-admin::icon name="ri-delete-bin" :class="$miniGlyph" />
                            </button>
                        </span>
                    </li>
                </ol>
            @endif
        @elseif ($blocks === [])
            <p class="pb-hint p-4 text-center">{{ __('entries.pb.outline_empty') }}</p>
        @else
            {{-- a row dragged by its handle (board 27:524) goes where it is dropped: one call (sorted, the same
                 busy guard as the buttons); the gap it leaves while dragged says «Thả vào đây» (the drop gap is
                 the dragged row's own, its words drawn by CSS). While a row is dragged a slot after the last row
                 takes it to the end, «Thả vào cuối trang» once it would go there (27:538-541); only rows are
                 sorted (draggable), so the slot never moves. «Lên» / «Xuống» and the keys do the same without
                 dragging. Each row's key is its place as text: the sort plugin skips a key that is 0 as no key. --}}
            <ol class="pb-rows" x-sort.ghost="sorted($item, $position)" x-sort:config="{ draggable: '.pb-row' }" x-on:click.capture="again($event)" x-on:pointerdown.capture="held($event)" x-on:mousedown.capture="held($event)" x-on:touchstart.capture="held($event)">
                @foreach ($blocks as $i => $block)
                    @php
                        $i = (int) $i;
                        $kind = $kinds[$block['type']] ?? \App\Modules\Admin\Support\BlockKinds::of($block['type']);
                        $rowName = $pbNames[$i] ?? $kind['label'];
                    @endphp
                    <li class="pb-row" wire:key="pb-row-{{ $i }}" x-sort:item="'{{ $i }}'" x-bind:data-on="sel === {{ $i }}" data-drop="{{ __('entries.pb.drop_here') }}">
                        {{-- named where a screen reader (by touch too) reads it; the tip for a mouse --}}
                        <span class="pb-row__h hit-area" x-sort:handle role="img" aria-label="{{ __('entries.pb.drag') }}" title="{{ __('entries.pb.drag') }}">
                            <x-bs-admin::icon name="ri-draggable" class="size-[calc(0.8125rem+var(--user-text-boost)*0.5)]" />
                        </span>
                        <button type="button" class="pb-row__b" data-pb-pick="{{ $i }}" x-on:click="pick({{ $i }})" x-bind:aria-pressed="sel === {{ $i }} ? 'true' : 'false'" aria-pressed="false"
                                aria-label="{{ __('entries.pb.pick', ['name' => $rowName]) }}{{ \App\Modules\Theme\Components\HiddenBlocks::is($block) ? ' · '.__('entries.pb.hidden_mark') : '' }}">
                            <x-bs-admin::icon :name="$kind['icon']" class="size-[calc(0.9375rem+var(--user-text-boost)*0.5)] shrink-0 {{ \Illuminate\Support\Str::after($kind['tint'], ' ') }}" />
                            <span>{{ $rowName }}</span>
                            @if (\App\Modules\Theme\Components\HiddenBlocks::is($block))
                                <span class="pb-row__off" title="{{ __('entries.pb.hidden_mark') }}" data-pb-off="{{ $i }}"><x-bs-admin::icon name="ri-eye-off" class="size-[calc(0.75rem+var(--user-text-boost)*0.5)]" /></span>
                            @endif
                        </button>
                        <span class="pb-act">
                            <button type="button" class="pb-mini" data-pb-dup="{{ $i }}" x-on:click="dup({{ $i }})" x-bind:disabled="busy"
                                    title="{{ __('entries.pb.dup') }}" aria-label="{{ __('entries.pb.dup') }}: {{ $rowName }}">
                                <x-bs-admin::icon name="ri-file-copy" :class="$miniGlyph" />
                            </button>
                            <button type="button" class="pb-mini" data-pb-move="{{ $i }}:-1" x-on:click="move({{ $i }}, -1)" @disabled($i === 0) x-bind:disabled="moveOff({{ $i }}) || {{ $i === 0 ? 'true' : 'false' }}"
                                    title="{{ __('entries.pb.up') }}" aria-label="{{ __('entries.pb.up') }}: {{ $rowName }}">
                                <x-bs-admin::icon name="ri-arrow-up" :class="$miniGlyph" />
                            </button>
                            <button type="button" class="pb-mini" data-pb-move="{{ $i }}:1" x-on:click="move({{ $i }}, 1)" @disabled($i === $last) x-bind:disabled="moveOff({{ $i }}) || {{ $i === $last ? 'true' : 'false' }}"
                                    title="{{ __('entries.pb.down') }}" aria-label="{{ __('entries.pb.down') }}: {{ $rowName }}">
                                <x-bs-admin::icon name="ri-arrow-down" :class="$miniGlyph" />
                            </button>
                            <button type="button" class="pb-mini pb-mini--del" data-pb-del="{{ $i }}" x-bind:disabled="busy" title="{{ __('entries.pb.remove') }}" aria-label="{{ __('entries.pb.remove') }}: {{ $rowName }}"
                                    x-on:click="remove({{ $i }})">
                                <x-bs-admin::icon name="ri-delete-bin" :class="$miniGlyph" />
                            </button>
                        </span>
                        @php $parts = \App\Modules\Admin\Support\Builder\OutlineParts::of($block, $schemas[$block['type']] ?? []); @endphp
                        @if ($parts !== [])
                            {{-- the block's parts (board 27:574-576): a press chooses the block and shows the part's
                                 field in the panel; not there while a row is dragged --}}
                            <ul class="pb-kids">
                                @foreach ($parts as $part)
                                    <li>
                                        {{-- a part of a columns block is chosen as the panel's own list chooses it --}}
                                        <button type="button" class="pb-kid" data-pb-part="{{ $i }}.{{ $part['prop'] }}" aria-label="{{ __('entries.pb.part_of', ['part' => $part['label'], 'name' => $rowName]) }}"
                                                @if (isset($part['item']))
                                                    x-on:click="colPart({{ $i }}, {{ $part['item'] }})" x-bind:aria-pressed="sel === {{ $i }} && itemAt({{ $i }}, 'items') === {{ $part['item'] }} ? 'true' : 'false'"
                                                @else
                                                    x-on:click="part({{ $i }}, '{{ $part['prop'] }}')" x-bind:aria-pressed="sub !== null && sub.i === {{ $i }} && sub.prop === '{{ $part['prop'] }}' ? 'true' : 'false'"
                                                @endif
                                                aria-pressed="false">
                                            <x-bs-admin::icon :name="$part['icon']" class="size-[calc(0.8125rem+var(--user-text-boost)*0.5)] shrink-0 opacity-75" /><span>{{ $part['label'] }}</span>
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </li>
                    @if ($loop->last)
                        <li class="pb-rows__end" wire:key="pb-rows-end" aria-hidden="true"><span>{{ __('entries.pb.drop_end') }}</span></li>
                    @endif
                @endforeach
            </ol>
        @endif
    </div>
</div>
