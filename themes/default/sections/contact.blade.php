{{-- A number or an address saved with its `tel:` / `mailto:` prints bare, in a link that works; an address's
     `?subject=…` stays in the link only. A field holding two numbers prints as typed and dials the first. --}}
@php
    $sfPhone = is_string($props['phone'] ?? null) ? $props['phone'] : '';
    if (preg_match('/\A\s*tel:/i', $sfPhone, $sfPrefix) === 1) {
        $sfPhone = rawurldecode(substr($sfPhone, strlen($sfPrefix[0])));
    }
    $sfDial = \App\Modules\Theme\Components\ButtonLink::firstNumber($sfPhone);
    $sfTel = \App\Modules\Theme\Components\ButtonLink::tel($sfDial) ?? 'tel:'.preg_replace('/[^+\d]/', '', $sfDial);
    $sfEmail = is_string($props['email'] ?? null) ? $props['email'] : '';
    $sfMailHref = 'mailto:'.$sfEmail;
    if (preg_match('/\A\s*mailto:/i', $sfEmail, $sfPrefix) === 1) {
        $sfMailHref = \App\Modules\Theme\Components\ButtonLink::legacy($sfEmail);
        $sfEmail = rawurldecode(explode('?', substr($sfEmail, strlen($sfPrefix[0])))[0]);
        $sfMailHref ??= 'mailto:'.$sfEmail;
    } else {
        $sfEmail = explode('?', $sfEmail)[0];
    }
@endphp
@if (\App\Modules\Theme\Components\SectionProps::choice($props, 'variant', \App\Modules\Theme\Components\SectionProps::CONTACT_VARIANTS) === 'cards')
{{-- The card look (opt-in): one card per contact way, then the map. Card titles are h3, so a
     block without its own heading prints a visually hidden h2 above them. The address card may add
     a small line of working hours under the address. --}}
@php($sfMap = \App\Modules\Shared\Support\SafeLink::href($props['map_embed'] ?? null, config('cms.map_hosts')))
@php($sfZalo = is_string($props['zalo'] ?? null) ? \App\Modules\Theme\Components\ButtonLink::zalo($props['zalo']) : null)
@php($sfHid = $sfMap === null ? null : 'sf-map-h-'.substr(md5((string) $sfMap.($props['heading'] ?? '')), 0, 8).\App\Modules\Theme\Components\MapLink::seq())
<section class="contact contact--cards">
@if (! empty($props['heading']))
    <h2 class="contact__heading"@if ($sfHid !== null) id="{{ $sfHid }}"@endif>{{ $props['heading'] }}</h2>
@else
    <h2 class="sr-only"@if ($sfHid !== null) id="{{ $sfHid }}"@endif>{{ __('storefront.contact_info') }}</h2>
@endif
    <ul class="sf-contact-cards">
@if (! empty($sfPhone))
        <li class="sf-contact-card">
            <span class="sf-contact-card__icon">@include('theme::partials.sf-icon', ['name' => 'phone', 'size' => 24])</span>
            <div>
                <h3 class="sf-contact-card__title">{{ \App\Modules\Theme\Components\SectionProps::text($props, 'phone_label', __('storefront.contact_phone')) }}</h3>
                <a class="sf-contact-card__value" href="{{ $sfTel }}"{!! \App\Modules\Shared\Support\BuilderPreview::field('phone') !!}>{{ $sfPhone }}</a>
            </div>
        </li>
@endif@if ($sfZalo !== null)
        <li class="sf-contact-card">
            <span class="sf-contact-card__icon sf-contact-card__icon--zalo" aria-hidden="true">Zalo</span>
            <div>
                <h3 class="sf-contact-card__title">Zalo</h3>
                <a class="sf-contact-card__value" href="{{ $sfZalo }}" target="_blank" rel="noopener">{{ \App\Modules\Theme\Components\SectionProps::text($props, 'zalo_label', __('storefront.contact_zalo_cta')) }}<span class="sr-only"> {{ __('storefront.new_tab') }}</span></a>
            </div>
        </li>
