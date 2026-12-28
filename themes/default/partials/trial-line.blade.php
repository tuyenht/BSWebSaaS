{{-- A free-trial website's last footer line: the platform's name, linked when it has an address, and the platform's page to report this website (board «Website dùng thử», the footer line). --}}
<div class="sf-trl">
    <span>{{ __('storefront.trial.notice') }}</span>
    @if ($trial['line']['url'] !== null)
        <a class="sf-trl__link" href="{{ $trial['line']['url'] }}" rel="nofollow">{{ $trial['line']['name'] }}</a>
    @else
        <span class="sf-trl__name">{{ $trial['line']['name'] }}</span>
    @endif
    @if ($trial['line']['report'] !== null)
        <span aria-hidden="true">·</span>
        <a class="sf-trl__report" href="{{ $trial['line']['report'] }}" rel="nofollow"><svg class="sf-trl__flag" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 21V4h9l1 2h6v9h-7l-1-2H4"/></svg>{{ __('storefront.trial.report') }}</a>
    @endif
</div>
