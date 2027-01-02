{{--
    The last line of a footer made of rows ($footerRows['last'], RowsView: what no item above already shows,
    the policy links, whom the copyright sentence names and who made the website); the year is the website's own.
--}}
@php
    $rwMark = "\u{E000}";   // stands for a bold name inside a translated sentence
    $rwHolder = $footerRows['last']['holder'];
    $rwFrom = $footerRows['last']['from'];
    $rwSentence = $rwFrom !== null && $rwFrom < $footerYear
        ? __('storefront.copyright_range', ['from' => $rwFrom, 'to' => $footerYear, 'name' => $rwMark])
        : __('storefront.copyright', ['year' => $footerYear, 'name' => $rwMark]);
    [$rwBefore, $rwAfter] = array_pad(explode($rwMark, $rwSentence, 2), 2, '');
    $rwCredit = $footerRows['last']['credit'];
    [$rwBy, $rwByEnd] = array_pad(explode($rwMark, __('storefront.credit', ['name' => $rwMark]), 2), 2, '');
@endphp
<div class="sf-rw sf-rw__last{{ $footerRows['last']['align'] === 'c' ? ' sf-rw__last--center' : '' }}" style="{{ $footerRows['last']['style'] }}"@isset($footerRows['last']['mark']) data-ch="{{ $footerRows['last']['mark'] }}"@endisset>
    <div class="sf-container">
        @if ($footerRows['last']['legal'] !== [])
        <p>{{ implode(' · ', $footerRows['last']['legal']) }}</p>
        @endif
@if ($footerRows['last']['links'] !== null)
@include('theme::partials.rows.items.menu', $footerRows['last']['links'])
@endif
        <p>
            @if ($rwHolder !== null){{ $rwBefore }}<strong>{{ $rwHolder }}</strong>{{ $rwAfter }}@else{{ __('storefront.rights_unnamed', ['year' => $footerYear]) }}@endif

            @if ($rwCredit !== null)
            <span>- {{ $rwBy }}@if ($rwCredit['url'] !== null)<a class="sf-rw__credit" href="{{ $rwCredit['url'] }}" rel="noopener"><strong>{{ $rwCredit['label'] }}</strong><span class="sr-only"> {{ __('storefront.external') }}</span></a>@else<strong>{{ $rwCredit['label'] }}</strong>@endif{{ $rwByEnd }}</span>
            @endif
@include('theme::partials.consent-links')
        </p>
        @if ($footerRows['last']['seal'] !== null)
@include('theme::partials.rows.items.bct', ['rwSeal' => $footerRows['last']['seal']])
        @endif
@if (! empty($trial['line']))
@include('theme::partials.trial-line')
@endif
    </div>
</div>
