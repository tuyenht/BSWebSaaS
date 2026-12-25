@extends('mcp::layout')
{{-- The authenticator app must be on before anything is asked (Http\AuthenticatorFirst). The account page opens
     in a new tab, $continue asks for this address again, and $notYet says that the app is still off. --}}
@php
    $turnOn = __('auth.step2_nudge_app_btn');
    $again = __('mcp.authenticator.again');
    $page = __('admin.account.title');
@endphp
@section('title', __('mcp.authenticator.title'))
@section('body')
    <div class="auth-alert auth-alert--info auth-alert--icon" role="status">@include('mcp::icon', ['name' => 'shield-keyhole'])<span>{{ __('mcp.authenticator.text') }}</span></div>
    <ol class="mc-steps">
        <li>{!! __('mcp.authenticator.step_on', ['button' => '<b>'.e($turnOn).'</b>', 'page' => e($page)]) !!}</li>
        <li>{!! __('mcp.authenticator.step_back', ['again' => '<b>'.e($again).'</b>']) !!}</li>
    </ol>
    <div class="auth-step-block">
        <a class="auth-submit auth-submit--big" href="{{ route('platform.account', ['tab' => 'security']) }}#ac-h-tfa" target="_blank" rel="noopener">@include('mcp::icon', ['name' => 'external-link'])<span>{{ $turnOn }}</span></a>
        <a id="mc-again" class="auth-submit auth-submit--secondary" href="{{ $continue }}" @if ($notYet) aria-describedby="mc-not-yet" @endif><span>{{ $again }}</span></a>
        @if ($notYet)
            <div class="auth-alert auth-alert--error auth-alert--icon" id="mc-not-yet" role="alert">@include('mcp::icon', ['name' => 'error-warning'])<span>{{ __('mcp.authenticator.not_yet', ['page' => $page]) }}</span></div>
        @endif
        <p class="auth-step-hint auth-step-hint--center">{{ __('mcp.authenticator.note') }}</p>
    </div>
@endsection
@if ($notYet)
@section('script')
<script>
    // The answer to the press: back at the button that was pressed, with the reason under it in view.
    document.getElementById('mc-again').focus({ preventScroll: true });
    document.getElementById('mc-not-yet').scrollIntoView({ block: 'center' });
</script>
@endsection
@endif
