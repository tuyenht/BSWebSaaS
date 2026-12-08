{{-- Media picker v2 (docs/design_handoff_media_picker — screens 0/1/8). Included by every host
     component that `use`s WithMediaLibraryPicker; all state/actions live on that trait, so the
     host's own render() needs nothing. Contract kept from v1: openImagePicker(mode) opens it,
     insert dispatches `admin-editor-insert-image` (editor) / addGalleryImage() (gallery) / pickedSingleImage() (single).
     The host's already-attached gallery items are marked through its pickerPickedIds().
     Focus (design 13, as board 07 opens it): the first control takes it on open, Tab stays inside,
     Esc closes, and on close it goes back to the button that opened the picker — or, when that button
     is gone or hidden (an empty slot that now shows its picture), to the opener's [data-picker-home]
     area: its visible [data-picker-focus] button («Đổi ảnh»), else its first visible button. Without media.upload there is no upload tab (design 13 tabs="library").
     The picker is a Livewire island: its own actions (and an opener marked wire:island="mediaPicker")
     redraw only the picker, not the host page; an action that changes the host (a pick, an insert, a
     file trashed) redraws both. ✕, «Hủy», Escape and the backdrop hide it in the browser at once
     (`shut`) and tell the server without a redraw; each open is keyed afresh, so a late answer to an
     earlier click never brings a closed picker back. Variables from the including view do not reach
     an island: the partial asks the host ($this) for what it needs. --}}
@island(name: 'mediaPicker', always: true)
@php($mp = $this->mediaPickerState())
{{-- The picker's frame (design 13, «Khi vừa bấm mở hộp»): the browser shows it the moment an opener
     is clicked (resources/js/admin-picker-wait.js) and the picker is drawn over it when the server
     answers. Its words are fixed, so the title, the two tabs and «Hủy» are there at once; the body is
     grey blocks where the library will be (every open lands on the library tab), with no counts.
     data-state (set in the browser): loading → slow after 8 s («Tải lại») → failed when the request
     fails («Thử lại» / «Đóng»). Escape, ✕, «Hủy», «Đóng» or a click beside it hides it, and a picker
     that arrives after that closes at once. Only for who may open the picker (media.view, as
     openImagePicker checks). --}}
