{{--
    Step 1 when the way through Google opened no card ($why, a SignupController::GOOGLE_*): why, and the ways on.
    «Google chưa trả về được» (board 1k), that Google account signs in to another account (1l, 390 included), its
    email has an account (1m), Google not ready (1o), the card's hour over (1p), the free trial used (1q). The
    cursor starts on the first way on, which reads the reason out. The email shown is the one Google gave to
    this browser a moment ago.
--}}
@extends('signup::layout', ['title' => __($why === 'trial' ? 'signup.page.google.title' : 'signup.page.account.title')])

@section('card')
@php
    $link = static fn (?string $url, string $text): string => $url === null ? e($text) : '<a class="su-lk" href="'.e($url).'">'.e($text).'</a>';
    [$tone, $icon, $text] = match ($why) {
        'linked' => ['bad', 'alert', e(__('signup.page.google.linked'))],
        'taken' => ['bad', 'alert', __('signup.page.error.email_taken', ['sign_in' => $link($signInUrl, __('signup.page.sign_in')), 'reset' => $link($resetUrl, __('signup.page.reset'))])],
        'unready' => ['warn', 'info', e(__('signup.page.google.unready'))],
        'expired' => ['warn', 'clock', e(__('signup.page.google.expired'))],
        'trial' => ['bad', 'alert', __('signup.page.verify.trial_used', ['paid' => e(__('signup.page.verify.paid')), 'sign_in' => $link($signInUrl, __('signup.page.verify.sign_in'))])],
        default => ['bad', 'alert', e(__('signup.page.google.failed'))],
    };
    $signIn = $why === 'linked' && $signInUrl !== null;
    $start = route('signup.start');
@endphp
@include('signup::partials.steps', ['current' => 1])
<h1 class="su-h">{{ __($why === 'trial' ? 'signup.page.google.title' : 'signup.page.account.title') }}</h1>
<div class="su-al su-al--{{ $tone }}" id="su-g-why" role="{{ $tone === 'bad' ? 'alert' : 'status' }}">@include('signup::partials.icon', ['name' => $icon])<span>{!! $text !!}</span></div>
@if (in_array($why, ['taken', 'trial'], true))
    @if ($email !== '')
        @include('signup::partials.google-email', ['email' => $email])
    @endif
    @if ($why === 'taken')
        <p class="su-hint">{{ __('signup.page.google.none_made') }}</p>
        <div class="su-or">{{ __('signup.page.google.or') }}</div>
        <a class="su-btn su-btn--o" href="{{ $start }}" autofocus aria-describedby="su-g-why">{{ __('signup.page.google.other') }}</a>
    @else
        <div class="su-lnks"><a class="su-lk" href="{{ $start }}" autofocus aria-describedby="su-g-why">{{ __('signup.page.google.other') }}</a></div>
    @endif
@else
    @if ($googleReady)
        @include('signup::partials.google-button', ['label' => __($why === 'expired' ? 'signup.page.google.button' : 'signup.page.google.again'), 'or' => __('signup.page.google.or'), 'describedBy' => 'su-g-why'])
    @elseif ($signIn)
        <a class="su-btn su-btn--f" href="{{ $signInUrl }}" autofocus aria-describedby="su-g-why">@include('signup::partials.google-mark', ['plain' => true])<span>{{ __('signup.page.google.sign_in') }}</span></a>
        <div class="su-or">{{ __('signup.page.google.or') }}</div>
    @endif
    <a @class(['su-btn', 'su-btn--o' => $signIn, 'su-btn--f' => ! $signIn]) href="{{ $start }}" @unless ($googleReady || $signIn) autofocus aria-describedby="su-g-why" @endunless>{{ __('signup.page.google.by_hand') }}</a>
@endif
@endsection
