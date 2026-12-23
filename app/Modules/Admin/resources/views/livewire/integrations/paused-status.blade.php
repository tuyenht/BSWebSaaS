{{-- A held tool's status line (board c-integrations-panel). --}}
<p class="flex items-center gap-1.5 text-caption text-text-muted" data-paused-status>
    <x-bs-admin::icon name="ri-lock-2" class="{{ $glyph }}" />
    {{ __('admin.int.paused_status') }}
</p>
