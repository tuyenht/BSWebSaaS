{{-- Somebody else has this item open, or saved it after this form was loaded (boards 07 and 09): said by the
     browser from its beats (resources/js/admin-edit-presence-strip.js). The polite line is always on the page,
     empty and out of the layout, so what is put in it is read out once. $presence: what the script needs. --}}
<x-bs-admin::alert role="status" color="warning" icon="ri-user-shared" class="sr-only" x-ignore wire:ignore
                   data-bs-lazy="bsEditPresence" data-edit-presence
                   x-data="bsEditPresence({{ Illuminate\Support\Js::from($presence) }})" x-bind:class="{ 'sr-only': head === '' }">
    <div class="flex min-w-0 flex-col gap-0.5 [overflow-wrap:anywhere]">
        <b class="font-semibold text-text-strong" x-text="head"></b>
        <span x-text="sub"></span>
    </div>
</x-bs-admin::alert>
