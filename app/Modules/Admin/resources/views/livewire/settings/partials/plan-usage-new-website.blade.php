{{-- At the end of the row of the customer's websites, for who may order a further one now. A part of its own: left out, it adds nothing to the row, not even a marker of a redraw. --}}
<x-bs-admin::button variant="outline" color="neutral" :href="route('admin.websites.new')" data-pu-new-website>
    <x-bs-admin::icon name="ri-add" class="size-ic shrink-0" />
    <span>{{ __('admin.nw.title') }}</span>
</x-bs-admin::button>
