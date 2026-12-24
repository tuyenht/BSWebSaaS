{{--
    Step 1 after Google: «Hoàn tất đăng ký» (board 1h, 390 included; 1i for the errors). The email is shown,
    not asked: it comes from Google's answer kept on the server, and nothing the form sends can change it.
    Both ticks start empty. «Dùng email khác» drops Google's answer and starts step 1 again.
--}}
@extends('signup::layout', ['title' => __('signup.page.google.title')])

@section('card')
@php
    $bad = array_filter(['name' => $errors->has('name'), 'phone' => $errors->has('phone'), 'terms' => $errors->has('terms')]);
    $first = array_key_first($bad);
    $form = $errors->first('form');
@endphp
@include('signup::partials.steps', ['current' => 1])
<h1 class="su-h">{{ __('signup.page.google.title') }}</h1>
<p class="su-ld">{{ __('signup.page.google.lead') }}</p>

@if ($form !== '' || $bad !== [])
    <div class="su-al su-al--bad" role="alert">
        @include('signup::partials.icon', ['name' => $form === __('signup.page.error.ip_limit') ? 'clock' : 'alert'])
        <span>{{ \App\Modules\Signup\Http\Controllers\SignupController::withSupport(trim($form.' '.($bad !== [] ? trans_choice('signup.page.account.to_fix', count($bad), ['count' => count($bad)]) : ''))) }}</span>
    </div>
@endif

<form method="post" action="{{ route('signup.google.complete') }}" novalidate data-su-once>
    @csrf
    <span class="su-fl" id="su-g-email">{{ __('signup.page.google.email') }} <em>· {{ __('signup.page.google.from') }}</em></span>
    <div class="su-in su-in--lock" role="group" aria-labelledby="su-g-email">@include('signup::partials.google-mark')<span>{{ $account->email }}</span></div>

    <label class="su-fl" for="su-name">{{ __('signup.page.field.name') }}</label>
    <div @class(['su-in', 'bad' => isset($bad['name'])])>
        <input id="su-name" name="name" type="text" autocomplete="name" maxlength="100" required value="{{ old('name', $account->name) }}"
            @isset($bad['name']) aria-invalid="true" aria-describedby="su-name-err" @endisset @if ($first === 'name') autofocus @endif>
    </div>
    @error('name')<p class="su-err" id="su-name-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $message }}</span></p>@enderror

    <label class="su-fl" for="su-phone">{{ __('signup.page.field.phone') }} <em>· {{ __('signup.page.field.phone_why') }}</em></label>
    <div @class(['su-in', 'bad' => isset($bad['phone'])])>
        <input id="su-phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="40" required placeholder="0901 234 567" value="{{ old('phone') }}"
            @isset($bad['phone']) aria-invalid="true" aria-describedby="su-phone-err" @endisset @if ($first === 'phone') autofocus @endif>
    </div>
    @error('phone')<p class="su-err" id="su-phone-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $message }}</span></p>@enderror

    @include('signup::partials.ticks', ['first' => $first])

    <div class="su-go"><button type="submit" class="su-btn su-btn--f">{{ __('signup.page.google.submit') }}</button></div>
</form>
<div class="su-lnks">
    <form method="post" action="{{ route('signup.google.other') }}">@csrf<button type="submit" class="su-lk">{{ __('signup.page.google.other') }}</button></form>
</div>
@endsection
