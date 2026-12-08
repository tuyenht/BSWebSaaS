{{--
    Step two of sign-in, the owner's board «Bước 2 khi đăng nhập» (c-buoc-2-dang-nhap), inside the
    auth layout's card. One part for both ways of the step: $email (the emailed code) or the app's
    code (with its recovery codes). Livewire\Concerns\PasskeySecondStep holds the passkey and offer
    state; the browser's side is admin-passkey.js (lazy part bsPasskeyStep, on the empty element at
    the end, so nothing here waits for its download).
    Expects: $email, $planeName, $host, $locked, $pkReady, $pkUnsupported, $pkBusy, $maskedEmail, and
    the component's $phase, $pkMsg, $code, $offerBusy, $offerError (+ $useRecovery for the app, $codeSent and
    $resent for the email).
--}}
@php
    $recovery = ! $email && ($useRecovery ?? false);
    $showPk = $pkReady && ! $recovery;
    $needSend = $email && $pkReady && ! ($codeSent ?? true);
    $codeMsg = $errors->first('code');
    $msg = match ($pkMsg) {
        'cancel' => ['info', 'ri-information', __('auth.step2_pk_cancelled')],
        'refused' => ['error', 'ri-error-warning', __('auth.step2_pk_refused', ['host' => $host])],
        'locked' => ['error', 'ri-lock-2', __('auth.step2_pk_locked')],
        default => $pkUnsupported ? ['info', 'ri-information', __('auth.step2_pk_unsupported')] : null,
    };
