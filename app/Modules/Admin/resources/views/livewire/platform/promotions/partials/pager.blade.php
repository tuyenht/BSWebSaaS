{{-- the two steps of a list read by keyset; nothing when it holds one page --}}
@if ($back || $forward)
    <nav class="flex justify-end gap-2" aria-label="{{ $label }}">
        <x-bs-admin::button variant="outline" color="secondary" size="sm" wire:click="{{ $previous }}" :disabled="! $back">
            <x-bs-admin::icon name="ri-arrow-left-s" class="size-[1.15em] shrink-0" /><span>{{ __('admin.plans_prev') }}</span>
        </x-bs-admin::button>
        <x-bs-admin::button variant="outline" color="secondary" size="sm" wire:click="{{ $following }}" :disabled="! $forward">
            <span>{{ __('admin.plans_next') }}</span><x-bs-admin::icon name="ri-arrow-right-s" class="size-[1.15em] shrink-0" />
        </x-bs-admin::button>
    </nav>
@endif
