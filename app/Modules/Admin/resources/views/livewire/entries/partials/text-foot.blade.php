{{-- Under a block's simple text (board 27 .pb3-pe-lk, .pb3-pe-ft), in the panel and on its card in «Soạn
     thảo»: the row that takes a link's address, and one line that says one thing at a time (words chosen,
     else more text below, else what Enter does). Both are run by proseAreas (admin-rich-editor.js) and
     left alone by a redraw. The line describes the area; it is no live region, or it would talk on every key.
     Takes $footId (unique on the page). --}}
<div class="tx__lk" role="group" aria-label="{{ __('menus.ui_add_link') }}" wire:ignore data-pv-link hidden>
    <label class="sr-only" for="{{ $footId }}-url">{{ __('entries.btn_url_label') }}</label>
    {{-- no type=url: a path of the website is an address here too, and a browser would call it wrong --}}
    <input id="{{ $footId }}-url" type="text" inputmode="url" autocomplete="off" autocapitalize="none" spellcheck="false" class="field tx__url"
           placeholder="{{ __('entries.pb.tx_link_ph') }}" aria-invalid="false" data-pv-url>
    <x-bs-admin::button variant="outline" color="secondary" data-pv-link-ok>{{ __('entries.pb.tx_link_ok') }}</x-bs-admin::button>
    <x-bs-admin::button variant="outline" color="secondary" data-pv-link-no>{{ __('admin.cancel') }}</x-bs-admin::button>
    <x-bs-admin::field-error id="{{ $footId }}-bad" class="basis-full" data-pv-link-bad hidden>{{ __('entries.btn_err_url_unsafe') }}</x-bs-admin::field-error>
</div>
<div class="tx__line" id="{{ $footId }}-line" wire:ignore data-pv-line>
    <span data-pv-say="enter">{{ __('entries.pb.tx_hint') }}</span>
    <span data-pv-say="more" hidden>{{ __('entries.pb.tx_more') }}</span>
    <span data-pv-say="chosen" hidden>{{ __('entries.pb.tx_chosen') }}</span>
</div>
