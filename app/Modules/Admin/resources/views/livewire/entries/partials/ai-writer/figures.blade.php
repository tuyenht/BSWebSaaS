{{-- The figures of one text that the AI put in by itself, to be read again. --}}
@if ($figures !== [])
    <span data-aw-to-read class="flex items-start gap-1.5 text-caption text-warning-text"><x-bs-admin::icon name="ri-information" class="mt-0.5 size-(--icon-sm) shrink-0" /><span class="min-w-0 [overflow-wrap:anywhere]">{{ __('entries.write_ai.to_read', ['list' => implode(' · ', $figures)]) }}</span></span>
@endif
