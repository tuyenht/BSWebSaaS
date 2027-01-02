{{--
    Step two of sign-in, the owner's board «Bước 2 khi đăng nhập» (c-buoc-2-dang-nhap), inside the
    auth layout's card. One part for both ways of the step: $email (the emailed code) or the app's
    code (with its recovery codes). One way shows at a time, the safest the account has first; the
    others wait in «Dùng cách khác», safest first. Livewire\Concerns\PasskeySecondStep holds the ways,
    the passkey and the offer state; the browser's side is admin-passkey.js (lazy part bsPasskeyStep,
    on the empty element at the end, so nothing here waits for its download).
    A right code gives this browser a new session, and with a reminder to show the page stays: Livewire
    reads the form token of its next press from data-csrf here (the first one in the document).
    Expects: $email, $planeName, $host, $locked, $pkReady, $pkUnsupported, $pkBusy, $maskedEmail, $way,
    $wayName, $ways, $hasOther, $methodsOpen, $pkFallback, and the component's $phase, $method, $pkMsg,
    $code, $offerKind, $offerCodesLeft, $offerBusy, $offerError (+ $codeSent, $resent, $capText, $codeHeld and $noCode for the email).
--}}
@php
    // no member left at the emailed step: the page is on its way to the sign-in page, with no address to
    // send to or to name, so nothing but the way back is drawn
    $leaving = $email && $maskedEmail === '';
    $recovery = $way === 'recovery';
    $showPk = $way === 'pk';
    // the code shows on its own way, or once the passkey prompt was cancelled or refused: then the code
    // comes first and the passkey waits at the bottom as a retry
    $codeHere = ! $showPk || $pkFallback;
    $pkRetry = $showPk && $pkFallback && ! $locked;
    // an hourly cap that refused the code leaves nothing to send first: the field shows, with the reason
    // over it and «Gửi lại mã» under it
    $send = $email && $pkReady && $codeHere && ! $recovery && ! ($codeSent ?? true) && ! $codeHeld;
    $capLine = $email && $codeHere ? $capText : null;
    $needSend = $send && ! $locked;
    $showForm = $codeHere && (($send === false && ! $locked) || ($locked && ! $showPk));
    $codeMsg = $errors->first('code');
    $msg = match ($pkMsg) {
        'cancel' => ['info', 'ri-information', __('auth.step2_pk_cancelled')],
        'refused' => ['error', 'ri-error-warning', __('auth.step2_pk_refused', ['host' => $host])],
        'locked' => ['error', 'ri-lock-2', __('auth.step2_pk_locked')],
        default => $pkUnsupported && $method === '' ? ['info', 'ri-information', __('auth.step2_pk_unsupported')] : null,
    };
    $sub = match (true) {
        $methodsOpen => __('auth.step2_sub_list', ['way' => $wayName]),
        $pkRetry => $email ? __('auth.step2_sub_pk_fallback_email') : __('auth.step2_sub_pk_fallback_app'),
        $showPk => __('auth.step2_sub_pk'),
        $recovery => __('auth.step2_sub_recovery'),
        // with no code mailed the line never says one was
        $email => $pkReady || $noCode ? __('auth.step2_sub_email_ask', ['email' => $maskedEmail]) : __('auth.step2_sub_email', ['email' => $maskedEmail]),
        default => __('auth.step2_sub_app'),
    };
