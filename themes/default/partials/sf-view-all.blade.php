{{-- The "view all" button under a card section: only when it has its words and a link. A link chosen for it
     (`view_all_url_do`) is drawn as every block button is (ButtonLink::of); else the plain address: a safe one, or a
     part of the page, a phone or a mail (ButtonLink::viewAllDirect). --}}
@php
    if (is_array(($props ?? [])['view_all_url_do'] ?? null)) {
        $sfViewAll = \App\Modules\Theme\Components\ButtonLink::of($props, 'view_all_url');
    } else {
        $sfViewAllSafe = \App\Modules\Shared\Support\SafeLink::href($url ?? null);
        $sfViewAllHref = $sfViewAllSafe === null
            ? \App\Modules\Theme\Components\ButtonLink::viewAllDirect($url ?? null)
            : app(\App\Modules\Tenancy\Context\OwnHosts::class)->relative($sfViewAllSafe);
        $sfViewAll = $sfViewAllHref === null ? null : ['href' => $sfViewAllHref, 'blank' => false, 'download' => false];
    }
    $sfViewAll ??= \App\Modules\Theme\Components\ButtonLink::unset($props ?? [], 'view_all_url');
@endphp
@if (($show ?? true) && ($label ?? '') !== '' && $sfViewAll !== null)
<div class="sf-view-all">
    <a class="sf-view-all__link" href="{{ $sfViewAll['href'] }}"@if ($sfViewAll['blank']) target="_blank" rel="noopener"@elseif ($sfViewAll['download']) download=""@endif>{{ $label }}@if ($sfViewAll['blank'])<span class="sr-only"> {{ __('storefront.new_tab') }}</span>@endif</a>
</div>
@endif
