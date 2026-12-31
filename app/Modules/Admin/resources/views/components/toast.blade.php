@props([
    'message' => '',
    'dismiss',
    'tone' => 'success',
    'undo' => null,
    'seq' => null,
    'state' => null,
    'raised' => false,
    'action' => null,
    'actionLabel' => null,
    'sticky' => false,
    'marked' => false,
])
@php
    // A short message at the bottom of the screen (design 03 .kh-toast, 21 .tm-tst), read out
    // politely. Success, info and a warning (`tone="warn"`) stay 6 seconds, then hide by themselves; with `undo` (the host's
    // public method that reverses the change) it shows "Hoàn tác" and stays 10 seconds. An error
    // (`tone="error"`), or any tone with `sticky` (plain-view form only), stays until the member closes it. "Đóng" hides it at once. $dismiss is the
    // host's public method that clears the message; with `seq` (the host's message counter, which
    // makes even the same words a new message) it is called with that number, and the host clears
    // only the message it names — so a timer that fires while a newer message is on its way never
    // takes the newer one away. A new message also replaces the element, clearing its timer. The live
    // region is always on the page, so a screen reader hears the text when it arrives.
    //
    // A screen that keeps its state in the browser passes `state`: an Alpine expression for its
    // message { text, tone, undo, seq, sticky, fault } (seq: a number new for each message; fault: a warning
    // about errors, with the error's icon and a warning's timing). The same look and the
    // same timing — an error or a `sticky` message stays until closed — with `dismiss` (called with the seq) and `undo`
    // naming the Alpine methods. `raised` lifts it above a bar stuck to the bottom of the screen
    // (the bar's height when it sets --bulk-bar-h, else 5.5rem). Otherwise it stands 0.5rem above the
    // settings save bar while that bar shows (the bar sets --sb-h), so it never covers "Lưu".
    // `action` (state only) names the Alpine method behind one more button, shown when the message
    // carries its label as `act` ("Thử lại", "Tải lại", "Mở …"); a message with one stays 10 seconds.
    // Without `state`, `action` names the host's public method and `actionLabel` its words, shown when set.
    // `marked` (plain-view form only) gives an error a red left edge and a red icon (design 04 .wn-toast.err).
    // Over a bar of buttons at the bottom of the page ([data-toast-clear]) it moves up to stand above it,
    // wherever the end of the page put that bar.
    // While a dialog is open the toast never lies over its controls (resources/js/admin-toast-spot.js): it
    // stands above the dialog (--toast-over), beside it, above a drawer's footer, or, with no room, under the
    // dialog's own layer with its timer held (over a drawer: where it is, its timer running).
    // The pointer or the focus leaving a box while it is under a dialog does not start its timer: the
    // placement starts it once the toast is back in sight.
    $serverAct = $state === null && $action !== null && $actionLabel !== null && $actionLabel !== '';
    $red = $marked && $tone === 'error';
    $icon = ['error' => 'ri-error-warning', 'info' => 'ri-information', 'warn' => 'ri-alert'][$tone] ?? 'ri-check';
    $wait = $undo || $serverAct ? 10000 : 6000;
    $call = $dismiss.'('.($seq !== null ? (int) $seq : '').')';
    $bottom = $raised ? 'bottom-[max(5.5rem,calc(var(--bulk-bar-h,0px)+0.5rem),env(safe-area-inset-bottom),var(--toast-over,0px))]' : 'bottom-[max(1rem,calc(var(--sb-h,0px)+0.5rem),env(safe-area-inset-bottom),var(--toast-over,0px))]';
    // each message box tells the placement it is on the screen, and when it leaves
    $spot = 'spot: null, place() { this.spot = this.$el.closest(\'[data-toast-spot]\'); window.bsToastSpot?.watch(this.spot) }, unplace() { window.bsToastSpot?.unwatch(this.spot) }';
    $box = 'pointer-events-auto flex flex-wrap items-center gap-x-3 gap-y-2 rounded-md bg-text-strong px-4 py-3 text-body text-surface shadow-lg';
    $btn = 'hit-area inline-flex min-h-control items-center whitespace-nowrap rounded border border-current px-3 font-semibold any-pointer-coarse:min-h-hit';