@endphp
<div class="auth-glass">
    <div class="auth-step">
        <div class="auth-step-brand">
            <span class="auth-step-ic" aria-hidden="true"><x-bs-admin::icon name="ri-shield-keyhole" /></span>
            <span>{{ $planeName }} · {{ $host }}</span>
        </div>
        <div>
            <h1 class="auth-title auth-step-title">{{ __('auth.step2_title') }}</h1>
            <p class="auth-step-sub">
                @if ($pkReady)
                    {{ $email ? __('auth.step2_sub_pk_email') : __('auth.step2_sub_pk_app') }}
                @else
                    {{ $email ? __('auth.step2_sub_email', ['email' => $maskedEmail]) : __('auth.step2_sub_app') }}
                @endif
            </p>
        </div>

        @if ($phase === 'done')
            <div class="auth-step-ok" role="status">
                <x-bs-admin::icon name="ri-checkbox-circle-line" />
                <strong>{{ __('auth.step2_done') }}</strong>
                <span>{{ __('auth.step2_opening') }}</span>
            </div>
        @elseif ($phase === 'offer')
            <div class="auth-step-ok auth-step-ok--tight">
                <x-bs-admin::icon name="ri-checkbox-circle-line" />
                <strong>{{ __('auth.step2_done') }}</strong>
            </div>
            <div class="auth-alert auth-alert--info auth-alert--icon">
                <x-bs-admin::icon name="ri-fingerprint" />
                <span>{{ __('auth.step2_offer_line', ['host' => $host]) }}</span>
            </div>
            @if ($offerError)
                <p class="auth-step-err"><x-bs-admin::icon name="ri-error-warning" /><span>{{ __('auth.step2_offer_error') }}</span></p>
            @endif
            <div class="auth-step-block">
                <button type="button" class="auth-submit auth-submit--big"
                        x-on:click="$dispatch('step2-offer-create')"
                        @if ($offerBusy) aria-busy="true" @endif>
                    <x-bs-admin::icon name="ri-fingerprint" />
                    <span>{{ $offerBusy ? __('auth.step2_waiting') : __('auth.step2_offer_create') }}</span>
                </button>
                <button type="button" class="auth-submit auth-submit--secondary" wire:click="offerLater" wire:loading.attr="aria-busy" wire:target="offerLater">
                    <span>{{ __('auth.step2_offer_later') }}</span>
                </button>
                <label class="auth-step-check">
                    <input type="checkbox" wire:model="offerNoAsk">
                    <span>{{ __('auth.step2_offer_no_ask') }}</span>
                </label>
            </div>
        @else
            @if ($showPk)
                <div class="auth-step-block">
                    <button type="button" class="auth-submit auth-submit--big"
                            x-on:click="$dispatch('step2-passkey-start')"
                            aria-describedby="step2-pk-hint"
                            @if ($locked) aria-disabled="true" @endif
                            @if ($pkBusy) aria-busy="true" @endif>
                        @if ($pkBusy)
                            <x-bs-admin::icon name="ri-loader-4" class="auth-spinner" />
                        @else
                            <x-bs-admin::icon name="ri-fingerprint" />
                        @endif
                        <span>{{ $pkBusy ? __('auth.step2_waiting') : __('auth.step2_pk_use') }}</span>
                    </button>
                    <p class="auth-step-hint auth-step-hint--center" id="step2-pk-hint">{{ $pkBusy ? __('auth.step2_pk_hint_wait') : __('auth.step2_pk_hint') }}</p>
                    @if ($pkBusy)
                        <div class="auth-step-center">
                            <button type="button" class="auth-step-link" wire:click="passkeyCancel">{{ __('auth.step2_pk_cancel') }}</button>
                        </div>
                    @endif
                </div>
            @endif
            @if ($msg !== null)
                <div class="auth-alert auth-alert--{{ $msg[0] }} auth-alert--icon" role="alert">
                    <x-bs-admin::icon :name="$msg[1]" />
                    <span>{{ $msg[2] }}</span>
                </div>
            @endif
            @if ($email && ($resent ?? '') === 'wait')
                <div class="auth-alert auth-alert--error" role="alert">{{ __('auth.otp_resend_wait') }}</div>
            @endif
            @if ($showPk)
                <div class="auth-step-or">{{ $email ? __('auth.step2_or_email') : __('auth.step2_or_app') }}</div>
            @endif

            @if ($needSend)
                <div class="auth-step-block">
                    <button type="button" class="auth-submit auth-submit--secondary" wire:click="sendCode" wire:loading.attr="aria-busy" wire:target="sendCode">
                        <x-bs-admin::icon name="ri-mail-send" />
                        <span>{{ __('auth.step2_send', ['email' => $maskedEmail]) }}</span>
                    </button>
                    <p class="auth-step-hint auth-step-hint--center">{{ __('auth.step2_send_hint') }}</p>
                </div>
            @else
                <form wire:submit="verify" class="auth-step-block" novalidate>
                    <label class="auth-label" for="code">{{ $recovery ? __('auth.recovery_label') : ($email ? __('auth.step2_label_email') : __('auth.step2_label_app')) }}</label>
                    <input id="code" type="text" wire:model="code" @if (! $showPk) autofocus @endif
                           autocomplete="one-time-code" inputmode="{{ $recovery ? 'text' : 'numeric' }}" maxlength="12"
                           placeholder="{{ $recovery ? 'ABCD-2345' : '123 456' }}"
                           class="auth-input auth-input--no-icon-left auth-input--no-action-right auth-input--code"
                           aria-describedby="step2-code-help"
                           @if ($codeMsg !== '') aria-invalid="true" @endif
                           @disabled($locked)>
                    @if ($codeMsg !== '')
                        <p class="auth-step-err" id="step2-code-help"><x-bs-admin::icon name="ri-error-warning" /><span>{{ $codeMsg }}</span></p>
                    @else
                        <p class="auth-step-hint" id="step2-code-help">{{ $recovery ? __('auth.step2_hint_recovery') : ($email ? __('auth.step2_hint_email') : __('auth.step2_hint_app')) }}</p>
                    @endif
                    <button type="submit" @class(['auth-submit', 'auth-submit--secondary' => $showPk]) wire:loading.attr="aria-busy" wire:target="verify"
                            @if ($locked) aria-disabled="true" @endif>
                        <span>{{ __('auth.verify') }}</span>
                    </button>
                    @if ($email)
                        <div class="auth-step-center">
                            <button type="button" class="auth-step-link" wire:click="resend" wire:loading.attr="disabled" wire:target="resend">{{ __('auth.otp_resend') }}</button>
                        </div>
                    @endif
                </form>
            @endif

            <div class="auth-step-links">
                @if (! $email)
                    <button type="button" class="auth-step-link" wire:click="switchMode">{{ $recovery ? __('auth.step2_use_app') : __('auth.step2_use_recovery') }}</button>
                @endif
                <a class="auth-step-link" href="{{ \App\Modules\Admin\Support\AdminPlane::route('login') }}"><x-bs-admin::icon name="ri-arrow-left" /><span>{{ __('auth.step2_back') }}</span></a>
            </div>
        @endif
    </div>

    {{-- the browser's side (admin-passkey.js, lazy part bsPasskeyStep): says when the browser has no passkeys, runs the prompt a click asks for --}}
    <div hidden x-ignore wire:ignore.self data-bs-lazy="bsPasskeyStep" x-data="bsPasskeyStep"
         x-on:step2-passkey-start.window="start()"
         x-on:step2-passkey-get.window="get($event.detail.options)"
         x-on:step2-offer-create.window="offer()"
         x-on:step2-passkey-abort.window="abort()"
         x-on:step2-passkey-unknown.window="unknown($event.detail)"
         x-on:step2-passkey-locked.window="relock($event.detail.seconds)"></div>
</div>
