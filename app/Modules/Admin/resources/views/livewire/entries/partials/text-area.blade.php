{{-- The writing area of a block's formatted text (board 27 .pb3-pe): a bar of one row (text-bar, in the
     builder's panel with «Mở khung lớn», which opens «Soạn thảo» at this block) over an area that grows with
     the text and then scrolls, the link row and one line of help under it (text-foot). The same writing
     engine and card as «Soạn thảo» (builder/prose, proseAreas in
     admin-rich-editor.js), run by bsTextArea only while the area shows; what is written goes into the hidden
     field (deferred wire:model) and the server cleans it on every save. `data-pv-simple`: a text that keeps
     paragraphs, lists, links, quotes and small headings only (RichTextSanitizer::simple). The
     hidden field's value is no attribute of the server's and would be emptied by a redraw.
     Takes $i, $prop, $spec, $block, $large (whether «Mở khung lớn» is offered). --}}
@php
    $txHtml = is_string($block['props'][$prop] ?? null) ? $block['props'][$prop] : '';
    $txLabel = \App\Modules\Admin\Support\Builder\PropLabel::for($prop);
    // the block's own id: a page's block has one, any other has one while its form is open (FormBlockIds)
    $txBlock = $block['id'] ?? null;
    $txBlock = $block[\App\Modules\Admin\Support\Builder\FormBlockIds::KEY] ?? $txBlock;
    $txId = 'tx-'.($large ? 'pb-' : '').$i.'-'.$prop;
    // what an area that has not started, or could not, shows to read
    $txPlain = trim(html_entity_decode(strip_tags((string) preg_replace('~<br ?/?>|</(?:p|li|h[1-6]|blockquote)>~i', "$0\n", $txHtml)), ENT_QUOTES | ENT_HTML5));
@endphp
<div class="flex min-w-0 flex-col gap-1.5" wire:key="{{ $txId }}-{{ is_string($txBlock) ? $txBlock : '' }}" x-ignore wire:ignore.self data-bs-lazy="bsTextArea" data-bs-lazy-keep x-data="bsTextArea" data-pb-text
     data-pv-words="{{ json_encode(['pick' => __('entries.pb.tx_link_pick')], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) }}">
    <span class="text-body font-medium text-text">{{ $txLabel }}</span>
    <div class="tx" data-bs-lazy-wait data-tx-card data-pv-now="{{ $txHtml }}" @if (($spec['simple'] ?? false) === true) data-pv-simple @endif @if ($large) data-pv-send @endif>
        @include('admin::livewire.entries.partials.text-bar', ['barLabel' => __('entries.pb.tx_tools'), 'barLarge' => $large ? $i : null])
        <div class="tx__area" wire:ignore data-pv-area data-pv-min="72" data-pv-ph="{{ __('entries.pb.pv_ph') }}" data-pv-label="{{ $txLabel }}">
            {{-- the words to read until the engine takes their place --}}
            <div class="whitespace-pre-line break-words px-3 py-2.5 text-body text-text">{{ $txPlain }}</div>
        </div>
        <input type="hidden" wire:ignore.self data-pv-sync wire:model="blocks.{{ $i }}.props.{{ $prop }}">
        @include('admin::livewire.entries.partials.text-foot', ['footId' => $txId])
    </div>
    <div class="flex flex-col gap-1.5" data-bs-lazy-error>
        <x-bs-admin::field-error>{{ __('entries.pb.tx_failed') }}</x-bs-admin::field-error>
        <div class="max-h-[50vh] overflow-y-auto whitespace-pre-line break-words text-body text-text" tabindex="0">{{ $txPlain }}</div>
    </div>
    @error("blocks.$i.props.$prop")
        <x-bs-admin::field-error>{{ $message }}</x-bs-admin::field-error>
    @enderror
</div>
