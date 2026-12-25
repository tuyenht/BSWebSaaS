@extends('mcp::layout')
{{-- Why this person cannot allow the application now ($why, Enums\StopScreen): it explains and closes. --}}
@php
    $words = 'mcp.stop.'.$why->value;
    $names = ['website' => $site['name'] ?? '', 'host' => ($site['host'] ?? '') !== '' ? $site['host'] : ($site['name'] ?? '')];
@endphp
@section('title', __($words.'.title'))
@section('body')
    <div class="auth-alert auth-alert--{{ $why->tone() }} auth-alert--icon" id="mc-reason" role="alert">@include('mcp::icon', ['name' => $why->icon()])<span>{{ __($words.'.text', $names) }}</span></div>
    <div class="auth-step-block">
        @include('mcp::close', ['reason' => 'mc-reason'])
        <p class="auth-step-hint auth-step-hint--center">{{ __($words.'.hint') }}</p>
    </div>
@endsection
@section('script')
    @include('mcp::close-script')
@endsection
