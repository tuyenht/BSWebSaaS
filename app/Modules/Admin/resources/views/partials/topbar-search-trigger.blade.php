{{-- Below 640px the top bar's right cluster starts with this magnifier: it opens the full-screen search of partials/topbar-search. --}}
<x-bs-admin::topbar-button display="grid sm:hidden" id="admin-search-trigger" :label="__('admin.search')" @click="$dispatch('bs-top-search-open')">
    <x-bs-admin::icon name="search" />
</x-bs-admin::topbar-button>
