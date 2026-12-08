@props(['kit'])
{{-- The panel of a long list's menu (App\Modules\Admin\Support\ListMenuKit::menu()): the panel and its items are sent once per
     list, this template carries only which items the row has and its own words; window.bsListMenu (admin-list-menu.js)
     builds the same markup into it on the first opening. Livewire does not look inside a template, so its key is made
     from the content. --}}
<template x-if="(open && window.bsListMenu.build($el)) || $el._lmBuilt" wire:key="{{ $kit['key'] }}" data-lm='{!! $kit['data'] !!}'></template>
