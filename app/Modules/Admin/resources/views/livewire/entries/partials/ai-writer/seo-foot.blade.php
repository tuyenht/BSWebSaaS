{{-- The row of actions of the kind «Chỉ tiêu đề & mô tả SEO»: ask for the suggestion at its price, then use it.
     With too few words left the first is off, but not while a press waits for an answer that was lost: its suggestion
     may be paid for already, and the next press shows it (SuggestsSeoInWriter). --}}
@php
    $off = ! $onPair && $seoWhy !== null;
    $short = $off && ($seo['why'] ?? null) === null;
    $shut = $short ? "seoPress === ''" : ($off ? 'true' : 'false');
    $said = $off ? ($seoOut ? '' : $seoWhy) : ($onPair ? __($seo['saw'] === '' ? 'entries.write_ai.seo_use' : 'entries.write_ai.seo_use_over') : __('entries.write_ai.seo_foot', ['most' => $most]));
    $glyph = 'size-(--icon-sm) shrink-0';
@endphp
<div class="flex shrink-0 flex-wrap items-center gap-2.5 border-t border-border bg-surface px-3 pt-2.5 pb-[max(0.625rem,env(safe-area-inset-bottom))] min-[600px]:px-4">
    <div class="flex min-w-0 flex-[1_1_14rem] flex-col gap-0.5 text-caption text-text-muted">
        <span id="aw-foot-seo" data-aw-foot wire:key="aw-foot-said" aria-hidden="true">{{ $said }}</span>
        {{-- the price, or why the button is off, read out as it changes --}}
        <x-bs-admin::sr-live data-aw-foot-live wire:key="aw-foot-live">{{ $said }}</x-bs-admin::sr-live>
        <span class="max-[599.98px]:hidden any-pointer-coarse:hidden">{{ __('entries.write_ai.keys') }}</span>
    </div>
    {{-- keyed by what it does: a button that turned into another one under the finger is not pressed --}}
    <x-bs-admin::button data-aw-main data-aw-seo-main wire:key="aw-main-seo-{{ $onPair ? 'use' : ($short ? 'short' : 'ask') }}" class="max-[599.98px]:w-full" x-on:click="{{ $onPair ? 'useSeo()' : 'askSeo()' }}"
                        :disabled="$off" x-bind:disabled="{{ $shut }}" :aria-describedby="$said !== '' ? 'aw-foot-seo' : null" x-bind:aria-disabled="seoBusy ? 'true' : null" x-bind:aria-busy="seoBusy ? 'true' : 'false'" :title="$onPair ? null : ($seoWhy ?? $seoTip)">
        <x-bs-admin::icon :name="$onPair ? 'ri-check' : 'ri-sparkling-2'" :class="$glyph" x-show="! seoBusy" />
        <x-bs-admin::icon name="ri-loader-4" :class="$glyph.' animate-spin motion-reduce:animate-none'" x-show="seoBusy" x-cloak /><span x-show="! seoBusy">{{ $onPair ? __('entries.seo_ai.accept') : __('entries.write_ai.seo_ask', ['most' => $most]) }}</span><span x-show="seoBusy" x-cloak>{{ __($onPair ? 'entries.write_ai.inserting' : 'entries.seo_ai.busy') }}</span>
    </x-bs-admin::button>
</div>
