@props([
    // The address shown before the browser fills it in (the first paint).
    'address' => '',
    'locale' => 'vi',
    'heading' => null,
    // «Ảnh chia sẻ» (designs 07 and 05, posts and pages; Editor::shareCard): the picture a shared link shows
    // beside the description, with «Đổi ảnh», and the line under the card. Null = none (the other forms).
    'share' => null,
])
{{-- The Google result preview: the address, the title and the description, each split where Google
     cuts it ("Google cắt từ đây"). Lives inside an Alpine `bsSeoFields` scope (admin-seo-fields.js),
     which computes every line from the form's values in the browser: shared by the editors'
     "Hiện thế nào trên Google" card and the site's search settings. --}}
@php
    $shareLink = 'hit-area inline-flex items-center gap-1 p-0.5 text-caption whitespace-nowrap text-primary-text hover:underline';
    $shareGlyph = 'size-[min(1.5rem,calc(0.8125rem+var(--user-text-boost)))] shrink-0';
@endphp
<div {{ $attributes }}>
    <h3 class="mb-2 text-caption font-semibold tracking-wide text-text-muted uppercase">{{ $heading ?? __('admin.seo.preview_heading') }}</h3>
    <div role="group" aria-label="{{ __('admin.seo.preview_label') }}" class="rounded-md border border-border bg-surface-muted px-3.5 py-3" lang="{{ $locale }}">
        <div class="mb-1 flex min-w-0 items-center gap-2">
            <span class="inline-flex size-[1.375rem] shrink-0 items-center justify-center rounded-full border border-border bg-bg">
                <x-bs-admin::icon name="ri-global" class="size-(--icon-sm) text-text-muted" />
            </span>
            <span class="min-w-0 text-caption text-text-muted [overflow-wrap:anywhere]" x-text="previewAddress">{{ $address }}</span>
        </div>
        <p class="mb-1 text-lead leading-snug text-primary-text [overflow-wrap:anywhere]"><span x-text="previewTitle[0]"></span><span x-show="previewTitle[1] !== ''" x-cloak><span class="seo-cut">{{ __('admin.seo.cut_mark') }}</span><span class="seo-over" x-text="previewTitle[1]"></span></span></p>
        @if ($share !== null)
            <div class="flex items-start gap-3">
                @if ($share['thumb'] !== null)
                    <span class="flex shrink-0 flex-col items-center gap-1" data-share-thumb>
                        <img src="{{ $share['thumb'] }}" alt="{{ $share['thumbTitle'] }}" title="{{ $share['thumbTitle'] }}" loading="lazy" class="size-21 rounded-lg border border-border object-cover">
                        @if ($share['canPick'])
                            <button type="button" wire:island="mediaPicker" wire:click="{{ $share['pick'] }}" title="{{ $share['pickTitle'] }}" class="{{ $shareLink }}">
                                <x-bs-admin::icon name="ri-refresh" :class="$shareGlyph" />{{ __('entries.ed.share.change') }}
                            </button>
                        @endif
                    </span>
                @endif
                <p class="min-w-0 flex-1 text-small text-text [overflow-wrap:anywhere]"><span x-text="previewDescription[0]"></span><span x-show="previewDescription[1] !== ''" x-cloak><span class="seo-cut">{{ __('admin.seo.cut_mark') }}</span><span class="seo-over" x-text="previewDescription[1]"></span></span></p>
            </div>
        @else
            <p class="text-small text-text [overflow-wrap:anywhere]"><span x-text="previewDescription[0]"></span><span x-show="previewDescription[1] !== ''" x-cloak><span class="seo-cut">{{ __('admin.seo.cut_mark') }}</span><span class="seo-over" x-text="previewDescription[1]"></span></span></p>
        @endif
    </div>
    @if ($share !== null)
        <div class="mt-[7px] flex flex-wrap items-center gap-2 text-caption text-text-muted" data-share-note>
            <x-bs-admin::icon name="ri-share-forward-box" :class="$shareGlyph" />
            <span class="min-w-0 [overflow-wrap:anywhere]">{{ $share['note'] }}</span>
            @if ($share['canPick'] && $share['custom'])
                <button type="button" wire:click="{{ $share['reset'] }}" title="{{ $share['resetTitle'] }}" class="{{ $shareLink }}">
                    <x-bs-admin::icon name="ri-arrow-go-back" :class="$shareGlyph" />{{ __('entries.ed.share.reset') }}
                </button>
            @elseif ($share['canPick'] && $share['thumb'] === null)
                <button type="button" wire:island="mediaPicker" wire:click="{{ $share['pick'] }}" title="{{ $share['pickTitle'] }}" class="{{ $shareLink }}">
                    <x-bs-admin::icon name="ri-image-add" :class="$shareGlyph" />{{ __('entries.ed.share.add') }}
                </button>
            @endif
        </div>
    @endif
</div>
