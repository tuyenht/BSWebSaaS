@extends('mcp::layout')
{{-- «Cho phép Claude Code truy cập website?». The form carries only the key of this request and the choice.
     Nothing takes the focus on load, so a stray Enter cannot allow anything. --}}
@section('title', __('mcp.consent.title'))
@section('lead', __('mcp.consent.lead'))
@section('body')
    <p class="mc-who">{{ __('mcp.consent.signed_in') }} <b>{{ $person }}</b> · {{ $email }}</p>
    <p class="mc-sec" id="mc-sc">{{ __('mcp.consent.scopes') }}</p>
    <ul class="mc-scopes" aria-labelledby="mc-sc">
        @foreach (['mcp:read' => ['read', 'eye'], 'mcp:import' => ['import', 'draft'], 'mcp:redirects' => ['redirects', 'route']] as $scope => [$word, $icon])
            @if (in_array($scope, $scopes, true))
                <li class="mc-scope"><span class="mc-scope-ic" aria-hidden="true">@include('mcp::icon', ['name' => $icon])</span><span><b>{{ __('mcp.scope.'.$word.'.name') }}</b><small>{{ __('mcp.scope.'.$word.'.desc') }}</small></span></li>
            @endif
        @endforeach
    </ul>
    <div class="mc-term"><b>{{ __('mcp.consent.term') }}</b><span>{{ __('mcp.consent.term_note') }}</span></div>
    @if ($failed)
        <div class="auth-alert auth-alert--error auth-alert--icon" role="alert">@include('mcp::icon', ['name' => 'error-warning'])<span>{{ __('mcp.consent.failed') }}</span></div>
    @endif
    <form method="post" action="{{ route('mcp.oauth.decide') }}" class="auth-step-block" id="mc-form" autocomplete="off">
        @csrf
        <input type="hidden" name="request" value="{{ $key }}">
        <button type="submit" name="decision" value="allow" id="mc-ok" class="auth-submit auth-submit--big"><span data-idle>@include('mcp::icon', ['name' => 'check'])</span><span data-busy hidden>@include('mcp::icon', ['name' => 'loader-4', 'class' => 'auth-spinner'])</span><span data-label aria-live="polite">{{ __('mcp.consent.allow') }}</span></button>
        <button type="submit" name="decision" value="deny" class="auth-submit auth-submit--secondary"><span>{{ __('mcp.consent.deny') }}</span></button>
        <p class="auth-step-hint auth-step-hint--center">{{ __('mcp.consent.note') }}</p>
    </form>
@endsection
@section('script')
<script>
    (function () {
        var form = document.getElementById('mc-form');
        var ok = document.getElementById('mc-ok');
        var label = ok.querySelector('[data-label]');
        var idle = label.textContent;
        var sent = false;
        function busy(on, allow) {
            sent = on;
            form.querySelectorAll('button').forEach(function (b) { b.setAttribute('aria-disabled', on ? 'true' : 'false'); });
            ok.setAttribute('aria-busy', on && allow ? 'true' : 'false');
            ok.querySelector('[data-idle]').hidden = on && allow;
            ok.querySelector('[data-busy]').hidden = !(on && allow);
            label.textContent = on && allow ? @json(__('mcp.consent.saving')) : idle;
        }
        form.addEventListener('submit', function (e) {
            if (sent) { e.preventDefault(); return; }
            busy(true, !e.submitter || e.submitter === ok);
        });
        // Back to this page from the browser's memory: the buttons answer again.
        window.addEventListener('pageshow', function (e) { if (e.persisted) { busy(false, false); } });
    })();
</script>
@endsection
