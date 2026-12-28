{{-- One part of a row's ⋮ or status menu, drawn once per list (App\Modules\Admin\Support\ListMenuKit): $v holds
     placeholders for the row's words, so the markup depends on $kind alone. A row's menu is its panel, then its
     parts in order; the browser builds it on the first opening. The parts are the row menus' items as they were drawn
     on each row: the order, the locks and the reasons are chosen per row in the list view. --}}
@php
    $Js = \Illuminate\Support\Js::class;
@endphp
@switch($kind)
    {{-- the ⋮ panel, titled for the row (a sheet from the bottom below a 900 list), its items, then «Đóng» --}}
    @case('panel:row')
        <x-bs-admin::list.menu class="list-menu" :label="__('admin.list.more_for', ['name' => $v['t']])" sheet="row">
            <div class="list-mh" aria-hidden="true">{{ __('admin.list.more_for', ['name' => $v['t']]) }}</div>
            {!! \App\Modules\Admin\Support\ListMenuKit::MARK !!}
            <button type="button" role="menuitem" class="list-mx">{{ __('admin.close') }}</button>
        </x-bs-admin::list.menu>
        @break
    {{-- a Trash row: Xóa vĩnh viễn, asked first --}}
    @case('destroy')
        <x-bs-admin::list.menu-item icon="ri-delete-bin" danger
            x-on:click="$bsConfirm({ icon: 'trash-danger', text: {{ $Js::from(__('entries.force_delete_confirm', ['noun' => $noun])) }}, confirm: {{ $Js::from(__('entries.action_destroy')) }}, cancel: {{ $Js::from(__('admin.cancel')) }} }).then(ok => ok && $wire.forceDelete({{ $Js::from($v['u']) }}))">{{ __('entries.action_destroy') }}</x-bs-admin::list.menu-item>
        @break
    {{-- outside the member's limits: every item locked, with the reason; the moves of a row somebody else has open too --}}
    @case('oQuick')
        <x-bs-admin::list.menu-item icon="ri-pencil" :why="$v['ow']" x-on:click="$bsToast({{ $lockToast($v['o']) }})">{{ __('entries.quick_edit_title') }}</x-bs-admin::list.menu-item>
        @break
    @case('oChild')
        <x-bs-admin::list.menu-item icon="ri-add" data-child :why="$v['ocw']" x-on:click="$bsToast({{ $lockToast($v['oc']) }})">{{ __('entries.row_add_child') }}</x-bs-admin::list.menu-item>
        @break
    @case('oDup')
        <x-bs-admin::list.menu-item icon="ri-file-copy" :why="$v['ow']" x-on:click="$bsToast({{ $lockToast($v['o']) }})">{{ __('entries.action_duplicate') }}</x-bs-admin::list.menu-item>
        @break
    @case('oUp')
        <x-bs-admin::list.menu-item icon="ri-arrow-up" :why="$v['ow']" :aria-describedby="'why-'.$v['u'].'-up'" x-on:click="$bsToast({{ $lockToast($v['o']) }})">{{ __('entries.row_move_up') }}</x-bs-admin::list.menu-item>
        @break
    @case('oDown')
        <x-bs-admin::list.menu-item icon="ri-arrow-down" :why="$v['ow']" :aria-describedby="'why-'.$v['u'].'-down'" x-on:click="$bsToast({{ $lockToast($v['o']) }})">{{ __('entries.row_move_down') }}</x-bs-admin::list.menu-item>
        @break
    @case('oTo')
        <x-bs-admin::list.menu-item icon="ri-drag-move-2" :why="$v['ow']" :aria-describedby="'why-'.$v['u'].'-to'" x-on:click="$bsToast({{ $lockToast($v['o']) }})">{{ __('entries.row_move_to') }}</x-bs-admin::list.menu-item>
        @break
    @case('oTrash')
        <x-bs-admin::list.menu-sep />
        <x-bs-admin::list.menu-item icon="ri-delete-bin" danger :why="$v['ow']" x-on:click="$bsToast({{ $lockToast($v['o']) }})">{{ __('entries.action_trash') }}</x-bs-admin::list.menu-item>
        @break
    {{-- a row the member may work on: Xem trên website / Xem trước · Sao chép đường dẫn | Sửa nhanh tiêu đề · Sửa đường dẫn ·
         Thêm trang con · Nhân bản · the page moves | Chuyển vào Thùng rác --}}
    @case('view:1')
    @case('view:0')
        @php
            $live = $kind === 'view:1';
        @endphp
        <x-bs-admin::list.menu-item :icon="$live ? 'ri-external-link' : 'ri-eye'" :data-xm="$live ? 'xv' : null" :href="$v['vh']" target="_blank" rel="noopener" :aria-label="($live ? __('entries.view_on_site') : __('entries.action_preview')).': '.$v['t'].' ('.__('entries.opens_new_tab').')'">{{ $live ? __('entries.view_on_site') : __('entries.action_preview') }}</x-bs-admin::list.menu-item>
        @break
    @case('copy')
        <x-bs-admin::list.menu-item icon="ri-link" data-copy x-on:click="(navigator.clipboard ? navigator.clipboard.writeText({{ $Js::from($v['cu']) }}) : Promise.reject()).then(() => $bsToast({ text: {{ $Js::from(__('entries.link_copied', ['url' => $v['cu']])) }} }), () => $bsToast({ text: {{ $Js::from(__('admin.domains_copy_failed', ['text' => $v['cu']])) }}, stay: true }))">{{ __('entries.copy_link') }}</x-bs-admin::list.menu-item>
        @break
    @case('sep')
        <x-bs-admin::list.menu-sep />
        @break
    @case('quick')
        <x-bs-admin::list.menu-item icon="ri-pencil" x-on:click="$dispatch('list-quick-edit')">{{ __('entries.quick_edit_title') }}</x-bs-admin::list.menu-item>
        @break
    @case('path')
        <x-bs-admin::list.menu-item icon="ri-link" data-path-edit x-show="! vPath" x-on:click="$dispatch('list-quick-slug')">{{ __('entries.edit_path') }}</x-bs-admin::list.menu-item>
        @break
    @case('child')
        <x-bs-admin::list.menu-item icon="ri-add" data-child :href="$v['ch']">{{ __('entries.row_add_child') }}</x-bs-admin::list.menu-item>
        @break
    @case('childWhy')
        <x-bs-admin::list.menu-item icon="ri-add" data-child :why="$v['cw']" x-on:click="$bsToast({{ $lockToast($v['cw']) }})">{{ __('entries.row_add_child') }}</x-bs-admin::list.menu-item>
        @break
    @case('dup')
        <x-bs-admin::list.menu-item icon="ri-file-copy" data-xm="xd" wire:click="duplicate('{{ $v['u'] }}')">{{ __('entries.action_duplicate') }}</x-bs-admin::list.menu-item>
        @break
    @case('up')
        <x-bs-admin::list.menu-item icon="ri-arrow-up" data-move="up" data-repeat wire:click="movePageStep('{{ $v['u'] }}', 'up')">{{ __('entries.row_move_up') }}</x-bs-admin::list.menu-item>
        @break
    @case('down')
        <x-bs-admin::list.menu-item icon="ri-arrow-down" data-move="down" data-repeat wire:click="movePageStep('{{ $v['u'] }}', 'down')">{{ __('entries.row_move_down') }}</x-bs-admin::list.menu-item>
        @break
    {{-- the page moves while the list is not the tree in website order: the reason under the first of the two --}}
    @case('upOff')
        <x-bs-admin::list.menu-item icon="ri-arrow-up" data-move="up" :why="__('entries.move_off_why')" x-on:click="$bsToast({{ $lockToast(__('entries.move_off_why')) }})">{{ __('entries.row_move_up') }}</x-bs-admin::list.menu-item>
        @break
    @case('downOff')
        <x-bs-admin::list.menu-item icon="ri-arrow-down" data-move="down" off x-on:click="$bsToast({{ $lockToast(__('entries.move_off_why')) }})">{{ __('entries.row_move_down') }}</x-bs-admin::list.menu-item>
        @break
    @case('moveTo')
        <x-bs-admin::list.menu-item icon="ri-drag-move-2" data-move="to" x-on:click="$dispatch('entries-mv', { ulid: {{ $Js::from($v['u']) }}, name: {{ $Js::from($v['t']) }} })">{{ __('entries.row_move_to') }}</x-bs-admin::list.menu-item>
        @break
    {{-- locked (the Home page; a colleague's record for a member who may remove only their own; a row somebody else has open), with the reason --}}
    @case('trashLock')
        <x-bs-admin::list.menu-sep data-xm="xt" />
        <x-bs-admin::list.menu-item icon="ri-delete-bin" danger data-xm="xt" :why="$v['tl']" :aria-describedby="'why-'.$v['u'].'-trash'" x-on:click="$bsToast({{ $lockToast($v['tl']) }})">{{ __('entries.action_trash') }}</x-bs-admin::list.menu-item>
        @break
    {{-- at once, with «Hoàn tác» on the message; the server asks first for a page with sub-pages --}}
    @case('trash')
        <x-bs-admin::list.menu-sep data-xm="xt" />
        <x-bs-admin::list.menu-item icon="ri-delete-bin" danger data-xm="xt" data-trash wire:click="trash('{{ $v['u'] }}')">{{ __('entries.action_trash') }}</x-bs-admin::list.menu-item>
        @break

    {{-- the status menu (board 05): «Đổi trạng thái» over the statuses; the row's own is not listed --}}
    @case('panel:st')
        <x-bs-admin::list.menu class="list-stm absolute left-0 z-30 mt-1 w-64 max-w-[calc(100vw-2rem)] rounded-lg border border-border bg-surface p-1 shadow-lg" x-bind:class="up && 'bottom-full mb-1 mt-0'" :label="__('entries.status_menu_label')">
            {{-- the menu's own name says the same, so a screen reader hears it once --}}
            <div class="list-lmh" aria-hidden="true">{{ __('entries.status_menu_label') }}</div>
            {!! \App\Modules\Admin\Support\ListMenuKit::MARK !!}
        </x-bs-admin::list.menu>
        @break
    {{-- «Hủy hẹn giờ», asked first: back to a draft, never published at that time --}}
    @case('unsched')
        <button type="button" role="menuitem" data-unsched x-on:click="$bsConfirm({ icon: 'warning', title: {{ $Js::from(__('entries.unsched_title')) }}, text: {{ $Js::from(__('entries.unsched_text', ['noun' => $noun, 'time' => $v['wt'], 'date' => $v['wd'], 'step' => __('entries.status_draft')])) }}, confirm: {{ $Js::from(__('entries.unsched')) }}, cancel: {{ $Js::from(__('entries.unsched_keep')) }} }).then(ok => { window.bsListFocus?.expect({{ $Js::from($v['u']) }}, 'st', ! ok); ok && $wire.unschedule({{ $Js::from($v['u']) }}) })" class="list-mi rounded">
            <x-bs-admin::status-pill dot status="scheduled" /><span class="min-w-0 [overflow-wrap:anywhere]">{{ __('entries.unsched') }}</span>
        </button>
        @break
    {{-- the live Home page stays published: «Hẹn giờ đăng» greyed, with its reason --}}
    @case('schedHome')
        <button type="button" role="menuitem" aria-disabled="true" data-home-locked="scheduled" x-on:click="$bsToast({{ $lockToast(__('entries.home_sched_why')) }})" class="list-mi rounded">
            <x-bs-admin::status-pill dot status="scheduled" />
            <span class="flex min-w-0 flex-col items-start gap-0.5 [overflow-wrap:anywhere]">
                <span>{{ __('entries.sched_title') }}</span>
                <span class="text-caption text-text-muted">{{ __('entries.home_sched_why') }}</span>
            </span>
        </button>
        @break
    {{-- «Hẹn giờ đăng»: the dialog (one for the list) opens on tomorrow 08:00 of the website's clock --}}
    @case('sched')
        <button type="button" role="menuitem" data-sched x-on:click="$dispatch('entries-sched', {{ $Js::from(['ulid' => $v['u'], 'for' => __('entries.sched_for', ['title' => $v['t']]), 'hint' => __('entries.sched_hint', ['noun' => $noun]), 'value' => $schedDefault]) }})" class="list-mi rounded">
            <x-bs-admin::status-pill dot status="scheduled" /><span class="min-w-0 [overflow-wrap:anywhere]">{{ __('entries.sched_title') }}</span>
        </button>
        @break
    @default
        {{-- a status to move to (opt:<status>), or, on the live Home page, the same greyed with its reason
             (optHome:<status>); in a section the plan does not give, leaving the website is asked first (optRo:archived) --}}
        @php
            [$how, $opt] = explode(':', $kind, 2) + [1 => ''];
            $homeLive = $how === 'optHome';
            $optLabel = $opt === 'archived' ? __('entries.status_menu_archived') : __('entries.status_'.$opt);
            $optNote = $homeLive ? __('entries.home_trash_why') : ($opt === 'archived' ? __('entries.status_menu_archived_hint') : null);
        @endphp
        @if ($homeLive)
            <button type="button" role="menuitem" aria-disabled="true" data-home-locked="{{ $opt }}" x-on:click="$bsToast({{ $lockToast(__('entries.home_trash_why')) }})" class="list-mi rounded">
        @else
            <button type="button" role="menuitem" @if ($opt === 'archived') data-archive @endif x-on:click="@if ($how === 'optRo'){{ $leaveAsk }}.then(ok => ok && $wire.changeStatus(@js($v['u']), @js($opt)))@else$wire.changeStatus(@js($v['u']), @js($opt))@endif" class="list-mi rounded">
        @endif
            <x-bs-admin::status-pill dot :status="$opt" />
            <span class="flex min-w-0 flex-col items-start gap-0.5 [overflow-wrap:anywhere]">
                <span>{{ $optLabel }}</span>
                @if ($optNote)<span class="text-caption text-text-muted">{{ $optNote }}</span>@endif
            </span>
        </button>
@endswitch