@endphp
<div class="auth-glass" data-csrf="{{ csrf_token() }}">
    <div class="auth-step">
        <div class="auth-step-brand">
            <span class="auth-step-ic" aria-hidden="true"><x-bs-admin::icon name="ri-shield-keyhole" /></span>
            <span class="auth-step-where"><span>{{ $planeName }}</span><span class="auth-step-host">{{ $host }}</span></span>
        </div>
        <div>
            <h1 class="auth-title auth-step-title">{{ __('auth.step2_title') }}</h1>
            {{-- the line says how to pass the step: once it is passed there is no code left to ask for --}}
            @if (! in_array($phase, ['offer', 'done'], true) && ! $leaving)
                <p class="auth-step-sub">{{ $sub }}</p>
            @endif
        </div>

        @if ($phase === 'done')
            <div class="auth-step-ok" role="status">
                <x-bs-admin::icon name="ri-checkbox-circle-line" />
                <strong>{{ __('auth.step2_done') }}</strong>
                <span>{{ __('auth.step2_opening') }}</span>
            </div>
        @elseif ($phase === 'offer')
            @php
                // the one reminder after a passed code (PasskeySecondStep::afterCodePassed): tone, glyph, bold title,
                // line, button. Recovery codes have three levels (board «Bước 2 khi đăng nhập»): a few left (info),
                // the last one (warn), none (error); each says so in its own title, never by colour alone.
                [$nudgeTone, $nudgeIcon, $nudgeTitle, $nudgeLine, $nudgeButton] = match (true) {
                    $offerKind === 'app' => ['info', 'ri-smartphone', __('auth.step2_nudge_app_title'), __('auth.step2_nudge_app_line'), __('auth.step2_nudge_app_btn')],
                    $offerKind === 'rc' && $offerCodesLeft === 0 => ['error', 'ri-alarm-warning', __('auth.step2_nudge_rc_none_title'), __('auth.step2_nudge_rc_none_line'), __('auth.step2_nudge_rc_btn')],
                    $offerKind === 'rc' && $offerCodesLeft === 1 => ['warn', 'ri-error-warning', trans_choice('auth.step2_nudge_rc_title', 1, ['count' => 1]), __('auth.step2_nudge_rc_last_line'), __('auth.step2_nudge_rc_btn')],
                    $offerKind === 'rc' => ['info', 'ri-key-2', trans_choice('auth.step2_nudge_rc_title', $offerCodesLeft, ['count' => $offerCodesLeft]), __('auth.step2_nudge_rc_line'), __('auth.step2_nudge_rc_btn')],
                    default => ['info', 'ri-fingerprint', __('auth.step2_offer_title'), __('auth.step2_offer_line', ['host' => $host]), __('auth.step2_offer_create')],
                };
                $nudgePasskey = $offerKind === 'pk';
                $nudgeSpent = $nudgePasskey && $offerError === 'refused';
            @endphp
            <div class="auth-step-ok auth-step-ok--tight" role="status">
                <x-bs-admin::icon name="ri-checkbox-circle-line" />
                <strong>{{ __('auth.step2_done') }}</strong>
            </div>
            {{-- a passkey made and not kept: its options are spent, so neither the invitation nor its button stays --}}
            @if (! $nudgeSpent)
                <div class="auth-alert auth-alert--{{ $nudgeTone }} auth-alert--icon">
                    <x-bs-admin::icon :name="$nudgeIcon" />
                    <span><b>{{ $nudgeTitle }}</b> {{ $nudgeLine }}</span>
                </div>
            @endif
            @if ($nudgeSpent)
                <p class="auth-step-err" id="step2-offer-refused" tabindex="-1" role="alert"><x-bs-admin::icon name="ri-error-warning" /><span>{{ __('auth.step2_offer_refused') }}</span></p>
            @elseif ($nudgePasskey && $offerError !== '')
                <p class="auth-step-err"><x-bs-admin::icon name="ri-error-warning" /><span>{{ $offerError === 'failed' ? __('auth.step2_offer_failed') : __('auth.step2_offer_error') }}</span></p>
            @endif
            <div class="auth-step-block">
                @if ($nudgePasskey && ! $nudgeSpent)
                    <button type="button" class="auth-submit auth-submit--big"
                            x-on:click="$dispatch('step2-offer-create')"
                            @if ($offerBusy) aria-busy="true" @endif>
                        <x-bs-admin::icon :name="$nudgeIcon" />
                        <span>{{ $offerBusy ? __('auth.step2_waiting') : $nudgeButton }}</span>
                    </button>
                @elseif (! $nudgePasskey)
                    <button type="button" class="auth-submit auth-submit--big" wire:click="offerOpen" wire:loading.attr="aria-busy" wire:target="offerOpen">
                        <x-bs-admin::icon :name="$nudgeIcon" />
                        <span>{{ $nudgeButton }}</span>
                    </button>
                @endif
                <button type="button" class="auth-submit auth-submit--secondary" wire:click="offerLater" wire:loading.attr="aria-busy" wire:target="offerLater">
                    <span>{{ __('auth.step2_offer_later') }}</span>
                </button>
                <p class="auth-step-hint auth-step-hint--center">{{ __('auth.step2_offer_later_hint', ['days' => \App\Modules\Admin\Livewire\TwoFactorChallenge::LATER_DAYS]) }}</p>
                @if ($nudgePasskey)
                    <label class="auth-step-check">
                        <input type="checkbox" wire:model="offerNoAsk">
                        <span>{{ __('auth.step2_offer_no_ask') }}</span>
                    </label>
                @endif
            </div>
        @elseif ($leaving)
            <div class="auth-step-links">
                <a class="auth-step-link" href="{{ \App\Modules\Admin\Support\AdminPlane::route('login') }}"><x-bs-admin::icon name="ri-arrow-left" /><span>{{ __('auth.step2_back') }}</span></a>
            </div>
        @elseif ($methodsOpen)
            {{-- the list takes the body's place (no drop-down, so no aria-expanded) --}}
            <p class="auth-step-lh" id="step2-list-title" tabindex="-1">{{ __('auth.step2_list_title') }}</p>
            <p class="auth-step-hint auth-step-list-hint">{{ __('auth.step2_list_hint') }}</p>
            <ul class="auth-step-list" aria-labelledby="step2-list-title">
                @foreach ($ways as $option)
                    <li wire:key="step2-way-{{ $option['key'] }}">
                        <button type="button" class="auth-step-opt" wire:click="useMethod('{{ $option['key'] }}')">
                            <span class="auth-step-opt-ic" aria-hidden="true"><x-bs-admin::icon :name="$option['icon']" /></span>
                            <span class="auth-step-opt-text">
                                <b>{{ $option['name'] }}@if ($option['best'])<span class="auth-step-tag">{{ __('auth.step2_safest') }}</span>@endif</b>
                                <small>{{ $option['desc'] }}</small>
                            </span>
                            <x-bs-admin::icon name="ri-arrow-right-s" class="auth-step-go" />
                        </button>
                    </li>
                @endforeach
            </ul>
            <div class="auth-step-links">
                <button type="button" class="auth-step-link" wire:click="closeMethods">{{ __('auth.step2_list_back', ['way' => $wayName]) }}</button>
            </div>
        @else
            @if ($showPk && ! $pkRetry)
                <div class="auth-step-block">
                    <button type="button" id="step2-pk" class="auth-submit auth-submit--big"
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
            {{-- one line at a time: a full cap takes the passkey's place, but not that of a locked step --}}
            @if ($msg !== null && ($capLine === null || $locked))
                <div class="auth-alert auth-alert--{{ $msg[0] }} auth-alert--icon" id="step2-msg" tabindex="-1" role="alert">
                    <x-bs-admin::icon :name="$msg[1]" />
                    <span>{{ $msg[2] }}</span>
                </div>
            @endif
            @if ($capLine !== null)
                <div class="auth-alert auth-alert--error auth-alert--icon" id="step2-cap" role="alert">
                    <x-bs-admin::icon name="ri-time" />
                    <span>{{ $capLine }}</span>
                </div>
            @elseif ($email && ($resent ?? '') === 'wait')
                <div class="auth-alert auth-alert--error" role="alert">{{ __('auth.otp_resend_wait') }}</div>
            @endif

            @if ($needSend)
                <div class="auth-step-block">
                    <button type="button" id="step2-send" class="auth-submit auth-step-send" wire:click="sendCode" wire:loading.attr="aria-busy" wire:target="sendCode">
                        <x-bs-admin::icon name="ri-mail-send" />
                        <span>{{ __('auth.step2_send', ['email' => $maskedEmail]) }}</span>
                    </button>
                    <p class="auth-step-hint auth-step-hint--center">{{ __('auth.step2_send_hint') }}</p>
                </div>
            @endif
            @if ($showForm)
                @php
                    // no email to look for when none was sent: the field then reads the cap's line above, or,
                    // once the cap has lifted, that a code has to be asked for
                    $noMail = $email && ! $recovery && $noCode;
                    $codeHelp = $codeMsg === '' && $noMail && $capLine !== null ? 'step2-cap' : 'step2-code-help';
                @endphp
                <form wire:submit="verify" class="auth-step-block" novalidate>
                    <label class="auth-label" for="code">{{ $recovery ? __('auth.recovery_label') : ($email ? __('auth.step2_label_email') : __('auth.step2_label_app')) }}</label>
                    <input id="code" type="text" wire:model="code" @if (! $showPk) autofocus @endif
                           autocomplete="one-time-code" inputmode="{{ $recovery ? 'text' : 'numeric' }}" maxlength="12"
                           placeholder="{{ $recovery ? 'ABCD-2345' : '123 456' }}"
                           class="auth-input auth-input--no-icon-left auth-input--no-action-right auth-input--code"
                           aria-describedby="{{ $codeHelp }}"
                           @if ($codeMsg !== '') aria-invalid="true" @endif
                           @disabled($locked)>
                    @if ($codeMsg !== '')
                        <p class="auth-step-err" id="step2-code-help"><x-bs-admin::icon name="ri-error-warning" /><span>{{ $codeMsg }}</span></p>
                    @elseif ($noMail && $capLine === null)
                        <p class="auth-step-hint" id="step2-code-help">{{ __('auth.step2_hint_email_none') }}</p>
                    @elseif (! $noMail)
                        <p class="auth-step-hint" id="step2-code-help">{{ $recovery ? __('auth.step2_hint_recovery') : ($email ? __('auth.step2_hint_email') : __('auth.step2_hint_app')) }}</p>
                    @endif
                    <button type="submit" class="auth-submit" wire:loading.attr="aria-busy" wire:target="verify"
                            @if ($locked) aria-disabled="true" @endif>
                        <span>{{ __('auth.verify') }}</span>
                    </button>
                    @if ($email && ! $recovery && (($codeSent ?? true) || ! $pkReady || $codeHeld))
                        <div class="auth-step-center">
                            <button type="button" class="auth-step-link" wire:click="resend" wire:loading.attr="disabled" wire:target="resend">{{ __('auth.otp_resend') }}</button>
                        </div>
                    @endif
                </form>
            @endif
            @if ($pkRetry)
                <div class="auth-step-or">{{ __('auth.step2_or') }}</div>
                <div class="auth-step-block">
                    <button type="button" id="step2-pk" class="auth-submit auth-submit--secondary"
                            x-on:click="$dispatch('step2-passkey-start')"
                            aria-describedby="step2-pk-hint">
                        <x-bs-admin::icon name="ri-fingerprint" />
                        <span>{{ __('auth.step2_pk_retry') }}</span>
                    </button>
                    <p class="auth-step-hint auth-step-hint--center" id="step2-pk-hint">{{ __('auth.step2_pk_retry_hint') }}</p>
                </div>
            @endif

            <div class="auth-step-links">
                @if ($hasOther)
                    <button type="button" id="step2-other" class="auth-step-link" wire:click="openMethods">{{ __('auth.step2_other') }}</button>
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
