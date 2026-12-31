{{--
    «Màn hình đã khóa» (board 01, `lockShow`): the box over a locked page, in the frame of a website's admin and,
    alone ($page), on the page a locked session gets (admin::screen-lock). A child of <body>, because the cover hides
    every other child (admin-screen-lock.css); a native dialog, so it lies over whatever is open.
    Driven by Alpine.data('bsScreenLock') in resources/js/admin-screen-lock.js. The server alone unlocks
    (ScreenLockController): the box only asks. `key` names the session (SignedInDevices::keyOf), so a lock kept
    in this browser for an earlier sign-in never covers a new one; `member` names whose page it is, and only
    that member's own proof opens it.
--}}
@php
    $page ??= false;
    $member = auth()->user();
    $lockName = $member?->name ?? __('admin.account');
    $lockData = \Illuminate\Support\Js::from([
        'page' => $page,
        'key' => \App\Modules\Admin\Support\SignedInDevices::keyOf(session()->getId()),
        'member' => $member === null ? '' : \App\Modules\Admin\Support\SignedInDevices::memberTag($member),
        'home' => route('admin.dashboard'),
        'lock' => route('admin.session.lock'),
        'unlock' => route('admin.session.unlock'),
        'state' => route('admin.session.state'),
        'password' => \App\Modules\Shared\Support\Cast::string($member?->getAuthPassword()) !== '',
        'app' => $member?->hasAuthenticatorApp() ?? false,
        'words' => [
            'missing' => __('leads.export_pw_required'),
            'wrong' => __('leads.export_pw_wrong'),
            'codeMissing' => __('leads.export_code_format'),
            'codeWrong' => __('leads.export_code_wrong'),
            'throttled' => __('leads.export_throttled'),
            'offline' => __('admin.lock.offline'),
            'failed' => __('admin.lock.failed'),
        ],
    ]);
    $quiet = 'flex min-h-control w-full items-center justify-center rounded px-3 py-2 text-body font-medium transition-colors hover:bg-surface-hover disabled:pointer-events-none disabled:opacity-60';
