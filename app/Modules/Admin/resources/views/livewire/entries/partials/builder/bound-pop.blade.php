{{-- «Nội dung lấy tự động» (board 27:614, .pb3-bpop): over the page at the card clicked, for a block whose
     cards the website fills by itself: where they come from (BoundSources), its list in a new tab for a
     member who may see it, and the field that picks the source (no button for a kind without one). Alpine part: admin-builder-type.js
     (pop). --}}
<template x-if="pop">
    <div class="pb-pop" x-ref="pop" x-bind:style="{ top: pop.top + 'px' }" role="dialog" aria-label="{{ __('entries.pb.bd_title') }}" x-on:click.outside="popOff(false)" data-pb-pop>
        <button type="button" class="pb-pop__x" x-on:click="popOff()" title="{{ __('entries.pv.close') }}" aria-label="{{ __('entries.pv.close') }}" data-pb-pop-x>
            <x-bs-admin::icon name="ri-close" class="size-[calc(1.125rem+var(--user-text-boost)*0.5)]" />
        </button>
        <p class="pb-pop__t">
            <x-bs-admin::icon name="ri-database-2" class="size-[calc(1rem+var(--user-text-boost)*0.5)] shrink-0" />
            <span x-text="pop.src"></span>
        </p>
        <div class="pb-pop__a">
            <template x-if="pop.url">
                <a class="pb-ib" x-bind:href="pop.url" target="_blank" rel="noopener" x-on:click="popEdit()" data-pb-pop-edit>
                    <x-bs-admin::icon name="ri-file-edit" class="size-[calc(0.9375rem+var(--user-text-boost)*0.5)] shrink-0" /><span x-text="pop.edit"></span><span class="sr-only"> {{ __('storefront.new_tab') }}</span>
                </a>
            </template>
            <template x-if="pop.field">
                <button type="button" class="pb-ib" x-on:click="popSource()" data-pb-pop-source>
                    <x-bs-admin::icon name="ri-folder-transfer" class="size-[calc(0.9375rem+var(--user-text-boost)*0.5)] shrink-0" />{{ __('entries.pb.bd_source') }}
                </button>
            </template>
        </div>
    </div>
</template>
