{{-- «Soạn thảo» (board 27, PROSE VIEW): the builder's middle column while it is open, in place of the page.
     Opened by «Soạn thảo» on the top bar (builder/toolbar), closed by its «Trình dựng»; or opened by «Mở
     khung lớn» on a text's writing area in the panel (text-area), closed by «Quay lại bố cục», which
     shows in that case only (board 27 blockCtx). The page's blocks in their order: each formatted-text block («Văn bản có định dạng»), and the
     text of each «Giới thiệu» and «Văn bản» (the panel's own bar and link row, text-bar and text-foot, and
     «Về Trình dựng», back to that text in the panel), a card with its formatting bar (Đậm · Nghiêng · Gạch chân | Tiêu đề 2 · Tiêu đề 3 · Đoạn văn | Danh sách ·
     Danh sách số · Trích dẫn · Chèn link · Xóa định dạng | Xóa khối) over its writing area; any other block
     a card that goes back to the builder with that block chosen. With no formatted text: «Chưa có nội dung
     văn bản» and «Thêm đoạn văn bản». The writing areas are the shared writing frame's engine (Jodit, its
     own bar off: proseAreas in admin-rich-editor.js), mounted by bsBuilder; leaving one puts its HTML into
     the hidden field beside it (deferred wire:model, as <x-bs-admin::rich-editor> does; a redraw leaves its
     value alone), and the server
     cleans it on every save (SanitizedPageBody). A written body (the page is its text alone) is the one
     card of `bodyHtml`. Drawn only while the builder is open. Takes $blocks, $kinds, $prose, $proseBlank,
     $proseHead, $bodyHtml, $pbNames, $pbIcons, $askDelete, $localeLabel and $builderOpen. --}}
@php
    $pvCards = [];
    if ($builderOpen) {
        if ($prose) {
            if ($proseHead !== null) {
                $pvCards[] = ['rich' => false, 'i' => 0, 'key' => 'head'];
            }
            if (! $proseBlank) {
                $pvCards[] = ['rich' => true, 'i' => $proseHead !== null ? 1 : 0, 'key' => 'body', 'model' => 'bodyHtml', 'html' => (string) $bodyHtml];
            }
        } else {
            foreach ($blocks as $pvI => $pvBlock) {
                $pvI = (int) $pvI;
                $pvKey = $pvI.'-'.(is_string($pvBlock['id'] ?? null) ? $pvBlock['id'] : '');
                $pvSimple = \App\Modules\Theme\Components\SectionText::has($pvBlock['type']);
                if ($pvSimple || $pvBlock['type'] === \App\Modules\Admin\Support\EntryProseBody::TYPE) {
                    $pvHtml = $pvBlock['props']['html'] ?? '';
                    $pvCards[] = ['rich' => true, 'i' => $pvI, 'key' => $pvKey, 'simple' => $pvSimple, 'model' => "blocks.$pvI.props.html", 'html' => is_string($pvHtml) ? $pvHtml : ''];
                } else {
                    $pvCards[] = ['rich' => false, 'i' => $pvI, 'key' => $pvKey];
                }
            }
        }
    }
    $pvRich = count(array_filter($pvCards, fn (array $c): bool => $c['rich']));
    $pvLabel = \App\Modules\Admin\Support\BlockKinds::of(\App\Modules\Admin\Support\EntryProseBody::TYPE)['label'];
    $pvGlyph = 'size-[calc(1rem+var(--user-text-boost)*0.5)]';
    // the bar's buttons in the board's order; null is a divider
    $pvTools = [
        ['bold', __('entries.pb.pv_bold'), 'B', null], ['italic', __('entries.pb.pv_italic'), 'I', null], ['underline', __('entries.pb.pv_underline'), 'U', null],
        null,
        ['h2', __('entries.pb.pv_h2'), 'H2', null], ['h3', __('entries.pb.pv_h3'), 'H3', null], ['p', __('entries.pb.pv_p'), '¶', null],
        null,
        ['ul', __('entries.pb.pv_ul'), null, 'ri-list-unordered'], ['ol', __('entries.pb.pv_ol'), null, 'ri-list-ordered-2'],
        ['quote', __('entries.pb.pv_quote'), null, 'ri-double-quotes-l'], ['link', __('entries.pb.pv_link'), null, 'ri-link'],
        ['clear', __('entries.pb.pv_clear'), null, 'ri-format-clear'],
    ];
