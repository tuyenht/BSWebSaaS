{{--
    «Google chưa trả về được» (board 1k): why, and both ways on. The cursor starts on the first of them, which
    reads the reason out. Without a Google app ready, only the form is offered.
--}}
@extends('signup::layout', ['title' => __('signup.page.account.title')])

@section('card')
@include('signup::partials.steps', ['current' => 1])
<h1 class="su-h">{{ __('signup.page.account.title') }}</h1>
<div class="su-al su-al--bad" id="su-g-why" role="alert">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ __('signup.page.google.failed') }}</span></div>
@if ($googleReady)
    @include('signup::partials.google-button', ['label' => __('signup.page.google.again'), 'or' => __('signup.page.google.or'), 'describedBy' => 'su-g-why'])
@endif
<a class="su-btn su-btn--f" href="{{ route('signup.start') }}" @unless ($googleReady) autofocus aria-describedby="su-g-why" @endunless>{{ __('signup.page.google.by_hand') }}</a>
@endsection
