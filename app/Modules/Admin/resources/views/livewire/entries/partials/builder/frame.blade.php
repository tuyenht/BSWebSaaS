{{-- The builder's middle column (board 27:540-562): a line that says which frame and at what scale, then
     the page itself — the website's own page drawn from the blocks not saved yet, in one of two frames
     (the other loads the next version and takes its place when it is ready: admin-builder.js) — under a
     browser bar (computer, tablet) or a phone's notch; the page's own buttons (choose a block, insert
     one at a place) are drawn in it by its own script (sf-builder-bridge.js). Over it: «Đang cập nhật xem trước…» while a
     load takes long, the reason a load was refused with «Thử lại», or «Trang đang trống» with a way to
     the blocks. The column keeps its own attributes across the editor's redraws (wire:ignore.self: the
     script writes the frame's size and scale on it), its children follow them. The hidden form posts the blocks (multipart, like any form of the admin: the session's
     token goes with it). wire:ignore: the frames keep their page across the editor's redraws. Takes
     $builder and $unit. --}}
<div class="pb-center" x-ref="center" wire:ignore.self>
    <p class="pb-scl" x-ref="line" role="status" aria-live="polite" x-text="line" x-show="! writing"></p>
    {{-- the chosen block's toolbar, «Lên», «Xuống», «Nhân bản», «Xóa» (asks first): at full size in the
         block's top right corner, following it (board 27:574, .pb3-itb: its buttons alone), gone while
         the block is out of view; drawn smaller, at its real size over the top right of the frame with
         the block's glyph and name (27:550, .pb3-sctb). It never moves the page. Escape, or Shift+Tab on
         its first button, goes back to the block's own button on the page. --}}
    {{-- which blocks are hidden from visitors, by place (the toolbar's button; the page itself marks them),
         and which places hold a shared block; read with the blocks' names after each redraw --}}
    <span x-ref="hid" hidden data-pb-hidden-at="{{ $prose ? '[]' : json_encode(array_keys(array_filter($blocks, \App\Modules\Theme\Components\HiddenBlocks::is(...))), JSON_THROW_ON_ERROR) }}"
          data-pb-shared-at="{{ $prose ? '[]' : json_encode(array_keys(array_filter($blocks, \App\Modules\Theme\Components\BlockReference::is(...))), JSON_THROW_ON_ERROR) }}" data-pb-say="{{ __('entries.pb.hidden_tag') }}" data-pb-say-short="{{ __('entries.pb.hidden_short') }}"></span>
    {{-- the band itself is always laid out (no height): showing the toolbar never shifts the frame,
         and where the frame sits can be measured before the toolbar shows --}}
    <div class="pb-btbw" x-ref="barw" x-show="! writing">
        <div class="pb-btb" x-show="barShown()" x-on:focusin="barFocus = true" x-on:focusout="barFocus = $el.contains($event.relatedTarget) || ! document.hasFocus()" style="display: none" x-bind:class="barIn() && 'pb-btb--in'" x-bind:style="barAt()" role="toolbar" x-bind:aria-label="names[sel] ?? ''" x-on:keydown="barKey($event)" x-on:pointerdown.capture="barHear($event)" x-on:click.capture="barHear($event)" x-ref="bar" data-pb-bar>
            <span class="pb-btb__n">
                @foreach (array_unique(array_filter($pbIcons)) as $pbIcon)
                    <x-bs-admin::icon :name="$pbIcon" class="size-[calc(0.8125rem+var(--user-text-boost)*0.5)] shrink-0" x-show="icons[sel] === {{ Js::from($pbIcon) }}" style="display: none" />
                @endforeach
                <span x-text="names[sel] ?? ''"></span>
            </span>
            <span class="pb-btb__b">
                <button type="button" class="pb-btbtn" x-on:click="move(sel, -1, true)" x-bind:disabled="moveOff(sel) || sel === 0" title="{{ __('entries.pb.up') }}" aria-label="{{ __('entries.pb.up') }}" data-pb-bar-up>
                    <x-bs-admin::icon name="ri-arrow-up" class="size-[calc(1rem+var(--user-text-boost))]" />
                </button>
                <button type="button" class="pb-btbtn" x-on:click="move(sel, 1, true)" x-bind:disabled="moveOff(sel) || sel >= count - 1" title="{{ __('entries.pb.down') }}" aria-label="{{ __('entries.pb.down') }}" data-pb-bar-down>
                    <x-bs-admin::icon name="ri-arrow-down" class="size-[calc(1rem+var(--user-text-boost))]" />
                </button>
                <button type="button" class="pb-btbtn" x-on:click="dup(sel, true)" x-bind:disabled="busy" title="{{ __('entries.pb.dup') }}" aria-label="{{ __('entries.pb.dup') }}" data-pb-bar-dup>
                    <x-bs-admin::icon name="ri-file-copy" class="size-[calc(1rem+var(--user-text-boost))]" />
                </button>
                {{-- «Ẩn / hiện với khách» (27:590): the eye struck through on a block visitors see, the open eye on
                     a hidden one; a shared block's place is not offered it unless it is hidden. Its spoken name is one action, which
                     aria-pressed says is on or off --}}
                <button type="button" class="pb-btbtn" x-show="canHide(sel)" x-on:click="hide(sel, ! isHidden(sel), true)" x-bind:disabled="busy" x-bind:aria-pressed="isHidden(sel) ? 'true' : 'false'" aria-pressed="false" title="{{ __('entries.pb.hide') }}" aria-label="{{ __('entries.pb.hide_name') }}" data-pb-bar-hide>
                    <x-bs-admin::icon name="ri-eye-off" class="size-[calc(1rem+var(--user-text-boost))]" x-show="! isHidden(sel)" />
                    <x-bs-admin::icon name="ri-eye" class="size-[calc(1rem+var(--user-text-boost))]" x-show="isHidden(sel)" style="display: none" />
                </button>
                <button type="button" class="pb-btbtn pb-btbtn--del" x-bind:disabled="busy" title="{{ __('entries.pb.remove') }}" aria-label="{{ __('entries.pb.remove') }}" data-pb-bar-del
                        x-on:click="remove(sel, true)">
                    <x-bs-admin::icon name="ri-delete-bin" class="size-[calc(1rem+var(--user-text-boost))]" />
                </button>
            </span>
        </div>
    </div>
    <div class="pb-clip" x-ref="stage" x-show="! writing" wire:ignore>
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
    @include('admin::livewire.entries.partials.builder.bound-pop')
    {{-- «Soạn thảo»: the page's formatted text written in place of the page while it is open --}}
    @include('admin::livewire.entries.partials.builder.prose')
    {{-- why the last change was refused (the page holds the most blocks, the most shared blocks): stays
         until closed or the next change goes through; drawn anew for each refusal (its key counts them),
         so the same reason closed once shows again when it is given again --}}
    @error('blocks')
        <div class="pb-note" wire:key="pb-note-{{ $blocksNote }}" x-data="{ off: false }" x-show="! off" data-pb-note>
            <x-bs-admin::alert color="danger" icon="ri-error-warning" class="pb-note__msg">{{ $message }}</x-bs-admin::alert>
            <button type="button" class="pb-ib pb-ib--sq border-0" x-on:click="off = true" title="{{ __('entries.pb.note_close') }}" aria-label="{{ __('entries.pb.note_close') }}">
                <x-bs-admin::icon name="ri-close" class="size-4" />
            </button>
        </div>
    @enderror
    <form x-ref="form" method="post" enctype="multipart/form-data" class="hidden" aria-hidden="true" wire:ignore>
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <input type="hidden" name="locale">
        <input type="hidden" name="title">
        <input type="hidden" name="blocks">
        <input type="hidden" name="frame">
        <input type="hidden" name="nonce">
    </form>
</div>
