{{-- The price page while it is switched off or has no plan to show: answered with 404 and kept out of search. --}}
@use('App\Modules\Admin\Support\PricePage')
@extends('admin::price-page-frame')
@section('head')
    <meta name="robots" content="noindex">
@endsection
@section('main')
    <div class="bp-wrap bp-off">
        <h1>{{ __('price_page.off_heading') }}</h1>
        <p>{{ __('price_page.off_text') }}</p>
        @if (PricePage::supportUrl() !== null)
            <a class="bp-cta" href="{{ PricePage::supportUrl(__('price_page.heading')) }}">{{ __('price_page.button.talk') }}</a>
        @endif
    </div>
@endsection
