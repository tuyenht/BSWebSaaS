@props([
    'title' => null,
    'subtitle' => null,
    'size' => 'md',
    'model' => null,
    'state' => null,
    'close' => null,
    'closeLabel' => null,
    'compact' => false,
    'alert' => false,
    'describedby' => null,
    'dismiss' => null,
    'work' => false,
    'hold' => null,
])
@php
    // Self-contained per-instance modal. $trigger opens it; Escape / backdrop / close button
    // shut it. Focus: the opener is stored (the element focused last, when a waiting button has lost it) and
    // refocused on close, and the first focusable inside
    // the dialog (or the one marked [autofocus]) is focused on open; Tab stays inside while open.
    // Scroll-lock is bound to `open` (released automatically on close or a wire:navigate reset).
    //
    // `model` hands the open state to a Livewire property instead (entangled, not live): the server
    // opens it; ✕, the backdrop, Escape and a footer hide() close it in the browser at once and set
    // the property back without a request of their own, so the server reads the close with the next
    // request (an updated<Prop> hook runs then, before that request's action). A close the server
    // must act on at once (a staged file to delete) names the host's `dismiss` method, called once
    // the dialog is hidden; it should be #[Renderless]. `hold` is an Alpine call made before a model dialog
    // closes: it answers true to keep the dialog open (it then asks its own question). A model dialog is the shared
    // form dialog (design .kh-dlg): centred, at most the screen's height less 32px with its body
    // scrolling between a fixed header and footer; below 600px a sheet from the bottom, full width,
    // its footer buttons stacked full width with the main (last) button on top, like confirm-dialog; the markup
    // and Tab order stay as written (Cancel first), only the drawing is reversed. `subtitle` is one line under the title; `closeLabel`
    // names the ✕ ("Đóng hộp Đổi gói").
    //
    // A screen that keeps its state in the browser passes `state` (an Alpine expression: the dialog
    // is open while it is set) and `close` (the Alpine call that clears it) instead of `model`: the
    // same form dialog, the opener taken and focused again the same way. A `heading` slot replaces
    // the title when it is drawn from that state.
    $sizes = ['sm' => 'max-w-sm', 'md' => 'max-w-lg', 'lg' => 'max-w-2xl', 'wide' => 'max-w-160', 'wider' => 'max-w-205', 'narrow' => 'max-w-120', 'mid' => 'max-w-180', 'form' => 'max-w-140', 'xmid' => 'max-w-225', 'xwide' => 'max-w-250'];
    $box = $sizes[$size] ?? $sizes['md'];
    $sheetBoxes = ['sm' => 'min-[600px]:max-w-sm', 'md' => 'min-[600px]:max-w-lg', 'lg' => 'min-[600px]:max-w-2xl', 'wide' => 'min-[600px]:max-w-160', 'wider' => 'min-[600px]:max-w-205', 'narrow' => 'min-[600px]:max-w-120', 'mid' => 'min-[600px]:max-w-180', 'form' => 'min-[600px]:max-w-140', 'xmid' => 'min-[600px]:max-w-225', 'xwide' => 'min-[600px]:max-w-250'];
    $sheetBox = $sheetBoxes[$size] ?? $sheetBoxes['md'];
    // two components of one page may name their dialogs' state alike (`isOpen`): the component is part of the id
    $owner = app('livewire')->current();
    $tid = ($model ?? $state) !== null ? 'modal-title-'.substr(md5(($owner instanceof \Livewire\Component ? $owner->getId() : '').($model ?? $state)), 0, 8) : 'modal-title-'.\Illuminate\Support\Str::random(6);
    $alpine = $state !== null;
    // resources/js/admin-opener.js: the opener is often turned off while its request runs, and has lost the focus;
    // it takes the focus again only once the trap has let go
    $watchOpener = " init() { this.\$watch('open', (v) => { if (v) { this.opener = window.bsOpener?.(this.\$root) ?? document.activeElement; return; }"
        ." const back = this.opener; this.opener = null; window.bsFocusBack?.(this.\$root, () => back); }); } }";
    $state = $alpine
        ? '{ get open() { return !!('.$state.'); }, opener: null, hide() { '.$close.'; },'.$watchOpener
        : ($model
        // the server may open it too, so the opener is taken whenever `open` turns true, and focus goes
        // back to it on close while it is still on the page (a row menu's item is gone by then, but the
        // menu puts focus on its ⋮ before the dialog opens, so the ⋮ is what is kept)
        ? "{ open: \$wire.entangle('".$model."'), opener: null, show() { this.open = true; }, hide() { if (this.\$root.getAttribute('aria-busy') !== 'true'".($hold !== null ? ' && ! '.$hold : '').") { this.open = false;".($dismiss !== null ? ' this.$wire.'.$dismiss.'();' : '').' } },'
            .$watchOpener
        : '{ open: false, opener: null, show() { this.opener = document.activeElement; this.open = true; }, hide() { this.open = false; this.opener?.focus(); } }');
    $state = substr($state, 0, -1).', '.\App\Modules\Admin\Support\DialogLock::RELEASE.' }';
    $form = $model !== null || $alpine;
    // `compact`: the sheet below 600px stops at 90% of the screen's height (default 92%). `alert`: the
    // dialog is a question that must be answered or dismissed, so it is an alertdialog. `describedby`
    // names the element inside that says what the dialog is about (read out with its title).
    // `work`: a form dialog that holds a piece of work of several steps (the writing panel): the height of
    // the screen, the whole screen below 600px, 880px wide or, while its Alpine `wide` is true, the whole
    // width. It takes three more slots: `lead` (the icon before the title), `tools` (what stands before the ✕)
    // and `bar` (a row under the header that does not scroll); its footer is drawn as it is written.
    $sheetMax = $compact ? 'max-h-[90dvh]' : 'max-h-[92dvh]';
    $dialogRole = $alert ? 'alertdialog' : 'dialog';