@can('media.view')
@php($waitUpload = auth()->user()?->can('media.upload') ?? false)
<div data-picker-wait hidden wire:key="media-picker-wait" wire:ignore.self data-state="loading"
     class="group fixed inset-0 z-90 flex items-center justify-center bg-black/50 p-4 max-[599.98px]:p-0"
     role="dialog" aria-modal="true" aria-busy="true" aria-label="{{ __('media.picker_title') }}">
    <div class="flex h-[min(660px,calc(100dvh-2rem))] w-[min(1040px,calc(100vw-2rem))] flex-col overflow-hidden rounded-[14px] border border-border-strong bg-surface text-sm text-text shadow-[0_24px_60px_-22px_rgba(56,65,74,0.4)] max-[599.98px]:h-dvh max-[599.98px]:w-full max-[599.98px]:rounded-none max-[599.98px]:border-0">
        <div class="flex shrink-0 items-center justify-between gap-4 px-5 pb-[9px] pt-[15px]">
            <div class="flex items-center gap-3">
                <div class="flex size-[34px] items-center justify-center rounded-[9px] bg-admin-primary/8">
                    <x-bs-admin::icon name="ri-image-add" class="size-[19px] text-accent" />
                </div>
                <div class="flex flex-col gap-px">
                    <span class="text-[15.5px] font-semibold leading-tight text-heading">{{ __('media.picker_title') }}</span>
                    <span class="text-xs text-text-muted">{{ $waitUpload ? __('media.picker_subtitle') : __('media.picker_subtitle_library') }}</span>
                </div>
            </div>
            <button type="button" data-wait-close title="{{ __('admin.dismiss') }}"
                    class="hit-area flex size-control items-center justify-center rounded-lg bg-surface-hover text-text-muted transition-colors hover:text-text">
                <x-bs-admin::icon name="ri-close" class="size-[17px]" />
            </button>
        </div>
        @if ($waitUpload)
        <div class="flex shrink-0 gap-6 overflow-x-auto border-b border-border-strong bg-surface px-5">
            <span class="inline-flex shrink-0 items-center gap-2 whitespace-nowrap px-1 py-3 text-[13.5px] font-medium text-body-muted">
                <x-bs-admin::icon name="ri-upload-2" class="size-4 text-body-muted" />
                {{ __('media.picker_tab_upload') }}
            </span>
            <span class="inline-flex shrink-0 items-center gap-2 whitespace-nowrap px-1 py-3 text-[13.5px] font-semibold text-accent shadow-[inset_0_-2.5px_0_var(--color-admin-primary)]">
                <x-bs-admin::icon name="ri-image-2" class="size-4 text-accent" />
                {{ __('media.picker_tab_library') }}
            </span>
        </div>
        @endif
        {{-- while loading it holds grey blocks only, so it does not scroll (nothing in it to reach); the slow and failed states scroll, their buttons in reach --}}
        <div class="flex min-h-0 flex-1 flex-col overflow-hidden bg-surface group-data-[state=failed]:overflow-auto group-data-[state=slow]:overflow-auto">
            <p role="status" class="sr-only group-data-[state=failed]:hidden">{{ __('media.picker_wait_status') }}</p>
            <div role="status" class="mx-4 mt-4 hidden flex-wrap items-center gap-x-3 gap-y-2 rounded-lg border border-border bg-surface-muted px-3 py-2.5 text-[13px] text-text group-data-[state=slow]:flex">
                <x-bs-admin::icon name="ri-time" class="size-4 shrink-0 text-text-muted" />
                <span class="flex-[1_1_14rem]">{{ __('media.picker_wait_slow') }}</span>
                <button type="button" data-wait-retry
                        class="min-h-control shrink-0 rounded-[7px] border border-border-strong bg-surface px-3 py-1.5 text-[13px] text-text">{{ __('media.picker_wait_reload') }}</button>
            </div>
            <div aria-hidden="true" class="flex min-h-0 flex-1 group-data-[state=failed]:hidden">
                <div class="flex w-[200px] shrink-0 flex-col gap-3.5 border-r border-border px-3 py-4 max-[599.98px]:hidden">
                    @foreach (['70%', '55%', '62%', '48%', '66%', '52%'] as $w)
                        <div class="mp-sk h-[13px] rounded-md" style="width: {{ $w }}"></div>
                    @endforeach
                </div>
                <div class="flex min-w-0 flex-1 flex-col">
                    <div class="flex gap-2.5 border-b border-border px-4 py-3">
                        <div class="mp-sk h-10 max-w-64 flex-[1_1_10rem] rounded-lg"></div>
                        <div class="mp-sk h-10 w-32 rounded-lg"></div>
                    </div>
                    <div class="grid grid-cols-[repeat(auto-fill,minmax(118px,1fr))] gap-3 p-4">
                        @foreach (['72%', '58%', '80%', '64%', '50%', '76%', '60%', '70%', '54%', '78%', '62%', '68%'] as $w)
                            <div class="flex flex-col overflow-hidden rounded-[11px] border border-border bg-surface">
                                <div class="mp-sk aspect-square rounded-none"></div>
                                <div class="border-t border-border p-2"><div class="mp-sk h-3 rounded-md" style="width: {{ $w }}"></div></div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
            <div role="alert" class="m-auto hidden px-5 py-11 text-center group-data-[state=failed]:block">
                <x-bs-admin::icon name="ri-wifi-off" class="mx-auto size-9 text-text-muted" />
                <p class="mt-2.5 text-[15px] font-semibold text-heading">{{ __('media.picker_wait_failed') }}</p>
                <p class="mx-auto mt-1.5 max-w-[26rem] text-[13px] text-text-muted">{{ __('media.picker_wait_failed_hint') }}</p>
                <div class="mt-4 flex flex-wrap justify-center gap-2">
                    <button type="button" data-wait-retry
                            class="min-h-control rounded-[7px] border-0 bg-primary px-3.5 py-[7px] text-[13px] font-semibold text-white">{{ __('media.picker_wait_retry') }}</button>
                    <button type="button" data-wait-close
                            class="min-h-control rounded-[7px] border border-border-strong bg-surface px-3.5 py-[7px] text-[13px] text-text">{{ __('media.picker_wait_close') }}</button>
                </div>
            </div>
        </div>
        <div class="flex shrink-0 items-center justify-end gap-3.5 border-t border-border bg-surface px-[18px] py-3 max-[599.98px]:pb-[calc(0.75rem+env(safe-area-inset-bottom,0px))]">
            <button type="button" data-wait-close
                    class="shrink-0 rounded-lg border border-border-strong bg-surface px-4 py-[9px] text-[13px] font-medium text-text max-[599.98px]:min-h-control">{{ __('media.picker_cancel') }}</button>
        </div>
    </div>
