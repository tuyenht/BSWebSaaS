{{-- A website that started as the free trial: it is open, and nothing is to be paid. --}}
@if ($lookMissed !== '')
    <x-bs-admin::alert color="warning" icon="ri-information" role="status" class="[overflow-wrap:anywhere]" data-nw-look-missed>{{ __('admin.nw.look_missed', ['name' => $lookMissed]) }}</x-bs-admin::alert>
@endif
@if ($servicesSent === true)
    <x-bs-admin::alert color="info" icon="ri-mail-send" role="status" data-nw-services-sent>{{ __('admin.nw.svc_sent') }}</x-bs-admin::alert>
@elseif ($servicesSent === false)
    <x-bs-admin::alert color="warning" icon="ri-mail-send" role="status" data-nw-services-unsent>{{ __('admin.nw.svc_unsent') }} @if ($contact !== '')<a href="{{ $contact }}" class="font-semibold underline">{{ __('admin.nw.contact') }}</a>@endif</x-bs-admin::alert>
@endif
<div class="{{ $card }}" data-nw-opened>
    <div class="{{ $body }}">
        <div><x-bs-admin::badge soft pill color="success">{{ __('admin.nw.tag_made') }}</x-bs-admin::badge></div>
        <h2 class="{{ $h2 }}" tabindex="-1" data-nw-focus>{{ __('admin.nw.made', ['name' => $openName]) }}</h2>
        @if ($text !== '')
            <p class="m-0 text-body">{{ $text }}</p>
        @endif
        <div><x-bs-admin::button color="primary" :href="$adminUrl" :navigate="false" target="_blank" rel="noopener"><x-bs-admin::icon name="ri-external-link" class="size-ic shrink-0" /> {{ __('admin.nw.open_admin') }}</x-bs-admin::button></div>
    </div>
</div>
