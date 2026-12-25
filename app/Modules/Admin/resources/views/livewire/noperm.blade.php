{{-- A screen this member's role may not open, drawn in place of a bare 403: the screen's head, then the shared
     state card. Its screen decided from the same permission it checks on every later request, and read nothing.
     Every no-permission screen of the admin draws this one view, with its own words.
     $title = the screen's name (h1) · $heading, $text = the card's words · $more = a second paragraph, when the
     board has one · $icon = the card's icon (default the lock) · $align = the card's board layout (center | start)
     · $open = a way on to what the member may still see ['url', 'icon', 'label'], drawn first as the main button
     · $back = whether «Về Tổng quan» leads on (a console card on the boards has none) · $backIcon = its icon,
     as the screen's board draws it · $askAccess = the 403 page's «Nhờ cấp quyền» (AdminErrorPages::accessRequest),
     drawn first with the same partial when the member may ask for this screen, with its sent / no-more line
     (a name of its own, type-checked: a screen that @includes this view hands it all of its own variables). --}}
<div class="flex flex-col gap-4">
    @php($ask = is_array($askAccess ?? null) ? $askAccess : null)
    {{-- type-checked too: a screen's own `open` (the row it has open) is no way on --}}
    @php($open = is_array($open ?? null) ? $open : null)
    <x-bs-admin::screen-head :title="$title" :guide="false" />

    <x-bs-admin::state-card :title="$heading" :icon="$icon ?? 'ri-lock-2'" :align="$align ?? 'center'">
        <p>{{ $text }}</p>
        @if (($more ?? null) !== null)
            <p>{{ $more }}</p>
        @endif
        @if ($ask !== null && $ask['ok'] !== null)
            <p>{{ $ask['ok'] }}</p>
        @endif
        @if ($ask !== null && $ask['why'] !== null)
            <p id="noperm-why">{{ $ask['why'] }}</p>
        @endif
        @if ($ask !== null || $open !== null || ($back ?? true))
            <x-slot:actions>
                @if ($ask !== null)
                    @include('admin::errors.partials.access-request', ['ask' => $ask, 'whyId' => $ask['why'] !== null ? 'noperm-why' : null])
                @endif
                @if ($open !== null)
                    <x-bs-admin::button color="primary" :href="$open['url']">
                        <x-bs-admin::icon :name="$open['icon']" class="size-4" /> {{ $open['label'] }}
                    </x-bs-admin::button>
                @endif
                @if ($back ?? true)
                    <x-bs-admin::button variant="outline" color="secondary" :href="route('admin.dashboard')">
                        <x-bs-admin::icon :name="$backIcon ?? 'ri-dashboard'" class="size-4" /> {{ __('admin.state.back') }}
                    </x-bs-admin::button>
                @endif
            </x-slot:actions>
        @endif
    </x-bs-admin::state-card>
</div>
