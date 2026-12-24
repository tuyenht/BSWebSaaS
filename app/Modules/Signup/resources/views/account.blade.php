{{--
    Step 1 «Tạo tài khoản» (board 1a/1c; errors 1b, 1e, 1f): each error under its field, one summary line at
    the top of the card (role=alert), the cursor in the first field to fix. Both ticks start empty;
    the second is optional. «Email này đã có tài khoản» shows only after that address's code was
    proved (step 2 sends the person back here): the form itself answers a used and a new address alike.
--}}
@extends('signup::layout', ['title' => __('signup.page.account.title')])

@section('card')
@php
    $link = static fn (?string $url, string $text, bool $newTab = false): string => $url === null
        ? e($text)
        : '<a class="su-lk" href="'.e($url).'"'.($newTab ? ' target="_blank" rel="noopener"' : '').'>'.e($text).'</a>';
    $bad = [
        'name' => $errors->has('name'),
        'email' => $emailTaken || $errors->has('email'),
        'phone' => $errors->has('phone'),
        'password' => $errors->has('password'),
        'terms' => $errors->has('terms'),
    ];
    $toFix = count(array_filter($bad));
    $first = array_search(true, $bad, true);
    $form = $errors->first('form') ?: ($gone ? __('signup.page.error.gone') : '');
    $described = static fn (string $field, string ...$more): string => trim(implode(' ', [...$more, ($bad[$field] ?? false) ? 'su-'.$field.'-err' : '']));
@endphp
<form method="post" action="{{ route('signup.store') }}" novalidate data-su-once>
    @csrf
    @include('signup::partials.steps', ['current' => 1])
    <h1 class="su-h">{{ __('signup.page.account.title') }}</h1>
    <p class="su-ld">{{ __('signup.page.account.lead') }}</p>

    @if ($form !== '' || $toFix > 0)
        <div class="su-al su-al--bad" role="alert">
            @include('signup::partials.icon', ['name' => $form === __('signup.page.error.ip_limit') ? 'clock' : 'alert'])
            <span>{{ \App\Modules\Signup\Http\Controllers\SignupController::withSupport(trim($form.' '.($toFix > 0 ? trans_choice('signup.page.account.to_fix', $toFix, ['count' => $toFix]) : ''))) }}</span>
        </div>
    @endif

    <label class="su-fl" for="su-name">{{ __('signup.page.field.name') }}</label>
    <div @class(['su-in', 'bad' => $bad['name']])>
        <input id="su-name" name="name" type="text" autocomplete="name" maxlength="100" required value="{{ old('name') }}"
            @if ($bad['name']) aria-invalid="true" aria-describedby="su-name-err" @endif @if ($first === 'name') autofocus @endif>
    </div>
    @error('name')<p class="su-err" id="su-name-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $message }}</span></p>@enderror

    <label class="su-fl" for="su-email">{{ __('signup.page.field.email') }}</label>
    <div @class(['su-in', 'bad' => $bad['email']])>
        <input id="su-email" name="email" type="email" inputmode="email" autocomplete="email" maxlength="254" required
            placeholder="{{ __('signup.page.field.email_example') }}" value="{{ old('email') }}"
            @if ($bad['email']) aria-invalid="true" aria-describedby="su-email-err" @endif @if ($first === 'email') autofocus @endif>
    </div>
    @if ($emailTaken)
        <p class="su-err" id="su-email-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{!! __('signup.page.error.email_taken', ['sign_in' => $link($signInUrl, __('signup.page.sign_in')), 'reset' => $link($resetUrl, __('signup.page.reset'))]) !!}</span></p>
    @else
        @error('email')<p class="su-err" id="su-email-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $message }}</span></p>@enderror
    @endif

    <label class="su-fl" for="su-phone">{{ __('signup.page.field.phone') }} <em>· {{ __('signup.page.field.phone_why') }}</em></label>
    <div @class(['su-in', 'bad' => $bad['phone']])>
        <input id="su-phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="40" required value="{{ old('phone') }}"
            @if ($bad['phone']) aria-invalid="true" aria-describedby="su-phone-err" @endif @if ($first === 'phone') autofocus @endif>
    </div>
    @error('phone')<p class="su-err" id="su-phone-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $message }}</span></p>@enderror

    <label class="su-fl" for="su-password">{{ __('signup.page.field.password') }}</label>
    <div @class(['su-in', 'bad' => $bad['password']])>
        <input id="su-password" name="password" type="password" autocomplete="new-password" maxlength="200" required
            aria-describedby="{{ $described('password', 'su-password-hint') }}"
            @if ($bad['password']) aria-invalid="true" @endif @if ($first === 'password') autofocus @endif>
        <button type="button" class="su-sx" data-su-reveal aria-controls="su-password" aria-pressed="false"
            data-show="{{ __('signup.page.field.show') }}" data-hide="{{ __('signup.page.field.hide') }}" hidden>
            @include('signup::partials.icon', ['name' => 'eye'])<span data-su-label>{{ __('signup.page.field.show') }}</span>
        </button>
    </div>
    <p class="su-hint" id="su-password-hint">{{ __('signup.page.field.password_hint') }}</p>
    @error('password')<p class="su-err" id="su-password-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $message }}</span></p>@enderror

    <div class="su-ck">
        <input id="su-terms" name="terms" type="checkbox" value="1" required @checked(old('terms'))
            @if ($bad['terms']) aria-invalid="true" aria-describedby="su-terms-err" @endif @if ($first === 'terms') autofocus @endif>
        <label for="su-terms">{!! __('signup.page.field.terms', ['terms' => $link($termsUrl, __('signup.page.field.terms_link'), true), 'privacy' => $link($privacyUrl, __('signup.page.field.privacy_link'), true)]) !!}</label>
    </div>
    @error('terms')<p class="su-err" id="su-terms-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $message }}</span></p>@enderror

    <div class="su-ck">
        <input id="su-marketing" name="marketing" type="checkbox" value="1" @checked(old('marketing'))>
        <label for="su-marketing">{{ __('signup.page.field.marketing') }}</label>
    </div>

    @include('signup::partials.bot')

    {{-- the check above failed: the cursor on the button, so its message is in view --}}
    <div class="su-go"><button type="submit" class="su-btn su-btn--f" @if ($errors->has('bot')) autofocus aria-describedby="su-bot-err" @endif>{{ __('signup.page.account.continue') }}</button></div>
</form>
@endsection
