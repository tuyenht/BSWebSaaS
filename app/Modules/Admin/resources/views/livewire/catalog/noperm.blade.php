<div class="catalog-index flex flex-col gap-3">
    <header class="flex flex-col gap-1">
        <h1 class="m-0 min-w-0 text-[calc(1.25rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong [overflow-wrap:anywhere]">{{ __('catalog.title') }}</h1>
    </header>

    <x-bs-admin::state-card :title="__('catalog.noperm_title')">
        <p>{{ $role !== null ? __('catalog.noperm_text', ['role' => $role]) : __('catalog.noperm_text_plain') }}</p>
        <x-slot:actions>
            <x-bs-admin::button variant="outline" color="secondary" :href="route('admin.dashboard')">
                <x-bs-admin::icon name="ri-home-4" class="size-4" /> {{ __('catalog.noperm_back') }}
            </x-bs-admin::button>
        </x-slot:actions>
    </x-bs-admin::state-card>
</div>
