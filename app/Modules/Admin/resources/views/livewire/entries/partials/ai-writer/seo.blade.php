{{-- The suggestion for Google that waits, as the editor keeps it: plain text, printed escaped. It is changed in the
     page's own two fields once it is used. $seo['at'] tells one suggestion from the next (landSeo).
     With too few words left, «Gợi ý khác» stays on for a press whose answer was lost, as in seo-foot. --}}
@php
    $short = $seoWhy !== null && ($seo['why'] ?? null) === null;
    $shut = $short ? "seoPress === ''" : ($seoWhy !== null ? 'true' : 'false');
@endphp
<section data-aw-seo-pair="{{ $seo['at'] }}" tabindex="-1" class="overflow-hidden rounded-lg border border-border bg-surface" aria-labelledby="aw-l-pair">
    <div class="flex flex-wrap items-center gap-x-2 gap-y-1 border-b border-border bg-surface-muted px-3 py-2">
        <h3 id="aw-l-pair" class="m-0 text-small font-semibold text-text-strong">{{ __('entries.write_ai.seo_part') }}</h3>
        <x-bs-admin::button variant="outline" color="neutral" size="sm" class="ms-auto" data-aw-seo-again wire:key="aw-seo-again{{ $short ? '-short' : '' }}" x-on:click="askSeo()" :disabled="$seoWhy !== null" x-bind:disabled="{{ $shut }}" x-bind:aria-disabled="seoBusy ? 'true' : null"
                            :title="$seoWhy ?? $seoTip" :aria-describedby="$seoWhy !== null && ! $seoOut ? 'aw-seo-off' : null">
            <x-bs-admin::icon name="ri-sparkling-2" class="size-(--icon-sm) shrink-0" />{{ __('entries.seo_ai.other') }}<span class="sr-only">. {{ $seoTip }}</span>
        </x-bs-admin::button>
    </div>
    <div class="flex flex-col gap-2.5 px-3 py-2.5 [overflow-wrap:anywhere]">
        @foreach (['title' => 'text-lead text-primary-text', 'description' => 'text-small text-text'] as $field => $look)
            <div class="flex min-w-0 flex-col gap-0.5">
                <span class="text-caption text-text-muted">{{ __('entries.seo_ai.preview_'.$field, ['n' => mb_strlen($seo['pair'][$field])]) }}</span>
                <span lang="{{ $locale }}" class="{{ $look }}">{{ $seo['pair'][$field] }}</span>
            </div>
        @endforeach
        @if ($seoWhy !== null && ! $seoOut)<p id="aw-seo-off" class="m-0 text-caption text-text-muted">{{ $seoWhy }}</p>@endif
    </div>
</section>
