{{-- The "view all" button under a card section: only when both its label and a safe link are set. --}}
@php($sfViewAllUrl = ($sfViewAllUrl = \App\Modules\Shared\Support\SafeLink::href($url ?? null)) === null ? null : app(\App\Modules\Tenancy\Context\OwnHosts::class)->relative($sfViewAllUrl))
@if (($show ?? true) && ($label ?? '') !== '' && $sfViewAllUrl !== null)
<div class="sf-view-all">
    <a class="sf-view-all__link" href="{{ $sfViewAllUrl }}">{{ $label }}</a>
</div>
@endif