@endphp
<dialog x-data="bsScreenLock({{ $lockData }})" data-lock-cover tabindex="-1" closedby="none" aria-modal="true" aria-labelledby="sl-name" aria-describedby="sl-state"
        class="fixed inset-0 z-100 m-0 size-full max-h-none max-w-none overflow-y-auto border-0 bg-bg p-4 text-text open:flex">
    <div class="m-auto w-full max-w-[22.5rem] rounded-md border border-border bg-surface px-4 py-7 text-center shadow-lg sm:px-7">
        <span aria-hidden="true" class="mb-3.5 inline-grid size-15 place-items-center rounded-full bg-primary-text/10 text-[calc(1.25rem+var(--user-text-boost))] font-bold text-primary-text">{{ \App\Modules\Admin\Support\DisplayName::initials($lockName) }}</span>
        <p id="sl-name" class="mb-0.5 text-lead font-semibold wrap-anywhere text-text-strong">{{ $lockName }}</p>
        <p id="sl-state" class="mb-4.5 flex items-center justify-center gap-1.5 text-small text-text-muted">
            <x-bs-admin::icon name="ri-lock-2" class="size-4" />{{ __('admin.lock.state') }}
        </p>

        <template x-if="! wipe">
            <form novalidate x-on:submit.prevent.stop="unlock()">
                <p x-show="! hasPassword && hasApp" class="mb-3 text-start text-small text-text">{{ __('admin.lock.code_only') }}</p>
                <p x-show="noWay" class="mb-3 text-start text-small text-text">{{ __('admin.lock.no_way') }}</p>
                <template x-if="! noWay">
                    <div>
                        <label for="sl-field" class="mb-1.5 block text-start text-small font-semibold text-text-strong" x-text="byCode ? @js(__('leads.export_code')) : @js(__('leads.export_pw'))">{{ __('leads.export_pw') }}</label>
                        <div class="relative">
                            <input id="sl-field" data-lock-first x-model="value" x-on:input="typed()" x-bind:disabled="off"
                                   class="field block w-full min-w-0 rounded border border-border-input bg-surface px-3 text-text transition-colors focus:border-primary-text aria-invalid:border-danger-text"
                                   x-bind:class="byCode ? 'tracking-[0.2em]' : 'pe-16'"
                                   type="password" x-bind:type="byCode || show ? 'text' : 'password'" x-bind:inputmode="byCode ? 'numeric' : 'text'"
                                   autocomplete="current-password" x-bind:autocomplete="byCode ? 'one-time-code' : 'current-password'"
                                   x-bind:aria-invalid="['missing', 'wrong', 'throttled'].includes(state) ? 'true' : null" x-bind:aria-describedby="message ? 'sl-msg' : null">
                            <button type="button" x-show="! byCode" x-on:click="show = ! show" x-bind:disabled="off" aria-pressed="false" x-bind:aria-pressed="show ? 'true' : 'false'"
                                    aria-label="{{ __('admin.account.pw_show') }}" x-bind:aria-label="show ? @js(__('admin.account.pw_hide')) : @js(__('admin.account.pw_show'))"
                                    class="absolute end-0 top-0 min-h-control min-w-14 rounded px-2.5 text-small font-semibold text-primary-text disabled:opacity-60"
                                    x-text="show ? @js(__('leads.export_hide')) : @js(__('leads.export_show'))">{{ __('leads.export_show') }}</button>
                        </div>
                    </div>
                </template>
                <template x-if="message">
                    <div id="sl-msg" x-bind:role="state === 'throttled' ? 'status' : 'alert'" class="mt-2 flex items-start gap-1.5 text-start text-small" x-bind:class="['offline', 'failed'].includes(state) ? 'text-text' : 'text-danger-text'">
                        <x-bs-admin::icon name="ri-error-warning" class="mt-0.5 size-4 shrink-0" x-show="['missing', 'wrong', 'failed'].includes(state)" />
                        <x-bs-admin::icon name="ri-time" class="mt-0.5 size-4 shrink-0" x-show="state === 'throttled'" />
                        <x-bs-admin::icon name="ri-wifi-off" class="mt-0.5 size-4 shrink-0" x-show="state === 'offline'" />
                        <span x-text="message"></span>
                    </div>
                </template>
                <x-bs-admin::button type="submit" class="mt-3.5 w-full" data-lock-go x-bind:disabled="off" x-bind:aria-busy="state === 'busy' ? 'true' : null">
                    <x-bs-admin::icon name="ri-loader-4" class="size-4 motion-safe:animate-spin" x-show="state === 'busy'" x-cloak />
                    <span x-text="noWay ? @js(__('errors.expired.login')) : (state === 'busy' ? @js(__('admin.account.checking')) : @js(__('admin.lock.open')))">{{ __('admin.lock.open') }}</span>
                </x-bs-admin::button>
                <button type="button" x-show="hasPassword && hasApp" x-on:click="other()" x-bind:disabled="off" class="{{ $quiet }} mt-1.5 text-primary-text"
                        x-text="byCode ? @js(__('leads.export_use_pw')) : @js(__('leads.export_use_code'))">{{ __('leads.export_use_code') }}</button>
                <button type="button" x-on:click="leave()" class="{{ $quiet }} mt-0.5 text-text-muted">{{ __('admin.logout') }}</button>
            </form>
        </template>

        {{-- Signing out clears the text this device keeps: asked first, inside the box. --}}
        <template x-if="wipe">
            <div role="alertdialog" aria-labelledby="sl-ask" aria-describedby="sl-ask-note" class="text-start">
                <p id="sl-ask" class="mb-1.5 text-body font-semibold text-text-strong">{{ __('errors.warn.wipe_ask') }}</p>
                <p id="sl-ask-note" class="mb-3.5 text-small text-text-muted" x-text="noWay ? @js(__('admin.lock.wipe_note_no_way')) : @js(__('admin.lock.wipe_note'))">{{ __('admin.lock.wipe_note') }}</p>
                <x-bs-admin::button variant="outline" color="neutral" class="w-full" data-lock-first x-on:click="stay()">{{ __('admin.back') }}</x-bs-admin::button>
                <x-bs-admin::button color="danger" class="mt-2 w-full" x-on:click="signOut()">
                    <x-bs-admin::icon name="ri-delete-bin" class="size-4" />{{ __('errors.warn.wipe_ask_go') }}
                </x-bs-admin::button>
            </div>
        </template>

        <form method="POST" action="{{ route('admin.logout') }}" class="hidden" data-bs-signout x-ref="out">@csrf</form>
    </div>
</dialog>
