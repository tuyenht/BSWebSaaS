{{-- A tool group's header (board c-integrations-panel): its mark, name, description and counts. Inside the fold button only phrasing content is allowed, so the name is a heading only when the group does not fold. --}}
<span class="inline-flex size-[1.875rem] shrink-0 items-center justify-center rounded-lg {{ $g['tone'] }}">
    <x-bs-admin::icon :name="$g['icon']" class="{{ $glyph }}" />
</span>
<span class="block min-w-0 flex-1 basis-32">
    @if ($heading ?? false)
        <h2 class="text-[calc(0.84375rem+var(--user-text-boost))] font-semibold break-words text-text-strong">{{ $title }}</h2>
    @else
        <span class="block text-[calc(0.84375rem+var(--user-text-boost))] font-semibold break-words text-text-strong">{{ $title }}</span>
    @endif
    <span class="block text-caption break-words text-text-muted">{{ $desc }}</span>
</span>
<span class="{{ $badge }} bg-primary-soft font-semibold text-text-muted">{{ __('admin.int.on_count', ['count' => $onCount]) }}</span>
@if ($needCount > 0)
    <span class="{{ $badge }} bg-warning-soft font-semibold text-warning-text" title="{{ __('admin.int.need_title') }}">{{ __('admin.int.need_count', ['count' => $needCount]) }}</span>
@endif
