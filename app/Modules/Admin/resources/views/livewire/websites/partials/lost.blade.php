{{-- Shown in place of a part whose own script did not arrive (resources/js/admin-lazy.js): asked for again by the button. --}}
<div data-bs-lazy-error>
    <x-bs-admin::alert color="danger" icon="ri-wifi-off" role="status">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
            <span class="min-w-0 flex-[1_1_16.25rem]">{{ __('admin.nw.error_text') }}</span>
            <x-bs-admin::button size="sm" variant="outline" color="secondary" data-bs-lazy-retry>{{ __('admin.nw.retry') }}</x-bs-admin::button>
        </div>
    </x-bs-admin::alert>
</div>
