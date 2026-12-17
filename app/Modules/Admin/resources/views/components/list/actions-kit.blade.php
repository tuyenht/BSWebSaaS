@props([
    'name',
    'title' => null,
    'nameBind' => null,
    // the ⋮ of a long list (App\Modules\Admin\Support\ListMenuKit::menu(), null: no ⋮): the same menu as list.actions, its
    // markup sent once per list and built on the first opening (resources/js/admin-list-menu.js). Kept apart from
    // list.actions so every other screen's markup stays byte for byte.
    'kit' => null,
])
@php
    $hasMenu = $kit !== null;
    $boundLabel = $nameBind ? \Illuminate\Support\Js::from(__('admin.list.more_for')).'.replace(\':name\', '.$nameBind.')' : null;
    $sheet = $title ? 'title' : 'row';
    $holds = $kit['holds'] ?? '';
@endphp
<div class="list-acts">
    {{ $slot }}
    @if ($hasMenu)
        <div class="list-more" data-has="{{ $holds }}" x-data="bsListMore" x-on:click.outside="close(false)" x-on:keydown.escape.prevent.stop="close(true)" x-on:resize.window="resized()" x-on:bs-nav-start.window="open && close($el.contains(document.activeElement))">
            <x-bs-admin::button size="sm" variant="ghost" color="primary" icon x-ref="more" data-guide="row-more"
                aria-label="{{ __('admin.list.more_for', ['name' => $name]) }}" title="{{ __('admin.list.more') }}"
                {{ $attributes->only([])->merge($boundLabel ? ['x-bind:aria-label' => $boundLabel] : []) }}
                aria-haspopup="menu" ::aria-expanded="open.toString()"
                x-on:click="toggle($el)">
                <x-bs-admin::icon name="ri-more-2-fill" class="list-more-i" />
            </x-bs-admin::button>
            <div x-show="open" x-cloak class="list-sheet-bg" data-sheet="{{ $sheet }}" x-on:click="close(true)"></div>
            <x-bs-admin::list.menu-kit :kit="$kit" />
        </div>
    @endif
</div>
