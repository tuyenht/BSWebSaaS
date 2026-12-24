{{--
    Step 2 «Đổi email» (board 2g, 390 included): the card that takes the place of the code form, at the
    same address with ?doi-email=1, so it opens and closes with no script. «Quay lại» is a plain link: the
    sign-up and its code stay as they were, and the cursor goes back to the «Đổi email» it was opened from
    (the address names it). The old code stops working only once a code is mailed to the new email.

    Why the new email is refused shows under the field, and every refusal (the network's and the bot
    check's too) is read out with the field, where the cursor is; an email that has an account is not told
    apart here, as at step 1 (whoever proves its code learns it).
--}}
@extends('signup::layout', ['title' => __('signup.page.change.title')])

@section('card')
@php
    $bad = $errors->has('email');
    $described = implode(' ', array_keys(array_filter([
        'su-change-err' => $errors->has('form'),
        'su-new-email-err' => $bad,
        'su-bot-err' => $errors->has('bot'),
        'su-new-email-hint' => true,
    ])));
@endphp
@include('signup::partials.steps', ['current' => 2])
<h1 class="su-h">{{ __('signup.page.change.title') }}</h1>
<p class="su-ld">{{ __('signup.page.change.lead', ['email' => $current]) }}</p>
@if ($errors->has('form'))
    <div class="su-al su-al--bad" id="su-change-err" role="alert">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ \App\Modules\Signup\Http\Controllers\SignupController::withSupport($errors->first('form')) }}</span></div>
@endif
<form method="post" action="{{ route('signup.change-email') }}" novalidate data-su-once>
    @csrf
    <input type="hidden" name="{{ \App\Modules\Signup\Http\Controllers\SignupController::FORM_KEY }}" value="{{ $formKey }}">
    <label class="su-fl" for="su-new-email">{{ __('signup.page.change.new') }}</label>
    <div @class(['su-in', 'bad' => $bad])>
        <input id="su-new-email" name="email" type="email" inputmode="email" autocomplete="email" maxlength="254" required autofocus
            value="{{ old('email') }}" aria-describedby="{{ $described }}"
            @if ($bad) aria-invalid="true" @endif>
    </div>
    @if ($bad)
        <p class="su-err" id="su-new-email-err" role="alert">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $errors->first('email') }}</span></p>
    @endif
    <p class="su-hint" id="su-new-email-hint">{{ __('signup.page.change.hint') }}</p>
    @include('signup::partials.bot')
    <div class="su-acts">
        <a class="su-btn su-btn--o" href="{{ route('signup.start') }}#su-change">{{ __('signup.page.change.back') }}</a>
        <button type="submit" class="su-btn su-btn--f">{{ __('signup.page.change.submit') }}</button>
    </div>
</form>
@include('signup::partials.restart')
@endsection
