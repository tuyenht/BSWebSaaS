{{-- «Xóa» in a form's ⋮, on the list and in the editor; never drawn for the system form. --}}
<x-bs-admin::list.menu-sep />
@if ($support)
    {{-- support staff never delete a form, and the visitors' leads with it, on a member's behalf: the item stays, with why --}}
    <x-bs-admin::list.menu-item icon="ri-delete-bin-6" danger :why="__('admin.support.locked')">{{ __('form_builder.delete') }}</x-bs-admin::list.menu-item>
@else
    <x-bs-admin::list.menu-item icon="ri-delete-bin-6" danger wire:click="askDelete({{ \Illuminate\Support\Js::from($ulid) }})">{{ __('form_builder.delete') }}</x-bs-admin::list.menu-item>
@endif