@endphp
{{-- With one dialog stacked on another (a version opened from the history list) Escape closes only the
     top one, the last open dialog on the page, wherever the focus is; the page behind stays locked
     until the last open dialog closes. A root whose aria-busy is "true" (wire:loading.attr) is not
     closed while it works. --}}
<div x-data="{{ $state }}" data-bs-modal
     x-effect="if (open) { document.body.style.overflow = 'hidden'; } else { unlock(); }"
     @keydown.escape.window="if (open) { const up = [...document.querySelectorAll('[aria-modal=true]')].filter((d) => d.getClientRects().length > 0); if (up.length === 0 || $el.contains(up[up.length - 1])) { hide(); } }"
     {{ $attributes }}>
    @isset($trigger)
        <div @click="show()" class="inline-flex cursor-pointer">{{ $trigger }}</div>
    @endisset

    @if ($form)
        <div x-show="open" x-cloak @class(['fixed inset-0 z-90 flex items-end justify-center min-[600px]:items-center min-[600px]:p-4', 'min-[600px]:p-4.5' => $work])>
            <div x-show="open" x-transition.opacity @click="hide()" class="absolute inset-0 bg-gray-900/45"></div>

            <div x-show="open" x-transition x-trap="$drawn(open)"
                 role="{{ $dialogRole }}" aria-modal="true" aria-labelledby="{{ $tid }}" @if ($describedby) aria-describedby="{{ $describedby }}" @endif
                 @if ($work) x-bind:class="wide ? '' : 'min-[600px]:max-w-220'" @endif
                 @class([
                     'relative flex w-full flex-col bg-surface shadow-lg',
                     'h-full overflow-hidden min-[600px]:rounded-md' => $work,
                     $sheetMax.' rounded-t-xl min-[600px]:max-h-[calc(100dvh-2rem)] '.$sheetBox.' min-[600px]:rounded-md' => ! $work,
                 ])>
                <div @class(['flex items-start border-b border-border', 'gap-3 px-5 py-4' => ! $work, 'max-[599.98px]:flex-wrap' => ! $work && isset($tools), 'flex-wrap gap-2.5 px-3 py-2.5 min-[600px]:px-4 min-[600px]:py-3' => $work])>
                    {{ $lead ?? '' }}
                    <div class="min-w-0 flex-1">
                        <h2 id="{{ $tid }}" @class(['m-0 font-semibold leading-snug text-text-strong [overflow-wrap:anywhere]', 'text-[calc(1.125rem+var(--user-text-boost))]' => ! $work, 'text-body' => $work])>{{ $heading ?? $title }}</h2>
                        @if ($subtitle)
                            <p class="m-0 mt-1 text-small text-text-muted [overflow-wrap:anywhere]">{{ $subtitle }}</p>
                        @endif
                    </div>
                    {{ $tools ?? '' }}
                    <x-bs-admin::button variant="ghost" color="primary" icon @click="hide()" :title="__('admin.close')" :aria-label="$closeLabel ?? __('admin.dismiss')">
                        <x-bs-admin::icon name="ri-close" class="size-5" />
                    </x-bs-admin::button>
                </div>
                {{ $bar ?? '' }}
                <div @class(['flex min-h-0 flex-1 flex-col gap-3.5 overflow-auto', 'px-5 py-4' => ! $work, '@container p-4 *:shrink-0' => $work])>{{ $slot }}</div>
                @if ($work)
                    {{ $footer ?? '' }}
                @elseif (isset($footer))
                    <div class="flex flex-wrap justify-end gap-2 border-t border-border px-5 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] max-[599.98px]:flex-col-reverse max-[599.98px]:*:w-full">{{ $footer }}</div>
                @endif
            </div>
        </div>
    @else
        <div x-show="open" x-cloak class="fixed inset-0 z-90 flex items-center justify-center p-4">
            <div x-show="open" x-transition.opacity @click="hide()" class="absolute inset-0 bg-gray-900/50"></div>

            <div x-show="open" x-transition
                 x-effect="if (open) $nextTick(() => $el.querySelector('[autofocus], button, [href], input, select, textarea')?.focus())"
                 role="dialog" aria-modal="true" @if ($title) aria-labelledby="{{ $tid }}" @endif
                 class="relative w-full {{ $box }} rounded-md border border-border bg-surface shadow-card">
                @if ($title)
                    <div class="flex items-center justify-between gap-3 border-b border-border px-4 py-3">
                        <h5 id="{{ $tid }}" class="text-lead font-semibold text-text">{{ $title }}</h5>
                        {{-- An icon control: muted ink keeps it >= 3:1 (the placeholder gray read 1.5:1). --}}
                        <button type="button" @click="hide()" aria-label="{{ __('admin.dismiss') }}"
                                class="-m-1 rounded p-1 text-text-muted transition-colors hover:text-text">
                            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" /></svg>
                        </button>
                    </div>
                @endif
                <div class="p-4">{{ $slot }}</div>
                @isset($footer)
                    <div class="flex flex-wrap justify-end gap-2 border-t border-border px-4 py-3 max-[599.98px]:flex-col-reverse max-[599.98px]:*:w-full">{{ $footer }}</div>
                @endisset
            </div>
        </div>
    @endif
</div>
