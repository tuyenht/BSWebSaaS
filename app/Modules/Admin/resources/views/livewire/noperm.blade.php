{{-- A screen this member's role may not open, drawn in place of a bare 403: the screen's head, then the shared
     state card. Its screen decided from the same permission it checks on every later request, and read nothing.
     $title = the screen's name (h1) · $heading, $text = the card's words · $align = the card's board layout
     (center | start) · $back = whether «Về Tổng quan» leads on (a console card on the boards has none). --}}
<div class="flex flex-col gap-4">
    <x-bs-admin::screen-head :title="$title" :guide="false" />

    <x-bs-admin::state-card :title="$heading" :align="$align ?? 'center'">
        <p>{{ $text }}</p>
        @if ($back ?? true)
            <x-slot:actions>
                <x-bs-admin::button variant="outline" color="secondary" :href="route('admin.dashboard')">
                    <x-bs-admin::icon name="ri-dashboard" class="size-4" /> {{ __('admin.state.back') }}
                </x-bs-admin::button>
            </x-slot:actions>
        @endif
    </x-bs-admin::state-card>
</div>
