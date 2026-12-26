{{-- Where the issued invoice $r is looked up: its code, which opens the provider's page when there is a link; the words that say there is no code yet; and that it was corrected. $wide: in a card, all on one line. --}}
@php $words = $r['lookup'] !== '' ? $r['lookup'] : ($r['link'] !== '' ? __('admin.payments.inv_f_url') : ''); @endphp
@if ($r['link'] !== '')
    <a href="{{ $r['link'] }}" target="_blank" rel="noopener noreferrer" @class(['hit-area text-primary-text underline [overflow-wrap:anywhere]', 'font-mono' => $r['lookup'] !== ''])>{{ $words }}<span class="sr-only"> {{ __('leads.new_tab') }}</span></a>
@elseif ($words !== '')
    <span class="font-mono [overflow-wrap:anywhere]">{{ $words }}</span>
@else
    <span class="text-small text-text-muted">{{ __('admin.payments.inv_no_lookup') }}</span>
@endif
@if ($r['corrected'])
    @if ($wide) · @else<br>@endif<span class="text-small text-text-muted">{{ __('admin.payments.inv_corrected') }}</span>
@endif
