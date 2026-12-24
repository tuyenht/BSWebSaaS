{{-- A free-trial website's last footer line: the platform's name, linked when it has an address. --}}
<div class="sf-trl">
    <span>{{ __('storefront.trial.notice') }}</span>
    @if ($trial['line']['url'] !== null)
        <a class="sf-trl__link" href="{{ $trial['line']['url'] }}" rel="nofollow">{{ $trial['line']['name'] }}</a>
    @else
        <span class="sf-trl__name">{{ $trial['line']['name'] }}</span>
    @endif
</div>