@endif
@if (! empty($sfEmail))
        <li class="sf-contact-card">
            <span class="sf-contact-card__icon">@include('theme::partials.sf-icon', ['name' => 'email', 'size' => 24])</span>
            <div>
                <h3 class="sf-contact-card__title">{{ \App\Modules\Theme\Components\SectionProps::text($props, 'email_label', __('storefront.contact_email')) }}</h3>
                <a class="sf-contact-card__value" href="{{ $sfMailHref }}"{!! \App\Modules\Shared\Support\BuilderPreview::field('email') !!}>{{ $sfEmail }}</a>
            </div>
        </li>
@endif
@if (! empty($props['address']))
        <li class="sf-contact-card">
            <span class="sf-contact-card__icon">@include('theme::partials.sf-icon', ['name' => 'address', 'size' => 24])</span>
            <div>
                <h3 class="sf-contact-card__title">{{ \App\Modules\Theme\Components\SectionProps::text($props, 'address_label', __('storefront.contact_address')) }}</h3>
                <p class="sf-contact-card__text">{{ $props['address'] }}</p>
@if (\App\Modules\Theme\Components\SectionProps::text($props, 'hours') !== '')
                <p class="sf-contact-card__note">{{ $props['hours'] }}</p>
@endif
            </div>
        </li>
@endif
    </ul>
@if ($sfMap !== null)
    @include('theme::partials.sf-map-open', ['open' => \App\Modules\Theme\Components\MapLink::open($sfMap, is_string($props['address'] ?? null) ? $props['address'] : null)])
    @include('theme::partials.sf-map-load', ['src' => $sfMap, 'title' => ($props['heading'] ?? '') ?: __('storefront.map'), 'box' => 'sf-map', 'focus' => $sfHid])
@endif
</section>
@else
@php($sfMapPlain = \App\Modules\Shared\Support\SafeLink::href($props['map_embed'] ?? null, config('cms.map_hosts')))
@php($sfHidPlain = $sfMapPlain === null || empty($props['heading']) ? null : 'sf-map-h-'.substr(md5($sfMapPlain.$props['heading']), 0, 8).\App\Modules\Theme\Components\MapLink::seq())
<section class="contact">
    @if (! empty($props['heading']))
        <h2 class="contact__heading"@if ($sfHidPlain !== null) id="{{ $sfHidPlain }}"@endif>{{ $props['heading'] }}</h2>
    @endif
    @if (! empty($props['address']))
        <p class="contact__address">{{ $props['address'] }}</p>
    @endif
    @if (! empty($sfPhone))
        {{-- The number shows as the site wrote it ("0915 66 83 83"); the link dials its digits only. tel: is
             built INSIDE {{ }} never as a "tel:{{ … }}" prefix outside the braces. --}}
        <a class="contact__phone" href="{{ $sfTel }}"{!! \App\Modules\Shared\Support\BuilderPreview::field('phone') !!}>{{ $sfPhone }}</a>
    @endif@if (is_string($props['zalo'] ?? null) && ($sfZalo = \App\Modules\Theme\Components\ButtonLink::zalo($props['zalo'])) !== null)
        <a class="contact__zalo" href="{{ $sfZalo }}" target="_blank" rel="noopener">{{ \App\Modules\Theme\Components\SectionProps::text($props, 'zalo_label', 'Zalo') }}<span class="sr-only"> {{ __('storefront.new_tab') }}</span></a>
    @endif
    @if (! empty($sfEmail))
        <a class="contact__email" href="{{ $sfMailHref }}"{!! \App\Modules\Shared\Support\BuilderPreview::field('email') !!}>{{ $sfEmail }}</a>
    @endif
    @if ($sfMapPlain !== null)
        {{-- Tenant's own map embed URL (scheme-checked at save, host-checked here against cms.map_hosts);
             it loads only when the visitor presses the placeholder's button, in the same fixed box (no CLS). --}}
        @include('theme::partials.sf-map-open', ['open' => \App\Modules\Theme\Components\MapLink::open($sfMapPlain, is_string($props['address'] ?? null) ? $props['address'] : null)])
        @include('theme::partials.sf-map-load', ['src' => $sfMapPlain, 'title' => ($props['heading'] ?? '') ?: __('storefront.map'), 'box' => 'contact__map', 'focus' => $sfHidPlain])
    @endif
</section>
@endif
