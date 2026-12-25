{{-- The full-screen builder's top (board 27:401-467). First the context bar: what is being edited and
     what a save does to the website (the editor's own save route: $builder['note']), with «Thu nhỏ»
     (back to the editor, the changes kept) and «Lưu & thu nhỏ», and which language's version this is. Then the
     bar: the page's one h1 (the visible title is the same words, hidden from readers), «Soạn thảo | Trình dựng», the
     frame size, the save state (the editor's own pill, mirrored) and «⋯»: «Mã trang (chữ để dịch)»
     (builder/code) always, and the frame sizes at 1023px and below, where the size buttons and both
     panels fold away (the panels open as drawers from «Khối» / «Thuộc tính»). Takes $builder, $frame, $langBar, $title and $unit from the editor. --}}
@php
    $tbGlyph = 'size-[calc(0.9375rem+var(--user-text-boost)*0.5)] shrink-0';
    $devices = ['desktop' => 'ri-computer', 'tablet' => 'ri-tablet', 'phone' => 'ri-smartphone'];
    $tbLang = collect($langBar)->firstWhere('current', true)['label'] ?? '';
    $pageName = trim($title) !== '' ? $title : $frame['title'];
@endphp
<div class="pb-ctx">
    <p class="pb-ctx__t m-0">
        <x-bs-admin::icon name="ri-layout-grid" class="size-[calc(1rem+var(--user-text-boost)*0.5)] shrink-0" />
        <span>{{ __('entries.pb.ctx', ['unit' => mb_strtolower($unit), 'name' => $pageName]) }}@if (count($langBar) > 1 && $tbLang !== '')
            {{-- the language of this version, beside the name of what is being edited and read-only (no link, no
                 button, not focusable): the language is chosen on the page editor's language bar. The sentence is
                 the tip and the screen readers' text --}}
            <span class="pb-lang" title="{{ __('entries.pb.lang_note', ['lang' => $tbLang]) }}">
                <x-bs-admin::icon name="ri-translate-2" class="size-[calc(0.8125rem+var(--user-text-boost)*0.5)] shrink-0" />{{ __('entries.pb.lang_tag', ['lang' => $tbLang]) }}<span class="sr-only"> · {{ __('entries.pb.lang_note', ['lang' => $tbLang]) }}</span>
            </span>
        @endif{{ $builder['note'] }}</span>
    </p>
    <span class="pb-ctx__a">
        <button type="button" class="pb-ib" x-ref="shrink" x-on:click="shrink()" x-bind:disabled="busy">
            <x-bs-admin::icon name="ri-fullscreen-exit" :class="$tbGlyph" />{{ __('entries.pb.shrink') }}
        </button>
        {{-- no save on an entry locked for this member: it would be refused --}}
        @if ($builder['save'] !== null)
            {{-- outlined: the bar below always has the editor's main button when there is a save, and a screen has one main button --}}
            <button type="button" class="pb-ib" x-on:click="saveShrink()" x-bind:disabled="busy" x-bind:aria-busy="busy ? 'true' : 'false'" data-pb-save-shrink>
                <x-bs-admin::icon name="ri-save-3" :class="$tbGlyph" />{{ __('entries.pb.save_shrink') }}
            </button>
        @endif
    </span>
</div>

<div class="pb-tb">
    <h1 class="pb-vh" id="pb-h1" tabindex="-1" x-ref="h1fo">{{ __('entries.pb.h1', ['site' => $builder['host']]) }}</h1>
    <div class="pb-title" aria-hidden="true">
        <span class="pb-title__h">{{ __('entries.pb.h1', ['site' => $builder['host']]) }}</span>
        <span class="pb-title__pn">{{ __('entries.pb.editing', ['name' => $pageName]) }}</span>
        <span class="pb-title__s"><x-bs-admin::icon name="ri-shield-check" class="size-[calc(0.75rem+var(--user-text-boost)*0.5)] shrink-0 text-success-text" />{{ __('entries.pb.sub') }}</span>
    </div>
    {{-- «Soạn thảo | Trình dựng» (board 27:464-469): the page as writing areas, or as its layout. Hidden
         while «Soạn thảo» was opened from one block's «Mở trình soạn đầy đủ»: its «Quay lại bố cục» goes back --}}
    <div class="pb-seg pb-modeseg" x-show="!pvCtx" data-pb-mode>
        <button type="button" class="pb-seg__b" x-ref="pvTab" x-on:click="mode(true, $el)" x-bind:aria-pressed="writing ? 'true' : 'false'" aria-pressed="false" data-pb-tab="prose">
            <x-bs-admin::icon name="ri-edit-2" :class="$tbGlyph" />{{ __('entries.pb.pv_view') }}
        </button>
        <button type="button" class="pb-seg__b" x-on:click="mode(false, $el)" x-bind:aria-pressed="writing ? 'false' : 'true'" aria-pressed="true" data-pb-tab="builder">
            <x-bs-admin::icon name="ri-layout-grid" :class="$tbGlyph" />{{ __('entries.ed.builder_tab') }}
        </button>
    </div>

    <span class="pb-tbc" aria-hidden="true"></span>

    <div class="pb-tbr">
        <span class="pb-dbtns">
            <button type="button" class="pb-ib" x-on:click="openDrawer('left', $el)" aria-label="{{ __('entries.pb.blocks_open') }}"
                    aria-controls="pb-left" x-bind:aria-expanded="drawer === 'left' ? 'true' : 'false'" aria-expanded="false">
                <x-bs-admin::icon name="ri-add-box" :class="$tbGlyph" />{{ __('entries.pb.blocks') }}
            </button>
            <button type="button" class="pb-ib" x-on:click="openDrawer('right', $el)" aria-label="{{ __('entries.pb.props_open') }}"
                    aria-controls="pb-right" x-bind:aria-expanded="drawer === 'right' ? 'true' : 'false'" aria-expanded="false">
                <x-bs-admin::icon name="ri-equalizer" :class="$tbGlyph" /><span class="pb-props-l">{{ __('entries.pb.props') }}</span><span class="pb-props-s">{{ __('entries.pb.props_short') }}</span>
            </button>
        </span>

        <div class="pb-seg pb-devseg" role="group" aria-label="{{ __('entries.pb.view') }}">
            @foreach ($devices as $device => $icon)
                <button type="button" class="pb-seg__b" x-on:click="setDevice('{{ $device }}')" title="{{ __('entries.pb.dev_'.$device) }}"
                        aria-label="{{ __('entries.pb.dev_'.$device) }}" x-bind:aria-pressed="device === '{{ $device }}' ? 'true' : 'false'" aria-pressed="{{ $device === 'desktop' ? 'true' : 'false' }}">
                    <x-bs-admin::icon :name="$icon" :class="$tbGlyph" />
                </button>
            @endforeach
        </div>

        {{-- «Hoàn tác» / «Làm lại» (board 27:450): with nothing to go back or forward to, still in the
             tab order with a tip saying so (aria-disabled), never acting --}}
        <span class="pb-hist">
            <button type="button" class="pb-ib pb-ib--sq pb-ib--nav" x-ref="undo" x-on:click="step(-1)" data-pb-undo
                    aria-label="{{ __('entries.pb.undo') }}" title="{{ __('entries.pb.undo') }}" aria-disabled="true"
                    x-bind:aria-disabled="canUndo() ? 'false' : 'true'" x-bind:title="canUndo() ? say('undo') : say('undo') + ' · ' + say('undo_none')"
                    x-bind:aria-busy="busy ? 'true' : 'false'">
                <x-bs-admin::icon name="ri-arrow-go-back" class="size-[calc(1rem+var(--user-text-boost)*0.5)]" />
            </button>
            <button type="button" class="pb-ib pb-ib--sq pb-ib--nav" x-ref="redo" x-on:click="step(1)" data-pb-redo
                    aria-label="{{ __('entries.pb.redo') }}" title="{{ __('entries.pb.redo') }}" aria-disabled="true"
                    x-bind:aria-disabled="canRedo() ? 'false' : 'true'" x-bind:title="canRedo() ? say('redo') : say('redo') + ' · ' + say('redo_none')"
                    x-bind:aria-busy="busy ? 'true' : 'false'">
                <x-bs-admin::icon name="ri-arrow-go-forward" class="size-[calc(1rem+var(--user-text-boost)*0.5)]" />
            </button>
        </span>

        {{-- the editor's save state, as its own pill says it (admin-builder.js watchSave) --}}
        <button type="button" class="pb-status" x-ref="status" x-bind:data-s="st" data-s="{{ $note['key'] }}" x-on:click="statusPress()">
            <span class="pb-dot" aria-hidden="true"></span><span x-text="stText">{{ $note['text'] }}</span>
        </button>
        <span class="pb-vh" role="status" aria-live="polite" x-text="st === 'dirty' ? '' : stText"></span>

        {{-- the editor's main button, here without leaving the builder (board 27:490-497): its words and its
             action are the server's (Editor::builderMain); for ten seconds «Vẫn đăng» when items to look at are
             left, the time standing still while the pointer or the keyboard's focus is on it (admin-builder-main.js). Never
             disabled, so the focus stays on it; a held Enter is one press --}}
        @if ($builder['main'] !== null)
            <button type="button" class="pb-ib pb-main-b" x-ref="main" x-on:click="runMain()" x-on:keydown.enter="$event.repeat && $event.preventDefault()"
                    x-on:pointerenter="hold('pointer', true)" x-on:pointerleave="hold('pointer', false)" x-on:focus="hold('focus', $el.matches(':focus-visible'))" x-on:blur="hold('focus', false)"
                    x-bind:aria-busy="busy ? 'true' : 'false'" x-bind:data-armed="armed" x-bind:aria-describedby="armed ? (paused ? 'pb-pf-held' : 'pb-pf-arm') : null" data-pb-label="{{ $builder['main']['label'] }}">
                <span class="contents" x-show="! armed"><x-bs-admin::icon :name="$builder['main']['icon']" :class="$tbGlyph" />{{ $builder['main']['label'] }}</span>
                <span class="contents" x-show="armed" style="display: none"><x-bs-admin::icon name="ri-alert-fill" :class="$tbGlyph" />{{ __('entries.pb.arm') }}</span>
            </button>
        @endif

        <span class="pb-morew">
            <button type="button" class="pb-ib pb-ib--sq" x-ref="more" x-on:click="toggleMenu()" aria-haspopup="menu" aria-controls="pb-menu"
                    x-bind:aria-expanded="menu ? 'true' : 'false'" aria-expanded="false" aria-label="{{ __('entries.pb.more') }}" title="{{ __('entries.pb.more') }}">
                <x-bs-admin::icon name="ri-more-fill" class="size-[calc(1.125rem+var(--user-text-boost)*0.5)]" />
            </button>
            <div class="pb-menu" id="pb-menu" role="menu" aria-label="{{ __('entries.pb.more') }}" x-ref="menu" x-show="menu" style="display: none"
                 x-on:keydown="menuKey($event)" x-on:click.outside="menu = false">
                <div class="pb-menu__view" role="group" aria-labelledby="pb-menu-view">
                    <p class="pb-menu__h m-0" id="pb-menu-view">{{ __('entries.pb.view') }}</p>
                    @foreach ($devices as $device => $icon)
                        <button type="button" class="pb-mi" role="menuitemradio" tabindex="-1" x-on:click="setDevice('{{ $device }}'); $refs.more.focus()"
                                x-bind:aria-checked="device === '{{ $device }}' ? 'true' : 'false'" aria-checked="false">
                            <x-bs-admin::icon :name="$icon" class="size-[calc(1rem+var(--user-text-boost)*0.5)] shrink-0" />
                            <span class="min-w-0 flex-1">{{ __('entries.pb.dev_'.$device) }}</span>
                            <x-bs-admin::icon name="ri-check" class="size-[calc(1.125rem+var(--user-text-boost)*0.5)] shrink-0" x-show="device === '{{ $device }}'" />
                        </button>
                    @endforeach
                    <div class="pb-menu__sep" role="separator"></div>
                </div>
                <button type="button" class="pb-mi" role="menuitem" tabindex="-1" x-on:click="openCode()" aria-haspopup="dialog" aria-controls="pb-code" data-pb-code-open>
                    <x-bs-admin::icon name="ri-code-s-slash" class="size-[calc(1rem+var(--user-text-boost)*0.5)] shrink-0" />
                    <span class="min-w-0 flex-1">{{ __('entries.code.menu') }}</span>
                </button>
            </div>
        </span>
    </div>
</div>