</div>
@endcan
@if ($showImagePicker && ($mp['open'] ?? false))
    @php($canUpload = auth()->user()?->can('media.upload') ?? false)
    @php($words = $mp['words'] ?? null)
    @php($pickedIds = $this->pickerPickedIds())
    @php($editorLibraryOnly = ! $this->editorHotlinks())
    <div class="fixed inset-0 z-90 flex items-center justify-center bg-black/50 p-4 max-[599.98px]:p-0"
         role="dialog" aria-modal="true" aria-label="{{ __('media.picker_title') }}" wire:key="media-picker-{{ $pickerOpens }}" data-picker-root
         x-data="{ back: null, home: null, shut: false, init() { let a = document.activeElement; const w = a && a.closest ? a.closest('[data-picker-wait]') : null; if (w && w.pickerOpener) { a = w.pickerOpener; } this.back = a; this.home = a && a.closest ? a.closest('[data-picker-home]') : null; }, refocus() { const b = this.back, h = this.home, seen = (e) => e && e.isConnected && e.getClientRects().length > 0; setTimeout(() => { if (seen(b)) { b.focus(); return; } if (! h || ! h.isConnected) { return; } const f = [...h.querySelectorAll('[data-picker-focus]')].find(seen) || [...h.querySelectorAll('button:not([disabled])')].find(seen); if (f) { f.focus(); } }, 0); }, close() { if (this.shut) { return; } this.shut = true; this.refocus(); this.$wire.closeImagePicker(); }, destroy() { if (! this.shut) { this.refocus(); } } }"
         x-show="! shut"
         x-on:keydown.escape.window="close()"
         x-on:click.self="close()">
        {{-- Responsive envelope (handoff Fidelity): caps at 1040×660 but shrinks to the viewport
             (minus a 16px gutter each side) on any smaller screen — 768, 1280, 1920 all fit
             with no horizontal overflow. Below 600px (design 13, phones) it fills the screen with
             no gutter, edge or rounding. Inner panes carry their own breakpoints. --}}
        <div x-trap="! shut" class="flex h-[min(660px,calc(100dvh-2rem))] w-[min(1040px,calc(100vw-2rem))] flex-col overflow-hidden rounded-[14px] border border-border-strong bg-surface text-sm text-text shadow-[0_24px_60px_-22px_rgba(56,65,74,0.4)] max-[599.98px]:h-dvh max-[599.98px]:w-full max-[599.98px]:rounded-none max-[599.98px]:border-0">

            {{-- Header --}}
            <div class="flex shrink-0 items-center justify-between gap-4 px-5 pb-[9px] pt-[15px]">
                <div class="flex items-center gap-3">
                    <div class="flex size-[34px] items-center justify-center rounded-[9px] bg-admin-primary/8">
                        <x-bs-admin::icon name="ri-image-add" class="size-[19px] text-accent" />
                    </div>
                    <div class="flex flex-col gap-px">
                        <span class="text-[15.5px] font-semibold leading-tight text-heading">{{ __('media.picker_title') }}</span>
                        <span class="text-xs text-text-muted">{{ $canUpload ? __('media.picker_subtitle') : __('media.picker_subtitle_library') }}</span>
                    </div>
                </div>
                <button type="button" x-on:click="close()" title="{{ __('admin.dismiss') }}"
                        class="hit-area flex size-control items-center justify-center rounded-lg bg-surface-hover text-text-muted transition-colors hover:text-text">
                    <x-bs-admin::icon name="ri-close" class="size-[17px]" />
                </button>
            </div>

            {{-- Tab bar (underline style): only with a second tab to switch to --}}
            @if ($canUpload)
            <div class="flex shrink-0 gap-6 overflow-x-auto border-b border-border-strong bg-surface px-5">
                <button type="button" wire:click="setPickerTab('upload')"
                        class="inline-flex shrink-0 items-center gap-2 whitespace-nowrap px-1 py-3 text-[13.5px] {{ $pickerTab === 'upload' ? 'font-semibold text-accent shadow-[inset_0_-2.5px_0_var(--color-admin-primary)]' : 'font-medium text-body-muted' }}">
                    <x-bs-admin::icon name="ri-upload-2" class="size-4 {{ $pickerTab === 'upload' ? 'text-accent' : 'text-body-muted' }}" />
                    {{ __('media.picker_tab_upload') }}
                </button>
                <button type="button" wire:click="setPickerTab('library')"
                        class="inline-flex shrink-0 items-center gap-2 whitespace-nowrap px-1 py-3 text-[13.5px] {{ $pickerTab === 'library' ? 'font-semibold text-accent shadow-[inset_0_-2.5px_0_var(--color-admin-primary)]' : 'font-medium text-body-muted' }}">
                    <x-bs-admin::icon name="ri-image-2" class="size-4 {{ $pickerTab === 'library' ? 'text-accent' : 'text-body-muted' }}" />
                    {{ __('media.picker_tab_library') }}
                    <span class="rounded-[10px] px-[7px] py-px text-[10.5px] font-semibold {{ $pickerTab === 'library' ? 'bg-admin-primary/8 text-accent' : 'bg-surface-hover text-body-muted' }}">{{ $mp['total'] }}</span>
                </button>
            </div>
            @endif

            {{-- Body --}}
            <div class="relative flex min-h-0 min-w-0 flex-1">
                <div class="flex min-w-0 flex-1 flex-col overflow-auto bg-surface">
                    @if ($pickerTab === 'upload')
                        @if ($pickerSource === 'url')
                            @include('admin::partials.media-picker-url-pane')
                        @elseif ($pickerSource === 'device')
                            @include('admin::partials.media-picker-device-pane')
                        @else
                            @include('admin::partials.media-picker-sources')
                        @endif
                    @else
                        @include('admin::partials.media-picker-library-pane', ['mp' => $mp])
                    @endif
                </div>
                @if ($pickerTab === 'library' && ($mp['detail'] ?? null))
                    @include('admin::partials.media-picker-detail-panel', ['mp' => $mp])
                @endif
            </div>

            {{-- Footer. In the trash view nothing is "inserted" — the bar just closes (restore/purge
                 live in the bulk bar), so the Insert button is replaced by a plain hint. --}}
            @php($urlPick = $this->hasUrlPick())
            @php($pickCount = $urlPick ? 1 : count($pickerSelected))
            @if ($pickerTab === 'library' && $pickerTrash)
                <div class="flex shrink-0 items-center gap-3.5 border-t border-border bg-surface px-[18px] py-3">
                    <span class="min-w-0 flex-1 text-[12.5px] text-body-muted">{{ __('media.picker_trash_footer_hint') }}</span>
                    <button type="button" x-on:click="close()"
                            class="shrink-0 rounded-lg border border-border-strong bg-surface px-4 py-[9px] text-[13px] font-medium text-body-text">{{ __('media.picker_cancel') }}</button>
                </div>
            @else
            {{-- Below 600px (design 13): what is chosen (or the note) takes its own line, the reminder the
                 next, and the two buttons share the last one above the phone's home bar. With nothing
                 chosen the main button stays a button (outlined): a tap says «Chọn một ảnh trước»
                 instead of doing nothing. --}}
            <div class="relative flex shrink-0 items-center gap-3.5 border-t border-border bg-surface px-[18px] py-3 max-[599.98px]:flex-wrap max-[599.98px]:pb-[calc(0.75rem+env(safe-area-inset-bottom,0px))]"
                 x-data="{ hint: false }">
                @if ($urlPick)
                    <div class="flex min-w-0 flex-1 items-center gap-2.5 max-[599.98px]:order-[-2] max-[599.98px]:basis-full">
                        <span class="size-8 overflow-hidden rounded-[7px] border-2 border-white shadow-sm">
                            <img src="{{ $pickerUrlPreview['url'] }}" alt="" class="size-full object-cover" onerror="this.style.display='none'">
                        </span>
                        <span class="text-[12.5px] text-body-muted">{{ __('media.picker_footer_selected', ['count' => 1]) }}</span>
                    </div>
                @elseif ($pickerSelected !== [])
                    <div class="flex min-w-0 flex-1 items-center gap-2.5 max-[599.98px]:order-[-2] max-[599.98px]:basis-full">
                        <div class="flex pl-2">
                            @foreach ($mp['selectedPreview'] as $m)
                                <span class="-ml-2 size-8 overflow-hidden rounded-[7px] border-2 border-white shadow-sm" wire:key="selprev-{{ $m->id }}">
                                    <img src="{{ $mp['urls']->url($m->storage_key, 320) }}" alt="" class="size-full object-cover"
                                         onerror="this.style.display='none'">
                                </span>
                            @endforeach
                        </div>
                        <span class="text-[12.5px] text-body-muted">{{ __('media.picker_footer_selected', ['count' => count($pickerSelected)]) }}</span>
                    </div>
                @else
                    <span class="min-w-0 flex-1 text-[12.5px] text-text-muted max-[599.98px]:order-[-2] max-[599.98px]:basis-full">{{ $words['note'] ?? __('media.picker_footer_hint') }}</span>
                @endif
                <button type="button" x-on:click="close()"
                        class="shrink-0 rounded-lg border border-border-strong bg-surface px-4 py-[9px] text-[13px] font-medium text-text max-[599.98px]:min-h-control max-[599.98px]:min-w-fit max-[599.98px]:flex-[1_1_0]">{{ __('media.picker_cancel') }}</button>
                @if ($pickCount === 0)
                    <span id="mp-ihint" role="status" aria-live="polite" class="absolute size-px overflow-hidden" x-bind:class="hint ? 'static! size-auto! overflow-visible! max-[599.98px]:order-[-1] max-[599.98px]:basis-full' : ''"><span x-show="hint" x-cloak class="inline-flex items-center gap-1.5 text-[12.5px] font-semibold leading-normal text-warning-text"><x-bs-admin::icon name="ri-information" class="size-ic shrink-0" />{{ __('media.picker_pick_first') }}</span></span>
                @endif
                <button type="button"
                        @if ($pickCount === 0) x-on:click="hint = true" x-bind:aria-describedby="hint ? 'mp-ihint' : null" @else wire:click="insertPicked" @endif
                        class="inline-flex shrink-0 items-center justify-center gap-1.5 rounded-lg border px-[18px] py-[9px] text-[13px] font-semibold max-[599.98px]:min-h-control max-[599.98px]:min-w-fit max-[599.98px]:flex-[1_1_0] {{ $pickCount === 0 ? 'border-primary-text bg-surface text-primary-text hover:bg-primary-text/8' : 'border-primary bg-primary text-white' }}">
                    <x-bs-admin::icon name="ri-check" class="size-[15px]" />
                    {{ $imagePickerMode === 'gallery' && $pickCount > 1
                        ? __('media.picker_insert_count', ['count' => $pickCount])
                        : ($words['insert'] ?? __('media.picker_insert')) }}
                </button>
            </div>
            @endif
        </div>
    </div>
@endif
@endisland
