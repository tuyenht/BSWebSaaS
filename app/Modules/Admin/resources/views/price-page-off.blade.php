{{-- The price page while it is switched off or has no plan to show: answered with 404 and kept out of search. --}}
@extends('admin::price-page-frame')
@section('head')
    <meta name="robots" content="noindex">
@endsection
@section('main')
    <div class="bp-wrap bp-off">
        <h1>{{ __('price_page.off_heading') }}</h1>
        <p>{{ __('price_page.off_text') }}</p>
    </div>
@endsection
