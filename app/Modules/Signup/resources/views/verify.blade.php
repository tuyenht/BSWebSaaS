{{--
    Step 2 «Xác minh email» (board 2a waiting, 2b wrong code, 2c five wrong codes, 2d already had a
    trial, 2e phone). Six boxes that take a pasted code, move on by themselves and bring up the number
    pad (signup.js); without a script they are six plain boxes and the form still works. «Gửi lại mã»
    appears when the 60 seconds are up; «Đổi email» goes back to step 1, filled in again.

    A proved code ($proved) is where these steps end for now: the account is made by the step that
    follows, which is not built yet.

    Each form carries the sign-up it was drawn for ($formKey), so a page left open in another tab is
    drawn again instead of acting on a newer sign-up. $kept: step 1 was sent again within the resend
    wait and the sign-up whose code was mailed goes on; $unsent: no code went out yet for this one.
--}}
@extends('signup::layout', ['title' => __('signup.page.verify.title')])

@section('card')
@php
    $proved ??= false;
    $trialUsed ??= false;
    $unsent ??= false;
    $kept ??= false;
    $link = static fn (?string $url, string $text): string => $url === null ? e($text) : '<a class="su-lk" href="'.e($url).'">'.e($text).'</a>';
@endphp
@include('signup::partials.steps', ['current' => 2])
<h1 class="su-h">{{ __('signup.page.verify.title') }}</h1>
<p class="su-ld">{{ $unsent ? __('signup.page.verify.lead_unsent', ['email' => $masked]) : __('signup.page.verify.lead', ['email' => $masked]) }}</p>

@if ($trialUsed)
    <div class="su-al su-al--inf" role="alert">
        @include('signup::partials.icon', ['name' => 'info'])
        <span>{!! __('signup.page.verify.trial_used', ['paid' => e(__('signup.page.verify.paid')), 'sign_in' => $link($signInUrl, __('signup.page.verify.sign_in'))]) !!}</span>
    </div>
@elseif (! $proved)
    @php
        $locked = $lockedMinutes > 0;
        $codeError = $errors->first('code');
        // «check_failed» is a temporary server error, not a wrong code: the boxes keep their normal look.
        $wrongCode = $codeError !== '' && ! session('su_soft_error');
        $typed = str_split(str_pad(substr((string) old('code', ''), 0, 6), 6, ' '));
    @endphp
    @if ($errors->has('form'))
        <div class="su-al su-al--bad" role="alert">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $errors->first('form') }}</span></div>
    @endif
    @if ($locked)
        <div class="su-al su-al--bad" role="alert">
            @include('signup::partials.icon', ['name' => 'clock'])
            <span>{!! __('signup.page.verify.locked', ['minutes' => $lockedMinutes, 'change' => '<button type="submit" form="su-change" class="su-lk">'.e(__('signup.page.verify.change_email_inline')).'</button>']) !!}</span>
        </div>
    @endif
    @if ($sent && ! $locked && ! $errors->any())
        <p class="su-okm" role="status">@include('signup::partials.icon', ['name' => 'check'])<span>{{ __('signup.page.verify.sent') }}</span></p>
    @endif
    @if ($kept && ! $locked && ! $errors->any())
        <p class="su-okm" role="status">@include('signup::partials.icon', ['name' => 'check'])<span>{{ __('signup.page.verify.kept', ['change' => __('signup.page.verify.change_email')]) }}</span></p>
    @endif

    <form method="post" action="{{ route('signup.verify') }}" novalidate data-su-once>
        @csrf
        <input type="hidden" name="{{ \App\Modules\Signup\Http\Controllers\SignupController::FORM_KEY }}" value="{{ $formKey }}">
        <p class="su-fl" id="su-code-label">{{ __('signup.page.verify.code') }}</p>
        <div @class(['su-otp', 'bad' => $wrongCode]) role="group" aria-labelledby="su-code-label"
            @if ($codeError !== '') aria-describedby="su-code-err" @endif>
            @foreach ($typed as $i => $digit)
                <input name="code[]" type="text" inputmode="numeric" pattern="[0-9]*" data-su-digit
                    autocomplete="{{ $i === 0 ? 'one-time-code' : 'off' }}"
                    aria-label="{{ __('signup.page.verify.digit', ['n' => $i + 1]) }}"
                    value="{{ trim($digit) }}"
                    @if ($wrongCode) aria-invalid="true" @endif
                    @disabled($locked) @if ($i === 0 && ! $locked) autofocus @endif>
            @endforeach
        </div>
        @if ($codeError !== '')
            <p class="su-err" id="su-code-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $codeError }}</span></p>
        @endif
        <p class="su-hint">{{ __('signup.page.verify.hint') }}</p>
        <div class="su-go">
            <button type="submit" data-su-verify @class(['su-btn', 'su-btn--f' => ! $locked, 'su-btn--dis' => $locked]) @disabled($locked)>{{ __('signup.page.verify.submit') }}</button>
        </div>
    </form>

    <div class="su-lnks">
        <form method="post" action="{{ route('signup.resend') }}">
            @csrf
            <input type="hidden" name="{{ \App\Modules\Signup\Http\Controllers\SignupController::FORM_KEY }}" value="{{ $formKey }}">
            @if ($resendIn > 0)
                <span data-su-resend-in="{{ $resendIn }}" data-text="{{ __('signup.page.verify.resend_in', ['time' => ':time']) }}">{{ __('signup.page.verify.resend_in', ['time' => intdiv($resendIn, 60).':'.str_pad((string) ($resendIn % 60), 2, '0', STR_PAD_LEFT)]) }}</span>
            @endif
            @if ($turnstileKey !== null)
                <div class="cf-turnstile su-ts" data-sitekey="{{ $turnstileKey }}" data-appearance="interaction-only"></div>
            @endif
            <button type="submit" class="su-lk" data-su-resend @if ($resendIn > 0) hidden @endif>{{ __('signup.page.verify.resend') }}</button>
        </form>
        <form method="post" action="{{ route('signup.change-email') }}" id="su-change">
            @csrf
            <input type="hidden" name="{{ \App\Modules\Signup\Http\Controllers\SignupController::FORM_KEY }}" value="{{ $formKey }}">
            <button type="submit" class="su-lk">{{ __('signup.page.verify.change_email') }}</button>
        </form>
    </div>
@endif
@endsection
