{{-- The builder's middle column (board 27:540-562): a line that says which frame and at what scale, then
     the page itself — the website's own page drawn from the blocks not saved yet, in one of two frames
     (the other loads the next version and takes its place when it is ready: admin-builder.js) — under a
     browser bar (computer, tablet) or a phone's notch. Over it: «Đang cập nhật xem trước…» while a
     load takes long, the reason a load was refused with «Thử lại», or «Trang đang trống» with a way to
     the blocks. The hidden form posts the blocks (multipart, like any form of the admin: the session's
     token goes with it). wire:ignore: the frames keep their page across the editor's redraws. Takes
     $builder and $unit. --}}
<div class="pb-center" x-ref="center">
    <p class="pb-scl" x-ref="line" role="status" aria-live="polite" x-text="line"></p>
    <div class="pb-clip" x-ref="stage" wire:ignore>
        <div class="pb-box">
            <div class="pb-chrome" x-show="device === 'desktop'" aria-hidden="true"><i></i><i></i><i></i><span>{{ $builder['address'] }}</span></div>
            <div class="pb-notch" x-show="device === 'phone'" style="display: none" aria-hidden="true"><span></span></div>
            <div class="pb-frames">
                <iframe name="pb-frame-a" x-ref="frame_a" class="pb-fr" title="{{ __('entries.pb.frame', ['unit' => mb_strtolower($unit)]) }}"
                        x-bind:data-on="shown === 'a' && view === 'frame'" x-bind:tabindex="shown === 'a' ? 0 : -1" x-bind:aria-hidden="shown === 'a' ? 'false' : 'true'" tabindex="-1" aria-hidden="true"></iframe>
                <iframe name="pb-frame-b" x-ref="frame_b" class="pb-fr" title="{{ __('entries.pb.frame', ['unit' => mb_strtolower($unit)]) }}"
                        x-bind:data-on="shown === 'b' && view === 'frame'" x-bind:tabindex="shown === 'b' ? 0 : -1" x-bind:aria-hidden="shown === 'b' ? 'false' : 'true'" tabindex="-1" aria-hidden="true"></iframe>
            </div>
        </div>
        <div class="pb-veil" x-show="slow && state === 'loading' && view === 'frame'" style="display: none" role="status">
            <x-bs-admin::icon name="ri-loader-4" class="size-6 text-primary-text" />
            <span>{{ __('entries.pb.loading') }}</span>
        </div>
        {{-- read out once when the page cannot be drawn (the box itself is drawn hidden with the editor) --}}
        <span class="pb-vh" aria-live="assertive" x-text="state === 'error' && view === 'frame' ? errText() : ''"></span>
        <div class="pb-err" x-show="state === 'error' && view === 'frame'" style="display: none">
            <x-bs-admin::icon name="ri-error-warning" class="size-8 text-danger-text" />
            <p class="pb-err__t">{{ __('entries.pb.err_title') }}</p>
            <p class="pb-err__x" x-text="errText()"></p>
            <x-bs-admin::button variant="outline" color="secondary" size="sm" x-on:click="retry()">
                <x-bs-admin::icon name="ri-refresh" class="size-4" /> {{ __('catalog.ed.retry') }}
            </x-bs-admin::button>
        </div>
        <div class="pb-empty" x-show="view === 'empty'">
            <span class="pb-empty__ic" aria-hidden="true"><x-bs-admin::icon name="ri-layout-masonry" class="size-8" /></span>
            <p class="pb-empty__t">{{ __('entries.pb.empty_title') }}</p>
            <p class="pb-empty__x">{{ __('entries.pb.empty_text') }}</p>
            {{-- board 27:561-565: «Chọn mẫu trang» (the template dialog, builder/templates) beside «Thêm từng khối» --}}
            <div class="flex flex-wrap justify-center gap-2.5">
                <x-bs-admin::button size="sm" x-on:click="$dispatch('bs-tpl-pick')" data-tpl-empty>
                    <x-bs-admin::icon name="ri-layout-grid" class="size-4" /> {{ __('entries.pb.empty_tpl') }}
                </x-bs-admin::button>
                <x-bs-admin::button variant="outline" color="secondary" size="sm"
                                    x-on:click="tab = 'lib'; window.matchMedia('(max-width: 1023px)').matches ? openDrawer('left', $el) : $nextTick(() => $refs.tabLib.focus())">
                    <x-bs-admin::icon name="ri-add" class="size-4" /> {{ __('entries.pb.empty_add') }}
                </x-bs-admin::button>
            </div>
        </div>
    </div>
    <form x-ref="form" method="post" enctype="multipart/form-data" class="hidden" aria-hidden="true" wire:ignore>
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <input type="hidden" name="locale">
        <input type="hidden" name="title">
        <input type="hidden" name="blocks">
        <input type="hidden" name="nonce">
    </form>
</div>
