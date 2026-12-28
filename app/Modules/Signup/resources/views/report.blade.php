{{--
    «Báo lạm dụng» on the sign-up board: the form, with its errors beside the fields; the thanks; and why a
    report was not sent. In that last state what was typed is kept in the form's hidden fields and «Gửi lại»
    sends it again. The website shown is the one that was looked up, never the address as typed.
--}}
@extends('signup::layout', ['title' => $state === 'sent' ? __('signup.report.sent_title') : __('signup.report.title')])

@section('card')
@if ($state === 'sent')
    <h1 class="su-h su-h--gap">{{ __('signup.report.sent_title') }}</h1>
    <div class="su-al su-al--ok" role="status">
        @include('signup::partials.icon', ['name' => 'check-circle'])
        <span>{{ __('signup.report.sent') }}</span>
    </div>
    <a class="su-btn su-btn--o" href="{{ $website->url }}">{{ __('signup.report.back') }}</a>
@elseif ($state !== null)
<form method="post" action="{{ $action }}" data-su-once>
    @csrf
    <h1 class="su-h su-h--gap">{{ __('signup.report.title') }}</h1>
    <div @class(['su-al', 'su-al--bad' => $state === 'failed', 'su-al--warn' => $state !== 'failed']) role="alert">
        @include('signup::partials.icon', ['name' => $state === 'failed' ? 'alert' : 'clock'])
        <span>{{ match ($state) {
            'limit' => __('signup.report.limit'),
            'website_limit' => __('signup.report.website_limit'),
            'too_fast' => __('signup.page.error.too_fast'),
            default => __('signup.report.failed'),
        } }}</span>
    </div>
    <input type="hidden" name="kind" value="{{ old('kind') }}">
    <input type="hidden" name="description" value="{{ old('description') }}">
    <input type="hidden" name="email" value="{{ old('email') }}">
    @if ($turnstileKey !== null)
        <div class="cf-turnstile su-ts" data-sitekey="{{ $turnstileKey }}" data-appearance="interaction-only"></div>
    @endif
    <button type="submit" class="su-btn su-btn--f">{{ __('signup.report.again') }}</button>
</form>
@else
@php
    $toFix = count($errors->keys());
    $first = collect(['kind', 'description', 'email'])->first(fn (string $field): bool => $errors->has($field));
@endphp
<form method="post" action="{{ $action }}" novalidate data-su-once>
    @csrf
    <h1 class="su-h">{{ __('signup.report.title') }}</h1>
    <p class="su-ld">{{ __('signup.report.website') }} <b>{{ $website->host }}</b></p>

    @if ($toFix > 0)
        <div class="su-al su-al--bad" role="alert">
            @include('signup::partials.icon', ['name' => 'alert'])
            <span>{{ trans_choice('signup.page.account.to_fix', $toFix, ['count' => $toFix]) }}</span>
        </div>
    @endif

    <label class="su-fl" for="su-kind">{{ __('signup.report.field.kind') }}</label>
    <div @class(['su-sel', 'bad' => $errors->has('kind')])>
        <select id="su-kind" name="kind" required
            @error('kind') aria-invalid="true" aria-describedby="su-kind-err" @enderror @if ($first === 'kind') autofocus @endif>
            <option value="">{{ __('signup.report.field.kind_pick') }}</option>
            @foreach ($kinds as $kind)
                <option value="{{ $kind->value }}" @selected(old('kind') === $kind->value)>{{ $kind->label() }}</option>
            @endforeach
        </select>
    </div>
    @error('kind')<p class="su-err" id="su-kind-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $message }}</span></p>@enderror

    <label class="su-fl" for="su-description">{{ __('signup.report.field.description') }} <em>· {{ __('signup.report.field.optional') }}</em></label>
    <textarea @class(['su-ta', 'bad' => $errors->has('description')]) id="su-description" name="description" rows="4"
        placeholder="{{ __('signup.report.field.description_example') }}"
        @error('description') aria-invalid="true" aria-describedby="su-description-err" @enderror @if ($first === 'description') autofocus @endif>{{ "\n".old('description') }}</textarea>
    @error('description')<p class="su-err" id="su-description-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $message }}</span></p>@enderror

    <label class="su-fl" for="su-email">{{ __('signup.report.field.email') }} <em>· {{ __('signup.report.field.email_why') }}</em></label>
    <div @class(['su-in', 'bad' => $errors->has('email')])>
        <input id="su-email" name="email" type="email" inputmode="email" autocomplete="email" maxlength="254"
            placeholder="{{ __('signup.report.field.email_example') }}" value="{{ old('email') }}"
            aria-describedby="su-email-hint{{ $errors->has('email') ? ' su-email-err' : '' }}"
            @error('email') aria-invalid="true" @enderror @if ($first === 'email') autofocus @endif>
    </div>
    @error('email')<p class="su-err" id="su-email-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $message }}</span></p>@enderror
    <p class="su-hint" id="su-email-hint">{{ __('signup.report.field.hint') }}</p>

    @if ($turnstileKey !== null)
        <div class="cf-turnstile su-ts" data-sitekey="{{ $turnstileKey }}" data-appearance="interaction-only"></div>
    @endif

    <div class="su-go"><button type="submit" class="su-btn su-btn--f">{{ __('signup.report.submit') }}</button></div>
</form>
@endif
@endsection
