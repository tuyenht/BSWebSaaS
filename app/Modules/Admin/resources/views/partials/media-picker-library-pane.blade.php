{{-- Library tab (handoff screen 8): folder sidebar · toolbar (search/sort/type/format/view) ·
     bulk bar · grid|list · empty state · server-side pager. Receives $mp = mediaPickerState().
     The detail (ⓘ) panel and drag ordering arrive in Phase 4 — no dead affordances until then. --}}
@php($fileGlyph = fn (string $mime): array => str_starts_with($mime, 'video/')
    ? ['ri-film', '#299cdb']
    : (str_starts_with($mime, 'audio/')
        ? ['ri-music-2', '#8b5cf6']
        : ($mime === 'application/pdf' ? ['ri-file-pdf-2', '#f06548'] : ['ri-file-excel-2', '#0ab39c'])))
{{-- Manage mode (the /admin/media page, not the insert picker): clicking a tile opens its detail
     and the checkbox selects for bulk ops; in the picker a tile click IS the pick. Never in trash. --}}
@php($manage = ($pickerManageMode ?? false) && ! $pickerTrash)
@php($folderNames = $mp['folders']->pluck('name', 'id'))
{{-- Support staff signed in for a member never delete files for good: the Trash's buttons stay, greyed, with why (the server refuses it too). --}}
@php($supportLocked = $pickerTrash && app(\App\Modules\Identity\Support\SupportSession::class)->active())
{{-- Below 600px (design 13, phones) the sort, type and format choices leave the toolbar for the «Lọc»
     button and its «Lọc ảnh» sheet; its count says how many differ from how the picker opened. --}}
@php($typeDefault = $imagePickerMode === 'single' ? 'image' : 'all')
@php($filterOn = ($pickerSort !== 'recent' ? 1 : 0) + ($pickerType !== $typeDefault ? 1 : 0) + ($pickerFormat !== 'all' ? 1 : 0))
{{-- Several may be chosen in a gallery and in the Trash; elsewhere a choice replaces the one before (togglePickerItem). --}}
@php($multi = $imagePickerMode === 'gallery' || $pickerTrash ? 'true' : 'false')
<div class="flex min-h-0 flex-1" x-data="{ sheet: false }">

    {{-- Folder sidebar — a rail ≥640px, collapsed into the toolbar dropdown below on narrow screens. --}}
    <div class="hidden w-[calc(184px+var(--user-text-boost)*6)] shrink-0 flex-col gap-0.5 overflow-auto border-r border-border p-[14px_10px] min-[640px]:flex">
        <div class="px-2 pb-1.5 pt-0.5 text-caption font-semibold uppercase tracking-[.05em] text-text-muted">{{ __('media.picker_folders') }}</div>
        <button type="button" wire:click="setPickerFolder(null)"
                class="flex w-full items-center gap-2 rounded-[7px] px-[9px] py-[7px] text-left text-small {{ $pickerFolderId === null ? 'bg-primary/8 font-semibold text-primary-text' : 'font-medium text-text hover:bg-surface-hover' }}">
            <x-bs-admin::icon name="ri-stack" class="size-[15px] shrink-0" />
            <span class="flex-1 truncate">{{ __('media.picker_all_images') }}</span>
            <span class="text-caption {{ $pickerFolderId === null ? 'text-primary-text' : 'text-text-muted' }}">{{ $mp['total'] }}</span>
        </button>
        @foreach ($mp['folders'] as $folder)
            <button type="button" wire:key="mp-folder-{{ $folder->id }}" wire:click="setPickerFolder({{ $folder->id }})"
                    class="flex w-full items-center gap-2 rounded-[7px] {{ $folder->parent_id !== null ? 'ps-[25px]' : 'ps-[9px]' }} pe-[9px] py-[7px] text-left text-small {{ $pickerFolderId === $folder->id ? 'bg-primary/8 font-semibold text-primary-text' : 'font-medium text-text hover:bg-surface-hover' }}">
                <x-bs-admin::icon name="ri-folder-3" class="size-[15px] shrink-0" />
                <span class="flex-1 truncate">{{ $folder->name }}@if ($folder->parent_id !== null)<span class="sr-only">{{ __('media.lib.in_folder', ['name' => $folderNames[$folder->parent_id] ?? '']) }}</span>@endif</span>
                <span class="text-caption {{ $pickerFolderId === $folder->id ? 'text-primary-text' : 'text-text-muted' }}">{{ $folder->media_count }}</span>
            </button>
        @endforeach
        @can('media.folders')
            @if ($pickerNewFolderOpen)
                <div class="mt-1.5 flex flex-col gap-2 rounded-[9px] border border-border-strong bg-surface p-2.5">
                    <input type="text" wire:model.live.debounce.300ms="pickerNewFolderName" wire:keydown.enter="createPickerFolder"
                           placeholder="{{ __('media.picker_folder_name_placeholder') }}" x-init="$el.focus()"
                           class="field block w-full rounded-[7px] border border-border-strong bg-surface px-2 text-text placeholder:text-placeholder focus:border-primary-text">
                    @error('pickerNewFolderName') <p class="text-caption text-danger-text">{{ $message }}</p> @enderror

                    {{-- Slug preview /{slug}; the pencil opens it for hand-editing (freezes auto-derive). --}}
                    @if ($pickerNewFolderSlugEdited)
                        <div class="flex items-center gap-1.5 text-caption">
                            <x-bs-admin::icon name="ri-link" class="size-3 shrink-0 text-body-muted" />
                            <span class="text-body-muted">/</span>
                            <input type="text" wire:model.live.debounce.300ms="pickerNewFolderSlug"
                                   class="field field-row min-w-0 flex-1 rounded border border-border-strong bg-surface px-1.5 font-semibold text-primary-text focus:border-primary-text">
                        </div>
                    @elseif ($pickerNewFolderSlug !== '')
                        <div class="flex min-w-0 items-center gap-1.5 text-caption text-text-muted">
                            <x-bs-admin::icon name="ri-link" class="size-3 shrink-0" />
                            <span class="truncate font-semibold text-accent">/{{ $pickerNewFolderSlug }}</span>
                            <button type="button" wire:click="editPickerFolderSlug" title="{{ __('media.picker_folder_slug_edit') }}"
                                    class="hit-area grid size-tap-cell shrink-0 place-items-center rounded text-text-muted hover:text-primary-text">
                                <x-bs-admin::icon name="ri-pencil" class="size-3" />
                            </button>
                        </div>
                    @endif
                    @if ($pickerNewFolderSlugFallback)
                        <p class="text-caption leading-tight text-warning-text">{{ __('media.picker_folder_slug_fallback') }}</p>
                    @endif

                    <div class="flex gap-1">
                        <button type="button" wire:click="createPickerFolder"
                                class="flex-1 rounded-[7px] bg-primary px-2 py-1 text-caption font-semibold text-white">{{ __('media.picker_folder_create') }}</button>
                        <button type="button" wire:click="$set('pickerNewFolderOpen', false)"
                                class="rounded-[7px] border border-border-strong px-2 py-1 text-caption text-text-muted">{{ __('media.picker_cancel') }}</button>
                    </div>
                </div>
            @else
                <button type="button" wire:click="$set('pickerNewFolderOpen', true)"
                        class="mt-1.5 flex w-full items-center gap-2 rounded-[7px] border border-dashed border-placeholder bg-transparent px-[9px] py-2 text-small text-text-muted hover:border-primary-text hover:text-primary-text">
                    <x-bs-admin::icon name="ri-add" class="size-[15px]" />{{ __('media.picker_new_folder') }}
                </button>
            @endif
        @endcan

        {{-- System "folder": the Trash (onlyTrashed) — a virtual entry, not a media_folders row. --}}
        @canany(['media.delete.own', 'media.delete.any'])
            <div class="mt-2 border-t border-border pt-2">
                <button type="button" wire:click="openPickerTrash"
                        class="flex w-full items-center gap-2 rounded-[7px] px-[9px] py-[7px] text-left text-small {{ $pickerTrash ? 'bg-danger-base/8 font-semibold text-danger-text' : 'font-medium text-text hover:bg-surface-hover' }}">
                    <x-bs-admin::icon name="ri-delete-bin" class="size-[15px] shrink-0" />
                    <span class="flex-1 truncate">{{ __('media.picker_trash') }}</span>
                    <span class="text-caption {{ $pickerTrash ? 'text-danger-text' : 'text-text-muted' }}">{{ $mp['trashTotal'] }}</span>
                </button>
            </div>
        @endcanany
    </div>

    {{-- Main column --}}
    <div class="flex min-h-0 min-w-0 flex-1 flex-col">

        {{-- Toolbar. In the trash view the folder/sort/type/format selects are hidden (trash is a
             flat onlyTrashed set) — just search + view + an "empty trash" action. --}}
        <div class="flex shrink-0 flex-wrap items-center gap-[9px] border-b border-border px-4 py-3">
            @unless ($pickerTrash)
                {{-- Folder picker on narrow screens (the sidebar rail is hidden <640px). --}}
                <select wire:model.live="pickerFolderId" class="field max-w-full cursor-pointer rounded-lg border border-border-strong bg-surface px-2.5 text-text min-[640px]:hidden" aria-label="{{ __('media.picker_folders') }}">
                    <option value="">{{ __('media.picker_all_images') }} ({{ $mp['total'] }})</option>
                    @foreach ($mp['folders'] as $folder)
                        <option value="{{ $folder->id }}">{{ $folder->parent_id !== null ? "\u{00A0}\u{00A0}\u{00A0}\u{00A0}" : '' }}{{ $folder->name }}{{ $folder->parent_id !== null ? __('media.lib.in_folder', ['name' => $folderNames[$folder->parent_id] ?? '']) : '' }} ({{ $folder->media_count }})</option>
                    @endforeach
                </select>
            @endunless
            <div class="relative min-w-[150px] flex-1">
                <x-bs-admin::icon name="ri-search" class="absolute left-[11px] top-1/2 size-[15px] -translate-y-1/2 text-body-muted" />
                <input type="search" wire:model.live.debounce.250ms="pickerSearch" placeholder="{{ __('media.picker_search_placeholder') }}"
                       class="field block w-full rounded-lg border border-border-strong bg-surface pl-[34px] pr-3 text-text placeholder:text-placeholder focus:border-primary-text">
            </div>
            @unless ($pickerTrash)
                <button type="button" data-mp-filter x-on:click="sheet = true" aria-haspopup="dialog" x-bind:aria-expanded="sheet ? 'true' : 'false'"
                        aria-label="{{ $filterOn > 0 ? __('media.picker_filter_aria_on', ['count' => $filterOn]) : __('media.picker_filter_aria') }}"
                        class="hidden min-h-control shrink-0 items-center gap-1.5 rounded-full border border-transparent bg-primary-text/7 px-3.5 text-body font-medium text-text hover:bg-primary-text/12 max-[599.98px]:inline-flex">
                    <x-bs-admin::icon name="ri-filter-3" class="size-ic" />{{ __('media.picker_filter') }}
                    @if ($filterOn > 0)
                        <span class="inline-flex min-h-5 min-w-5 items-center justify-center rounded-full bg-primary px-1.5 text-caption font-semibold text-white">{{ $filterOn }}</span>
                    @endif
                </button>
                <select wire:model.live="pickerSort" class="field cursor-pointer rounded-lg border border-border-strong bg-surface px-2.5 text-text max-[599.98px]:hidden" aria-label="{{ __('media.picker_sort_label') }}">
                    <option value="recent">{{ __('media.picker_sort_recent') }}</option>
                    <option value="oldest">{{ __('media.picker_sort_oldest') }}</option>
                    <option value="nameAsc">{{ __('media.picker_sort_name_asc') }}</option>
                    <option value="nameDesc">{{ __('media.picker_sort_name_desc') }}</option>
                    <option value="sizeDesc">{{ __('media.picker_sort_size_desc') }}</option>
                    <option value="sizeAsc">{{ __('media.picker_sort_size_asc') }}</option>
                    <option value="ext">{{ __('media.picker_sort_ext') }}</option>
                </select>
                <select wire:model.live="pickerType" class="field cursor-pointer rounded-lg border border-border-strong bg-surface px-2.5 text-text max-[599.98px]:hidden" aria-label="{{ __('media.picker_type_label') }}">
                    <option value="all">{{ __('media.picker_type_all') }}</option>
                    <option value="image">{{ __('media.picker_type_image') }}</option>
                    <option value="video">{{ __('media.picker_type_video') }}</option>
                    <option value="audio">{{ __('media.picker_type_audio') }}</option>
                    <option value="doc">{{ __('media.picker_type_doc') }}</option>
                    <option value="used">{{ __('media.picker_type_used') }}</option>
                    <option value="unused">{{ __('media.picker_type_unused') }}</option>
                </select>
                <select wire:model.live="pickerFormat" class="field cursor-pointer rounded-lg border border-border-strong bg-surface px-2.5 text-text max-[599.98px]:hidden" aria-label="{{ __('media.picker_format_label') }}">
                    <option value="all">{{ __('media.picker_format_all') }}</option>
                    @foreach ($mp['formats'] as $ext)
                        <option value="{{ $ext }}">{{ strtoupper($ext) }}</option>
                    @endforeach
                </select>
            @else
                @if (! $mp['page']->isEmpty() && auth()->user()?->can('media.purge'))
                    @if ($supportLocked)
                        <span class="w-full text-small text-text-muted" role="note">{{ __('admin.support.locked') }}</span>
                    @endif
                    <button type="button"
                            @if ($supportLocked) aria-disabled="true" title="{{ __('admin.support.locked') }}" @else x-on:click="$bsConfirm({ icon: 'trash-danger', text: @js(__('media.picker_trash_empty_confirm')), confirm: @js(__('media.picker_trash_empty')), cancel: @js(__('media.picker_cancel')) }).then(ok => ok && $wire.emptyPickerTrash())" @endif
                            class="aria-disabled:opacity-60 inline-flex items-center gap-1.5 rounded-lg border border-danger-base/25 bg-surface px-3 py-2 text-small font-semibold text-danger-text">
                        <x-bs-admin::icon name="ri-delete-bin" class="size-3.5" />{{ __('media.picker_trash_empty') }}
                    </button>
                @endif
            @endunless
            <div class="flex rounded-lg border border-border-strong">
                <button type="button" wire:click="setPickerView('grid')" title="{{ __('media.picker_view_grid') }}"
                        class="hit-area flex size-control items-center justify-center first:rounded-s-[calc(var(--radius-lg)-1px)] last:rounded-e-[calc(var(--radius-lg)-1px)] {{ $pickerView === 'grid' ? 'bg-primary text-white' : 'bg-surface text-text-muted' }}">
                    <x-bs-admin::icon name="ri-grid" class="size-[15px]" />
                </button>
                <button type="button" wire:click="setPickerView('list')" title="{{ __('media.picker_view_list') }}"
                        class="hit-area flex size-control items-center justify-center first:rounded-s-[calc(var(--radius-lg)-1px)] last:rounded-e-[calc(var(--radius-lg)-1px)] {{ $pickerView === 'list' ? 'bg-primary text-white' : 'bg-surface text-text-muted' }}">
                    <x-bs-admin::icon name="ri-list-check-2" class="size-[15px]" />
                </button>
            </div>
        </div>

        {{-- Bulk-selection bar. Trash mode swaps Move/Delete for Restore/Delete-permanently. --}}
        @if ($pickerSelected !== [])
            <div class="flex shrink-0 flex-wrap items-center gap-2.5 border-b border-border {{ $pickerTrash ? 'bg-danger-base/4' : 'bg-primary/4' }} px-4 py-[9px]">
                <span class="text-small font-semibold {{ $pickerTrash ? 'text-danger-text' : 'text-primary-text' }}">{{ __('media.picker_selected_count', ['count' => count($pickerSelected)]) }}</span>
                <div class="relative ml-auto flex flex-wrap justify-end gap-1.5">
                    @if ($pickerTrash)
                        @canany(['media.delete.own', 'media.delete.any'])
                            <button type="button" wire:click="restorePickerSelection"
                                    class="inline-flex items-center gap-1.5 rounded-[7px] border border-success-base/30 bg-surface px-[11px] py-1.5 text-caption font-medium text-success-text">
                                <x-bs-admin::icon name="ri-refresh" class="size-[13px]" />{{ __('media.picker_trash_restore') }}
                            </button>
                        @endcanany
                        @can('media.purge')
                            <button type="button"
                                    @if ($supportLocked) aria-disabled="true" title="{{ __('admin.support.locked') }}" @else x-on:click="$bsConfirm({ icon: 'trash-danger', text: @js(__('media.picker_trash_purge_confirm', ['count' => count($pickerSelected)])), confirm: @js(__('media.picker_trash_purge')), cancel: @js(__('media.picker_cancel')) }).then(ok => ok && $wire.purgePickerSelection())" @endif
                                    class="aria-disabled:opacity-60 inline-flex items-center gap-1.5 rounded-[7px] border border-danger-base/25 bg-surface px-[11px] py-1.5 text-caption text-danger-text">
                                <x-bs-admin::icon name="ri-delete-bin" class="size-[13px]" />{{ __('media.picker_trash_purge') }}
                            </button>
                        @endcan
                    @else
                        @can('media.upload')
                            {{-- on a phone the menu hangs from the whole group: from this button it would leave the dialog on the left --}}
                            <div class="relative max-[639.98px]:static" x-data="{ open: false }" x-on:click.outside="open = false">
                                <button type="button" x-on:click="open = !open"
                                        class="inline-flex items-center gap-1.5 rounded-[7px] border border-border-strong bg-surface px-[11px] py-1.5 text-caption text-text">
                                    <x-bs-admin::icon name="ri-folder-transfer" class="size-[13px]" />{{ __('media.picker_move') }}
                                </button>
                                <div class="absolute right-0 top-full z-10 mt-1 max-h-56 w-48 overflow-auto rounded-lg border border-border bg-surface py-1 shadow-card" x-show="open" x-cloak>
                                    <button type="button" wire:click="pickerBulkMove(null)" x-on:click="open = false"
                                            class="block w-full px-3 py-1.5 text-left text-small text-text hover:bg-surface-hover">{{ __('media.picker_move_root') }}</button>
                                    @foreach ($mp['folders'] as $folder)
                                        <button type="button" wire:key="mp-move-{{ $folder->id }}" wire:click="pickerBulkMove({{ $folder->id }})" x-on:click="open = false"
                                                class="block w-full truncate {{ $folder->parent_id !== null ? 'ps-7' : 'ps-3' }} pe-3 py-1.5 text-left text-small text-text hover:bg-surface-hover">{{ $folder->name }}@if ($folder->parent_id !== null)<span class="sr-only">{{ __('media.lib.in_folder', ['name' => $folderNames[$folder->parent_id] ?? '']) }}</span>@endif</button>
                                    @endforeach
                                </div>
                            </div>
                        @endcan
                        @canany(['media.delete.own', 'media.delete.any'])
                            <button type="button"
                                    x-on:click="$bsConfirm({ icon: 'trash', text: @js(__('media.picker_delete_confirm', ['count' => count($pickerSelected)])), confirm: @js(__('media.picker_delete')), cancel: @js(__('media.picker_cancel')) }).then(ok => ok && $wire.pickerBulkDelete())"
                                    class="inline-flex items-center gap-1.5 rounded-[7px] border border-danger-base/20 bg-surface px-[11px] py-1.5 text-caption text-danger-text">
                                <x-bs-admin::icon name="ri-delete-bin" class="size-[13px]" />{{ __('media.picker_delete') }}
                            </button>
                        @endcanany
                    @endif
                    <button type="button" wire:click="clearPickerSelection"
                            class="rounded-[7px] border border-border-strong bg-surface px-[11px] py-1.5 text-caption text-text-muted">{{ __('media.picker_clear') }}</button>
                </div>
            </div>
        @endif

        {{-- the chosen files that stayed out of the Trash, one line for each reason --}}
        @if (is_string(session('media-notice')))
            <div role="status" class="flex flex-col gap-1 px-3 py-2 text-small text-text">
                @foreach (explode("\n", session('media-notice')) as $line)
                    <x-bs-admin::confirm-line>{{ $line }}</x-bs-admin::confirm-line>
                @endforeach
            </div>
        @endif

        {{-- Items --}}
        <div class="min-h-0 flex-1 overflow-auto p-4">
            @if ($mp['page']->isEmpty())
                <div class="px-5 py-[50px] text-center text-placeholder">
                    <x-bs-admin::icon name="{{ $pickerTrash ? 'ri-delete-bin' : 'ri-image-2' }}" class="mx-auto size-10" />
                    <div class="mt-2.5 text-body text-text-muted">{{ $pickerTrash ? __('media.picker_trash_empty_state') : __('media.picker_empty') }}</div>
                </div>
            @elseif ($pickerView === 'grid')
                {{-- The «Chi tiết» buttons lie over their tiles from a layer beside the listbox: an option may hold no control. --}}
                <div wire:key="mp-grid" x-data="bsPickList" x-on:focusin="focusin($event)" x-on:focusout="focusout($event)" x-on:keydown="keydown($event)" class="relative">
                <div role="listbox" aria-multiselectable="{{ $multi }}" aria-label="{{ __('media.picker_grid_label') }}"
                     class="grid grid-cols-[repeat(auto-fill,minmax(118px,1fr))] gap-3">
                    @foreach ($mp['page'] as $m)
                        @php($picked = in_array($m->id, $pickedIds ?? [], true))
                        @php($selected = in_array($m->id, $pickerSelected, true))
                        {{-- The square is the listbox option (a click, Enter or Space picks it; bsPickList moves between
                             options). --}}
                        <div wire:key="mp-item-{{ $m->id }}" @class(['relative aspect-square cursor-pointer rounded-[11px]', 'pointer-events-none opacity-60' => $picked])
                             role="option" aria-selected="{{ $selected ? 'true' : 'false' }}" aria-label="{{ $m->original_filename }}" data-mpid="{{ $m->ulid }}" tabindex="{{ $loop->first ? '0' : '-1' }}" title="{{ $m->original_filename }}"
                             @if ($picked) aria-disabled="true" @else wire:click="{{ $manage ? "openPickerDetail('{$m->ulid}')" : "togglePickerItem({$m->id})" }}" @endif>
                            <div class="absolute inset-0 overflow-hidden rounded-[11px] border border-border bg-surface-hover">
                            @if (str_starts_with($m->mime, 'image/'))
                                <img src="{{ $mp['urls']->url($m->storage_key, 320) }}" alt="{{ $m->original_filename }}" loading="lazy"
                                     class="absolute inset-0 size-full object-cover"
                                     onerror="this.style.display='none'; this.nextElementSibling.style.display='flex'">
                                <span class="absolute inset-0 items-center justify-center p-1 text-center text-caption leading-tight text-text-muted" style="display:none">{{ $m->original_filename }}</span>
                            @else
                                @php([$glyph, $glyphColor] = $fileGlyph($m->mime))
                                <span class="absolute inset-0 flex items-center justify-center" style="background: {{ $glyphColor }}14;">
                                    <x-bs-admin::icon :name="$glyph" class="size-[34px]" style="color: {{ $glyphColor }}" />
                                </span>
                            @endif
                            <span class="absolute inset-x-0 bottom-0 truncate bg-gradient-to-t from-black/55 to-transparent px-2 pb-1.5 pt-3.5 text-left text-caption text-white">{{ $m->original_filename }}</span>
                            {{-- Selected = primary tint wash + a filled check badge that reads clearly on any
                                 image; unselected = a subtle ring that darkens on hover (touch-friendly). --}}
                            @if ($selected)
                                <span class="pointer-events-none absolute inset-0 rounded-[11px] bg-admin-primary/25"></span>
                                <span class="pointer-events-none absolute inset-0 rounded-[11px] border-[3px] border-accent"></span>
                            {{-- "Currently viewing" (manage-mode detail open on this tile): a soft ring, distinct
                                 from the solid selected border, so you can see which one the panel is showing. --}}
                            @elseif (($pickerDetailUlid ?? null) === $m->ulid)
                                <span class="pointer-events-none absolute inset-0 rounded-[11px] bg-admin-primary/10"></span>
                                <span class="pointer-events-none absolute inset-0 rounded-[11px] ring-2 ring-inset ring-admin-primary/60"></span>
                            @endif
                            </div>
                            @php($checkClass = 'absolute right-[7px] top-[7px] flex size-[22px] items-center justify-center rounded-full border-2 transition-transform '.($selected || $picked ? 'scale-110 border-white bg-admin-primary text-white shadow-md' : 'border-white bg-black/25 text-white/0'))
                            @if ($manage)
                                {{-- Manage mode: the checkbox is the SELECT affordance (tile click = detail). --}}
                                <button type="button" wire:click.stop="togglePickerItem({{ $m->id }})" class="{{ $checkClass }} {{ $selected ? '' : 'hover:bg-black/45 hover:text-white/70' }}">
                                    <x-bs-admin::icon name="ri-check" class="size-3.5" />
                                </button>
                            @else
                                <span class="pointer-events-none {{ $checkClass }}"><x-bs-admin::icon name="ri-check" class="size-3.5" /></span>
                            @endif
                        </div>
                    @endforeach
                </div>
                    {{-- ⓘ only in the picker (manage-mode tile click already opens detail; trash hides it). The same grid as
                         the tiles, so each button keeps its corner. --}}
                    @unless ($pickerTrash || $manage)
                        <div class="pointer-events-none absolute inset-0 grid grid-cols-[repeat(auto-fill,minmax(118px,1fr))] content-start gap-3">
                            @foreach ($mp['page'] as $m)
                                <div wire:key="mp-info-{{ $m->id }}" @class(['relative aspect-square', 'opacity-60' => in_array($m->id, $pickedIds ?? [], true)])>
                                    <button type="button" wire:click.stop="openPickerDetail('{{ $m->ulid }}')" data-mp-of="{{ $m->ulid }}" title="{{ __('media.picker_detail') }}" tabindex="{{ $loop->first ? '0' : '-1' }}"
                                            aria-label="{{ __('media.picker_detail') }}"
                                            class="group pointer-events-auto absolute start-[3px] top-[3px] grid size-control any-pointer-coarse:size-hit place-items-center">
                                        <span class="grid size-[calc(1.375rem+var(--user-text-boost))] place-items-center rounded-md bg-black/30 text-white transition-colors group-hover:bg-black/50">
                                            <x-bs-admin::icon name="ri-information" class="size-3.5" />
                                        </span>
                                    </button>
                                </div>
                            @endforeach
                        </div>
                    @endunless
                </div>
            @else
                <div class="mp-rows flex flex-col gap-0.5">
                    <div class="flex items-center gap-3 px-2.5 py-[7px] text-caption font-semibold uppercase tracking-[.03em] text-text-muted">
                        <span class="w-[22px] shrink-0"></span><span class="w-[42px] shrink-0"></span>
                        <span class="min-w-0 flex-1">{{ __('media.picker_col_name') }}</span>
                        <span class="mp-more-col w-[calc(100px+var(--user-text-boost)*6)] shrink-0 max-[599.98px]:hidden">{{ __('media.picker_col_dims') }}</span>
                        <span class="mp-more-col w-[calc(70px+var(--user-text-boost)*2)] shrink-0">{{ __('media.picker_col_size') }}</span>
                        <span class="w-[calc(52px+var(--user-text-boost)*4)] shrink-0 max-[599.98px]:hidden">{{ __('media.picker_col_type') }}</span>
                        <span class="w-control-row shrink-0"></span>{{-- above the ⓘ's place, so each title stands over its column --}}
                    </div>
                    <div wire:key="mp-list" x-data="bsPickList" x-on:focusin="focusin($event)" x-on:focusout="focusout($event)" x-on:keydown="keydown($event)" class="relative">
                    <div role="listbox" aria-multiselectable="{{ $multi }}" aria-label="{{ __('media.picker_list_label') }}" class="flex flex-col gap-0.5">
                    @foreach ($mp['page'] as $m)
                        @php($picked = in_array($m->id, $pickedIds ?? [], true))
                        @php($selected = in_array($m->id, $pickerSelected, true))
                        @php($viewing = ($pickerDetailUlid ?? null) === $m->ulid)
                        <div wire:key="mp-row-{{ $m->id }}"
                                role="option" aria-selected="{{ $selected ? 'true' : 'false' }}" aria-label="{{ $m->original_filename }}" data-mpid="{{ $m->ulid }}" tabindex="{{ $loop->first ? '0' : '-1' }}"
                                @if ($picked) aria-disabled="true" @else wire:click="{{ $manage ? "openPickerDetail('{$m->ulid}')" : "togglePickerItem({$m->id})" }}" @endif
                                @class(['flex cursor-pointer items-center gap-3 rounded-[9px] px-2.5 py-2 text-left', 'bg-primary/10 shadow-[inset_3px_0_0_var(--color-primary)]' => $selected, 'bg-primary/5 shadow-[inset_2px_0_0_var(--color-primary)]' => $viewing && ! $selected, 'hover:bg-surface-hover' => ! $selected && ! $viewing, 'pointer-events-none opacity-60' => $picked])>
                            @php($rowCheckClass = 'flex size-[22px] shrink-0 items-center justify-center rounded-md border-[1.5px] '.($selected || $picked ? 'border-admin-primary bg-admin-primary text-white' : 'border-placeholder bg-surface text-transparent'))
                            @if ($manage)
                                <button type="button" wire:click.stop="togglePickerItem({{ $m->id }})" class="{{ $rowCheckClass }}">
                                    <x-bs-admin::icon name="ri-check" class="size-3" />
                                </button>
                            @endif
                            @unless ($manage)
                                <span class="{{ $rowCheckClass }}"><x-bs-admin::icon name="ri-check" class="size-3" /></span>
                            @endunless
                            <span class="size-[42px] shrink-0 overflow-hidden rounded-lg bg-surface-hover">
                                @if (str_starts_with($m->mime, 'image/'))
                                    <img src="{{ $mp['urls']->url($m->storage_key, 320) }}" alt="" loading="lazy" class="size-full object-cover" onerror="this.style.display='none'">
                                @else
                                    @php([$glyph, $glyphColor] = $fileGlyph($m->mime))
                                    <span class="flex size-full items-center justify-center" style="background: {{ $glyphColor }}14;">
                                        <x-bs-admin::icon :name="$glyph" class="size-5" style="color: {{ $glyphColor }}" />
                                    </span>
                                @endif
                            </span>
                            {{-- in a narrow list at a larger text size, file size and dimensions move under the name (admin-upload.css) --}}
                            <span class="min-w-0 flex-1 text-small text-text"><span class="block truncate">{{ $m->original_filename }}</span><span class="mp-more-sub truncate text-caption text-text-muted">{{ \App\Modules\Shared\Support\Bytes::size((int) $m->size) }}@if ($m->width !== null)<span class="max-[599.98px]:hidden"> · {{ $m->width }} × {{ $m->height }}</span>@endif</span></span>
                            <span class="mp-more-col w-[calc(100px+var(--user-text-boost)*6)] shrink-0 whitespace-nowrap text-small max-[599.98px]:hidden text-text-muted">{{ $m->width !== null ? $m->width.' × '.$m->height : '—' }}</span>
                            <span class="mp-more-col w-[calc(70px+var(--user-text-boost)*2)] shrink-0 whitespace-nowrap text-small text-text-muted">{{ \App\Modules\Shared\Support\Bytes::size((int) $m->size) }}</span>
                            <span class="w-[calc(52px+var(--user-text-boost)*4)] shrink-0 whitespace-nowrap max-[599.98px]:hidden"><span class="rounded-[5px] bg-primary/8 px-[7px] py-0.5 text-caption font-semibold uppercase text-primary-text">{{ $m->extLabel() }}</span></span>
                            {{-- the ⓘ's place (none in the Trash): the button itself is in the layer beside the listbox --}}
                            <span class="size-control-row shrink-0"></span>
                        </div>
                    @endforeach
                    </div>
                        {{-- As the grid's: beside the listbox, one equal share per row. Every cell of a row stays on one
                             line, so all rows are equally high and each button is on its own row. --}}
                        @unless ($pickerTrash)
                            <div class="pointer-events-none absolute inset-0 flex flex-col gap-0.5">
                                @foreach ($mp['page'] as $m)
                                    <div wire:key="mp-info-{{ $m->id }}" @class(['flex flex-1 items-center justify-end px-2.5', 'opacity-60' => in_array($m->id, $pickedIds ?? [], true)])>
                                        <button type="button" wire:click.stop="openPickerDetail('{{ $m->ulid }}')" data-mp-of="{{ $m->ulid }}" title="{{ __('media.picker_detail') }}" tabindex="{{ $loop->first ? '0' : '-1' }}"
                                                aria-label="{{ __('media.picker_detail') }}"
                                                class="hit-area pointer-events-auto flex size-control-row shrink-0 items-center justify-center rounded text-text-muted hover:text-primary-text">
                                            <x-bs-admin::icon name="ri-information" class="size-4" />
                                        </button>
                                    </div>
                                @endforeach
                            </div>
                        @endunless
                    </div>
                </div>
            @endif
        </div>

        {{-- Server-side pager --}}
        @if ($mp['page']->lastPage() > 1)
            <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-4 py-2">
                <span class="text-caption text-text-muted">{{ __('media.picker_page_of', ['page' => $mp['page']->currentPage(), 'pages' => $mp['page']->lastPage()]) }}</span>
                <button type="button" wire:click="pickerPrev" aria-disabled="{{ $mp['page']->onFirstPage() ? 'true' : 'false' }}" title="{{ __('media.picker_prev') }}"
                        class="pager-link border border-border-strong text-text-muted aria-disabled:opacity-40">
                    <x-bs-admin::icon name="chevron-left" class="size-3.5" />
                </button>
                <button type="button" wire:click="pickerNext" aria-disabled="{{ $mp['page']->hasMorePages() ? 'false' : 'true' }}" title="{{ __('media.picker_next') }}"
                        class="pager-link border border-border-strong text-text-muted aria-disabled:opacity-40">
                    <x-bs-admin::icon name="chevron-right" class="size-3.5" />
                </button>
            </div>
        @endif
    </div>

    {{-- «Lọc ảnh» (design 13, phones): a sheet from the bottom over the picker, its own Esc and Tab
         loop; «Bỏ lọc» puts sort, type and format back as the picker opened, «Xong» closes it. --}}
    @unless ($pickerTrash)
        <div x-show="sheet" x-cloak class="fixed inset-0 z-[95] flex items-end bg-black/45" x-on:click.self="sheet = false" x-on:keydown.escape.stop="sheet = false">
                <div role="dialog" aria-modal="true" aria-labelledby="mp-fsh-t" x-trap.inert="$drawn(sheet)" data-mp-sheet
                     class="flex max-h-[85%] w-full flex-col gap-3 overflow-auto rounded-t-xl bg-surface px-4 pb-[calc(0.75rem+env(safe-area-inset-bottom,0px))] pt-3">
                    <div class="flex items-center gap-2">
                        <h2 id="mp-fsh-t" class="m-0 min-w-0 flex-1 text-lead font-semibold text-text-strong">{{ __('media.picker_filter_title') }}</h2>
                        <button type="button" x-on:click="sheet = false" title="{{ __('admin.dismiss') }}" aria-label="{{ __('admin.dismiss') }}"
                                class="hit-area flex size-control items-center justify-center rounded-lg text-text-muted hover:bg-surface-hover hover:text-text">
                            <x-bs-admin::icon name="ri-close" class="size-ic" />
                        </button>
                    </div>
                    <label class="flex flex-col gap-1.5 text-small font-semibold text-text-strong">{{ __('media.picker_sort_label') }}
                        <select wire:model.live="pickerSort" class="field w-full cursor-pointer rounded border border-border-input bg-surface px-2.5 font-normal text-text">
                            <option value="recent">{{ __('media.picker_sort_recent') }}</option>
                            <option value="oldest">{{ __('media.picker_sort_oldest') }}</option>
                            <option value="nameAsc">{{ __('media.picker_sort_name_asc') }}</option>
                            <option value="nameDesc">{{ __('media.picker_sort_name_desc') }}</option>
                            <option value="sizeDesc">{{ __('media.picker_sort_size_desc') }}</option>
                            <option value="sizeAsc">{{ __('media.picker_sort_size_asc') }}</option>
                            <option value="ext">{{ __('media.picker_sort_ext') }}</option>
                        </select>
                    </label>
                    <label class="flex flex-col gap-1.5 text-small font-semibold text-text-strong">{{ __('media.picker_type_label') }}
                        <select wire:model.live="pickerType" class="field w-full cursor-pointer rounded border border-border-input bg-surface px-2.5 font-normal text-text">
                            <option value="all">{{ __('media.picker_type_all') }}</option>
                            <option value="image">{{ __('media.picker_type_image') }}</option>
                            <option value="video">{{ __('media.picker_type_video') }}</option>
                            <option value="audio">{{ __('media.picker_type_audio') }}</option>
                            <option value="doc">{{ __('media.picker_type_doc') }}</option>
                            <option value="used">{{ __('media.picker_type_used') }}</option>
                            <option value="unused">{{ __('media.picker_type_unused') }}</option>
                        </select>
                    </label>
                    <label class="flex flex-col gap-1.5 text-small font-semibold text-text-strong">{{ __('media.picker_format_label') }}
                        <select wire:model.live="pickerFormat" class="field w-full cursor-pointer rounded border border-border-input bg-surface px-2.5 font-normal text-text">
                            <option value="all">{{ __('media.picker_format_all') }}</option>
                            @foreach ($mp['formats'] as $ext)
                                <option value="{{ $ext }}">{{ strtoupper($ext) }}</option>
                            @endforeach
                        </select>
                    </label>
                    <div class="flex gap-2 pt-1">
                        <button type="button" x-on:click="$wire.pickerSort = 'recent'; $wire.pickerType = @js($typeDefault); $wire.pickerFormat = 'all'; $wire.$commit()"
                                class="min-h-control flex-[1_1_0] rounded border border-border-input bg-surface px-3 text-body font-semibold text-text hover:bg-surface-hover">{{ __('media.picker_filter_clear') }}</button>
                        <button type="button" x-on:click="sheet = false"
                                class="min-h-control flex-[1_1_0] rounded border-0 bg-primary px-3 text-body font-semibold text-white">{{ __('media.picker_filter_done', ['count' => \Illuminate\Support\Number::format($mp['page']->total(), locale: app()->getLocale())]) }}</button>
                    </div>
                </div>
        </div>
    @endunless
</div>
