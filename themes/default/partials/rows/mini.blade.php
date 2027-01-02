{{--
    The small footer («Gọn: một dòng thông tin công ty»): the company's legal name (or the holder saved for the copyright line), its business number and the links
    to the terms and the privacy pages, in the middle of one line that wraps. The mark of the Ministry of Industry
    and Trade and a free-trial website's line stay, as in every footer. $footerRows['last']: RowsView.
--}}
@php
    $rwWho = $footerRows['last']['owner'];
    $rwNumber = is_string($brand['license'] ?? null) ? trim($brand['license']) : '';
@endphp
<div class="sf-rw sf-rw__last sf-rw__last--center sf-rw__mini" style="{{ $footerRows['last']['style'] }}">
    <div class="sf-container">
        <p>
            {{ implode(' · ', array_filter([$rwWho === null ? null : '© '.$rwWho, $rwNumber === '' ? null : __('storefront.license', ['number' => $rwNumber])])) }}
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