@endphp
<div role="status" aria-live="polite" data-toast-spot
     class="pointer-events-none fixed {{ $bottom }} left-1/2 z-95 w-[min(35rem,calc(100vw-1.5rem))] -translate-x-1/2">
    @if ($state !== null)
        <template x-for="s in (({{ $state }}) && ({{ $state }}).text ? [{{ $state }}] : [])" :key="s.seq">
            <div x-data="{ timer: null, end: 0, left: 0, arm(ms) { this.end = Date.now() + ms; this.timer = setTimeout(() => {{ $dismiss }}(s.seq), ms) }, hold() { if (this.timer === null) { return } clearTimeout(this.timer); this.timer = null; this.left = Math.max(0, this.end - Date.now()) }, release() { if (this.$el.closest('[data-spot=under]')) { this.$el._spotHeld = true; return } if (this.timer === null && s.tone !== 'error' && ! s.sticky) { this.arm(Math.max(this.left, 3000)) } }, init() { this.place(); if (s.tone !== 'error' && ! s.sticky) { this.left = s.undo || s.act ? 10000 : 6000; this.arm(this.left); } }, destroy() { clearTimeout(this.timer); this.unplace(); }, {{ $spot }} }"
                 x-on:mouseenter="hold()" x-on:mouseleave="release()" x-on:focusin="hold()" x-on:focusout="release()"
                 x-bind:data-tone="s.tone" class="{{ $box }}">
                <span x-show="s.tone === 'error' || (s.tone === 'warn' && s.fault)"><x-bs-admin::icon name="ri-error-warning" class="size-5 shrink-0" /></span>
                <span x-show="s.tone === 'info'"><x-bs-admin::icon name="ri-information" class="size-5 shrink-0" /></span>
                <span x-show="s.tone === 'warn' && ! s.fault"><x-bs-admin::icon name="ri-alert" class="size-5 shrink-0" /></span>
                <span x-show="! ['error', 'info', 'warn'].includes(s.tone)"><x-bs-admin::icon name="ri-check" class="size-5 shrink-0" /></span>
                <span class="min-w-0 flex-[1_1_13.75rem] [overflow-wrap:anywhere]" x-text="s.text"></span>
                @if ($action)
                    <button type="button" x-show="s.act" x-on:click="{{ $action }}()" class="{{ $btn }}" x-text="s.act"></button>
                @endif
                @if ($undo)
                    <button type="button" x-show="s.undo" data-toast-undo x-on:click="{{ $undo }}()" class="{{ $btn }}">{{ __('admin.undo') }}</button>
                @endif
                <button type="button" x-on:click="{{ $dismiss }}(s.seq)" class="{{ $btn }}">{{ __('admin.close') }}</button>
            </div>
        </template>
    @elseif ($message !== '')
        <div wire:key="toast-{{ md5($tone.$message.($undo ?? '').'|'.($serverAct ? $action : '').'|'.($seq ?? '')) }}"
             @if ($tone !== 'error' && ! $sticky)
                 x-data="{ timer: null, end: 0, left: {{ $wait }}, arm(ms) { this.end = Date.now() + ms; this.timer = setTimeout(() => this.$wire.{{ $call }}, ms) }, hold() { if (this.timer === null) { return } clearTimeout(this.timer); this.timer = null; this.left = Math.max(0, this.end - Date.now()) }, release() { if (this.$el.closest('[data-spot=under]')) { this.$el._spotHeld = true; return } if (this.timer === null) { this.arm(Math.max(this.left, 3000)) } }, init() { this.place(); this.arm({{ $wait }}) }, destroy() { clearTimeout(this.timer); this.unplace() }, {{ $spot }} }"
                 x-on:mouseenter="hold()" x-on:mouseleave="release()" x-on:focusin="hold()" x-on:focusout="release()"
             @else
                 x-data="{ init() { this.place() }, destroy() { this.unplace() }, {{ $spot }} }"
             @endif
             data-tone="{{ $tone }}"
             class="{{ $box }}{{ $red ? ' border-l-4 border-toast-danger' : '' }}">
            <x-bs-admin::icon :name="$icon" class="size-5 shrink-0{{ $red ? ' text-toast-danger' : '' }}" />
            <span class="min-w-0 flex-[1_1_13.75rem] [overflow-wrap:anywhere]">{{ $message }}</span>
            @if ($serverAct)
                <button type="button" wire:click="{{ $action }}" class="{{ $btn }}">{{ $actionLabel }}</button>
            @endif
            @if ($undo)
                <button type="button" data-toast-undo wire:click="{{ $undo }}"
                        class="{{ $btn }}">{{ __('admin.undo') }}</button>
            @endif
            <button type="button" wire:click="{{ $call }}"
                    class="hit-area inline-flex min-h-control items-center whitespace-nowrap rounded border border-current px-3 font-semibold any-pointer-coarse:min-h-hit">{{ __('admin.close') }}</button>
        </div>
    @endif
</div>
