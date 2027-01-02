@php
    use Illuminate\Support\Js;

    $paused = $site->status === 'paused';
@endphp
{{-- The ⋮ items that change a website's status (list row and website page): «Tạm ngưng website…» while it is open,
     greyed with the reason while it is being set up; «Mở lại» once suspended, or paused as a free trial (the trial's own
     dialog). $lock: why this member may not change websites, else null. An archived website has none. --}}
@if (in_array($site->status, ['active', 'provisioning'], true))
    @if ($lock !== null || $site->status === 'provisioning')
        <x-bs-admin::list.menu-item icon="ri-pause-circle" danger :why="$lock ?? __('admin.psites.st_wait')">{{ __('admin.psites.st_suspend') }}</x-bs-admin::list.menu-item>
    @else
        <x-bs-admin::list.menu-item icon="ri-pause-circle" danger
            x-on:click="$dispatch('open-site-status', { mode: 'suspend', ulids: [{{ Js::from($site->ulid) }}] })">{{ __('admin.psites.st_suspend') }}</x-bs-admin::list.menu-item>
    @endif
@elseif ($paused || $site->status === 'suspended')
    @if ($lock !== null)
        <x-bs-admin::list.menu-item icon="ri-play-circle" :why="$lock">{{ __('admin.psites.reopen') }}</x-bs-admin::list.menu-item>
    @elseif ($paused)
        <x-bs-admin::list.menu-item icon="ri-play-circle"
            x-on:click="$dispatch('open-site-reopen', { ulid: {{ Js::from($site->ulid) }} })">{{ __('admin.psites.reopen') }}</x-bs-admin::list.menu-item>
    @else
        <x-bs-admin::list.menu-item icon="ri-play-circle"
            x-on:click="$dispatch('open-site-status', { mode: 'resume', ulids: [{{ Js::from($site->ulid) }}] })">{{ __('admin.psites.reopen') }}</x-bs-admin::list.menu-item>
    @endif
@endif
