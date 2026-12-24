{{--
    «Đăng nhập bằng khóa truy cập» under the sign-in button. The browser's side is admin-passkey-first.js (lazy
    part bsPasskeyFirst, on the empty element at the end): a press before it has arrived waits for it (`want`).
    No button where the browser has no passkeys, or where that part cannot be loaded.
--}}
<button type="button" class="auth-passkey" data-pk-first x-ref="passkey" x-show="pk.on" x-bind:disabled="pk.busy" x-bind:aria-busy="pk.busy ? 'true' : null"
        x-on:click="pk.msg = ''; pk.busy = pk.want = true; $dispatch('passkey-first-start')">
    <svg x-show="! pk.busy" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 11v3M7.5 7.5A6 6 0 0 1 18 11v1.5M6 11a6 6 0 0 1 .4-2.1M6 14.5V11M9 18.5c.6-1.3 1-2.8 1-4.5v-3a2 2 0 1 1 4 0v1M14 15.5c0 1.6-.3 3.1-.9 4.5M17.5 16.5c-.1 1-.3 2-.6 3"/></svg>
    <svg x-show="pk.busy" x-cloak class="auth-spinner" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" opacity=".25"/><path fill="currentColor" opacity=".75" d="M4 12a8 8 0 0 1 8-8V0C5.373 0 0 5.373 0 12h4z"/></svg>
    <span x-show="! pk.busy &amp;&amp; ! ['cancel', 'refused', 'expired'].includes(pk.msg)">{{ __('auth.pk_first_use') }}</span>
    <span x-show="! pk.busy &amp;&amp; ['cancel', 'refused', 'expired'].includes(pk.msg)" x-cloak>{{ __('auth.step2_pk_retry') }}</span>
    <span x-show="pk.busy" x-cloak>{{ __('auth.pk_first_wait') }}</span>
</button>
<p class="auth-note" role="status" x-show="pk.on &amp;&amp; pk.busy" x-cloak>{{ __('auth.step2_pk_hint_wait') }}</p>
<div hidden x-ignore wire:ignore.self data-bs-lazy="bsPasskeyFirst" x-data="bsPasskeyFirst({{ max(1, (int) config('session.lifetime')) * 60 }})"
     x-on:passkey-first-start.window="start()" x-on:passkey-first-stop.window="stop()"></div>