@endphp
<div class="pb-pv" x-ref="prose" x-show="writing" style="display: none" role="region" aria-label="{{ __('entries.pb.pv_view') }}" data-pb-prose
     data-pv-words="{{ json_encode(['ask' => __('entries.pb.pv_link_ask'), 'bad' => __('entries.pb.pv_link_bad'), 'pick' => __('entries.pb.tx_link_pick')], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) }}">
    @if ($builderOpen)
    <div class="pb-pv__in">
        <div x-show="pvCtx">
            <button type="button" class="pb-pv__back" x-on:click="closeProse()" data-pv-back>
                <x-bs-admin::icon name="ri-arrow-left" :class="$pvGlyph" />{{ __('entries.pb.pv_back') }}
            </button>
        </div>
        @if ($pvRich === 0)
            <div class="pb-pv__empty">
                <span class="pb-pv__empty-ic" aria-hidden="true"><x-bs-admin::icon name="ri-edit-2" class="size-[calc(1.75rem+var(--user-text-boost)*0.5)]" /></span>
                <p class="pb-pv__empty-t">{{ __('entries.pb.pv_empty_title') }}</p>
                <p class="pb-pv__empty-x">{{ __('entries.pb.pv_empty_text') }}</p>
                <x-bs-admin::button size="md" x-on:click="addProse()" x-bind:disabled="busy" data-pv-add>
                    <x-bs-admin::icon name="ri-add" class="size-4" /> {{ __('entries.pb.pv_add') }}
                </x-bs-admin::button>
            </div>
        @endif
        @php $pvNo = 0; @endphp
        @foreach ($pvCards as $pvCard)
            @php
                $pvNo += $pvCard['rich'] ? 1 : 0;
                $pvName = $pvCard['rich'] && ! ($pvCard['simple'] ?? false) ? $pvLabel : ($pbNames[$pvCard['i']] ?? $pvLabel);
                $pvIcon = $pbIcons[$pvCard['i']] ?? 'ri-layout-grid';
            @endphp
            @if ($pvCard['simple'] ?? false)
                @php $pvTitle = __('entries.pb.tx_card', ['name' => $pvName]); @endphp
                <section class="tx tx--large" wire:key="pv-{{ $pvCard['key'] }}" data-pv-card data-pv-i="{{ $pvCard['i'] }}" data-pv-now="{{ $pvCard['html'] }}" data-pv-simple aria-label="{{ $pvTitle }}">
                    <div class="tx__hd">
                        <x-bs-admin::icon :name="$pvIcon" class="{{ $pvGlyph }} shrink-0 text-primary-text" />
                        <span class="min-w-0 break-words">{{ $pvTitle }}</span>
                        <button type="button" class="tx__b tx__b--words" x-on:click="closeProse({{ $pvCard['i'] }}, true)" data-pv-panel="{{ $pvCard['i'] }}">
                            <span class="tx__ic"><x-bs-admin::icon name="ri-arrow-go-back" :class="$pvGlyph" /></span><span class="tx__say">{{ __('entries.pb.tx_panel') }}</span>
                        </button>
                    </div>
                    @include('admin::livewire.entries.partials.text-bar', ['barLabel' => __('entries.pb.tx_tools').' '.$pvNo, 'barLarge' => null])
                    <div class="tx__area" wire:ignore data-pv-area data-pv-min="192" data-pv-ph="{{ __('entries.pb.pv_ph') }}" data-pv-label="{{ $pvTitle }}"></div>
                    <input type="hidden" wire:ignore.self data-pv-sync wire:model="{{ $pvCard['model'] }}">
                    @include('admin::livewire.entries.partials.text-foot', ['footId' => 'pv-tx-'.$pvCard['i']])
                </section>
            @elseif ($pvCard['rich'])
                <section class="pb-pv__card" wire:key="pv-{{ $pvCard['key'] }}" data-pv-card data-pv-i="{{ $pvCard['i'] }}" data-pv-now="{{ $pvCard['html'] }}" aria-label="{{ $pvName }} {{ $pvNo }}">
                    <div class="pb-pv__tb" role="group" aria-label="{{ __('entries.pb.pv_tools') }} {{ $pvNo }}">
                        @foreach ($pvTools as $pvTool)
                            @if ($pvTool === null)
                                <span class="pb-pv__sep" aria-hidden="true"></span>
                            @else
                                @php [$pvCmd, $pvSay, $pvText, $pvGlyphName] = $pvTool; @endphp
                                <button type="button" class="pb-pv__b" @if ($pvCmd !== 'clear') wire:ignore.self aria-pressed="false" @endif data-pv-cmd="{{ $pvCmd }}" title="{{ $pvSay }}" aria-label="{{ $pvSay }}">
                                    @if ($pvGlyphName !== null)
                                        <x-bs-admin::icon :name="$pvGlyphName" :class="$pvGlyph" />
                                    @else
                                        <span aria-hidden="true" @class(['font-bold' => $pvCmd === 'bold', 'italic' => $pvCmd === 'italic', 'underline' => $pvCmd === 'underline'])>{{ $pvText }}</span>
                                    @endif
                                </button>
                            @endif
                        @endforeach
                        <span class="pb-pv__fill" aria-hidden="true"></span>
                        @if ($prose)
                            <button type="button" class="pb-pv__b pb-pv__b--del" title="{{ __('entries.pb.pv_del') }}" aria-label="{{ __('entries.pb.pv_del') }}" x-bind:disabled="busy"
                                    x-on:click="{{ $askDelete(__('entries.ed.del_prose_text', ['lang' => $localeLabel])) }}.then(ok => ok && $wire.clearProse())">
                                <x-bs-admin::icon name="ri-delete-bin" :class="$pvGlyph" />
                            </button>
                        @else
                            <button type="button" class="pb-pv__b pb-pv__b--del" title="{{ __('entries.pb.pv_del') }}" aria-label="{{ __('entries.pb.pv_del') }}" x-bind:disabled="busy"
                                    x-on:click="remove({{ $pvCard['i'] }})" data-pv-del="{{ $pvCard['i'] }}">
                                <x-bs-admin::icon name="ri-delete-bin" :class="$pvGlyph" />
                            </button>
                        @endif
                    </div>
                    <div class="pb-pv__area" wire:ignore data-pv-area data-pv-ph="{{ __('entries.pb.pv_ph') }}" data-pv-label="{{ $pvName }} {{ $pvNo }}"></div>
                    <input type="hidden" wire:ignore.self data-pv-sync wire:model="{{ $pvCard['model'] }}">
                </section>
            @else
                <button type="button" class="pb-pv__ph" wire:key="pv-{{ $pvCard['key'] }}" x-on:click="closeProse({{ $pvCard['i'] }})" data-pv-block="{{ $pvCard['i'] }}">
                    <span class="pb-pv__ph-ic" aria-hidden="true"><x-bs-admin::icon :name="$pvIcon" :class="$pvGlyph" /></span>
                    <span class="pb-pv__ph-t">
                        <span class="pb-pv__ph-n">{{ $pvName }}</span>
                        <span class="pb-pv__ph-x">{{ __('entries.pb.pv_layout') }}</span>
                    </span>
                    <x-bs-admin::icon name="ri-layout-grid" class="{{ $pvGlyph }} shrink-0 text-text-muted" />
                </button>
            @endif
        @endforeach
        @if ($pvRich > 0)
            <div>
                <button type="button" class="pb-pv__more" x-on:click="addProse()" x-bind:disabled="busy" data-pv-add>
                    <x-bs-admin::icon name="ri-add" :class="$pvGlyph" />{{ __('entries.pb.pv_add') }}
                </button>
            </div>
        @endif
    </div>
    @endif
</div>
