{{-- The "view all" button under a card section: only when both its label and a safe link are set. --}}
@php($sfViewAllSafe = \App\Modules\Shared\Support\SafeLink::href($url ?? null))
@php($sfViewAllUrl = $sfViewAllSafe === null ? null : app(\App\Modules\Tenancy\Context\OwnHosts::class)->relative($sfViewAllSafe))
@if (($show ?? true) && ($label ?? '') !== '' && $sfViewAllUrl !== null)
<div class="sf-view-all">
    <a class="sf-view-all__link" href="{{ $sfViewAllUrl }}">{{ $label }}</a>
</div>
@endif
