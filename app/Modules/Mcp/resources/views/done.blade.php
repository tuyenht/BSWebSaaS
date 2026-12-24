@extends('mcp::layout')
{{-- The choice was made ($choice: allowed or denied). The tab then goes to the application, which waits at
     $next, an address of this computer it registered: after a moment to read, or at once without scripts. --}}
@section('title', __('mcp.done.'.$choice.'.title'))
@section('head')
    <noscript><meta http-equiv="refresh" content="0;url={{ $next }}"></noscript>
@endsection
@section('body')
    <div class="auth-step-ok" role="status">@include('mcp::icon', $choice === 'allowed' ? ['name' => 'checkbox-circle'] : ['name' => 'close-circle', 'class' => 'mc-off'])<strong>{{ __('mcp.done.'.$choice.'.done') }}</strong><span>{{ __('mcp.done.'.$choice.'.line') }}</span></div>
    <div class="auth-step-block" id="mc-done" data-next="{{ $next }}">
        @include('mcp::close')
    </div>
@endsection
@section('script')
    @include('mcp::close-script', ['focus' => true])
    <script>
        setTimeout(function () { window.location.replace(document.getElementById('mc-done').getAttribute('data-next')); }, 1500);
    </script>
@endsection
