{{--
    What the passkey button of the sign-in card came to: one line at a time (`pk.msg`), in the card's one
    message box. The names are those of PasskeyFirstResult, plus `cancel` (the browser's prompt ended without
    a passkey). `too_many_tries` offers no way to the password: its field is paused by the same count.
    `switched_off` stays when the button has gone, and says why. A removed passkey reads as `refused`: nothing
    here tells whether an account exists.
--}}
@php
    $console = \App\Modules\Admin\Support\AdminPlane::isPlatform();
    $lines = [
        'cancel' => ['error', __('auth.step2_pk_cancelled'), true],
        'refused' => ['error', __('auth.pk_first_refused', ['host' => request()->getHost()]), true],
        'too_many_tries' => ['error', __('auth.pk_first_locked'), false],
        'not_user_verified' => ['info', __('auth.pk_first_unchecked'), true],
        ...($console ? ['synced_key' => ['info', __('auth.pk_first_synced'), true]] : []),
        'needs_password' => ['info', __('auth.pk_first_needs_password'), true],
        'email_unverified' => ['error', __('auth.pk_first_unverified'), false],
        'bot_check' => ['error', __('auth.captcha_failed'), false],
        'expired' => ['info', __('auth.pk_first_expired'), false],
        'switched_off' => ['info', __($console ? 'auth.pk_first_off_console' : 'auth.pk_first_off'), false],
    ];
@endphp
@foreach ($lines as $name => [$tone, $text, $toPassword])
    <div class="auth-alert auth-alert--{{ $tone }}" role="alert" x-show="pk.msg === '{{ $name }}'" x-cloak data-pk-line="{{ $name }}"><span>{{ $text }}</span>@if ($toPassword)<br><button type="button" class="auth-alert-act" x-on:click="document.getElementById('password').focus()">{{ __('auth.pk_first_to_password') }}</button>@endif</div>
@endforeach
