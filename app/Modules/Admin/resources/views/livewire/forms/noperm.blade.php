<div class="leads flex flex-col gap-3">
    <header class="flex flex-col gap-1">
        <h1 class="m-0 min-w-0 text-[calc(1.25rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong [overflow-wrap:anywhere]">{{ __('leads.title') }}</h1>
    </header>

    {{-- A member whose role cannot see leads: no lead, name or phone number is read for them. --}}
    <x-bs-admin::state-card :title="__('leads.noperm_title')">
        <p>
            {{ $role !== null ? __('leads.noperm_text', ['role' => $role]) : __('leads.noperm_text_plain') }}
            @if ($viewRoles !== [])
                {{ __('leads.noperm_who', ['roles' => implode(', ', $viewRoles)]) }}
            @endif
            {{ __('leads.noperm_ask') }}
        </p>
        <x-slot:actions>
            <x-bs-admin::button variant="outline" color="secondary" :href="route('admin.dashboard')">
                <x-bs-admin::icon name="ri-home-4" class="size-4" /> {{ __('leads.noperm_back') }}
            </x-bs-admin::button>
        </x-slot:actions>
    </x-bs-admin::state-card>
</div>
