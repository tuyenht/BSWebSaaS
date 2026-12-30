{{--
    A page with nothing of the site's content to show, in the same header, footer and menus as every
    page of the site: the 404 page, and the page of a site that is not open (being set up, suspended,
    closed — Storefront\Support\SiteStatePage). One message, centred: an icon in a soft brand circle,
    the "404" for a missing page, the page's single h1, a line of help, then a row of buttons
    ($notice.actions: on the 404 page "home" then the site's contact page when it names one, labelled
    with the site's own name; on a site that is not open one button, reload or the site's public
    email), then the main menu's first links ($suggestions, 404 only; left out when there are none).
    A website under maintenance adds the reopen time under the line of help ($notice.when) and its
    public phone and email under the button ($notice.contacts); an empty line of help is left out.
    $notice absent = the 404 page. Nothing here names a tenant. On the 404 page, while the site has
    search ($search, PageChrome), the site search box comes under the line of help, before the buttons;
    the line of help then also points to the search and the links below, but only while both are shown.
--}}
@php($sfMissing = ! isset($notice))
@php($notice ??= [
    'icon' => 'compass',
    'code' => '404',
    'heading' => __('storefront.not_found.heading'),
    'text' => __('storefront.not_found.message'),
    'actions' => array_values(array_filter([
        ['href' => $homeUrl ?? '/', 'icon' => null, 'kind' => 'home', 'label' => __('storefront.not_found.home')],
        empty($contactUrl) ? null : [
            'href' => $contactUrl,
            'icon' => null,
            'kind' => 'contact',
            'label' => trim(__('storefront.not_found.contact', ['name' => data_get($brand ?? null, 'name') ?: ''])),
        ],
    ])),
])
@php($noticeActions = $notice['actions'] ?? (empty($notice['action']) ? [] : [$notice['action']]))
<!doctype html>
<html lang="{{ $lang ?? 'vi' }}"{!! ($dir ?? 'ltr') === 'rtl' ? ' dir="rtl"' : '' !!}{!! empty($motionOff) ? '' : ' data-motion="off"' !!}>
<head>
@include('theme::partials.head')
</head>
<body>
    <a class="sf-skip" href="#noi-dung">{{ __('storefront.skip_to_content') }}</a>
@include('theme::partials.consent-bar')
    @include('theme::partials.header', ['menu' => $menu ?? [], 'brand' => $brand ?? null])
    <main class="sf-404" id="noi-dung" tabindex="-1">
        <div class="sf-404__inner">
            <div class="sf-404__icon" aria-hidden="true">@include('theme::partials.sf-notice-icon', ['name' => $notice['icon'], 'size' => 30])</div>
@if (! empty($notice['code']))
            <p class="sf-404__code">{{ $notice['code'] }}</p>
@endif
            <h1 class="sf-404__title">{{ $notice['heading'] }}</h1>
@if (($notice['text'] ?? '') !== '')
            <p class="sf-404__text">{{ $notice['text'] }}@if ($sfMissing && ! empty($search) && ! empty($suggestions)) {{ __('storefront.not_found.hint') }}@endif</p>
@endif
@if (! empty($notice['when']))
            <p class="sf-404__when">{{ $notice['when'] }}</p>
@endif
@if ($sfMissing && ! empty($search))
            <div class="sf-404__search">
                @include('theme::partials.sf-search-field', ['action' => $search, 'id' => 'sf-404-q', 'label' => __('storefront.search.field'), 'small' => true])
            </div>
@endif
@if ($noticeActions !== [])
            <div class="sf-404__actions">
@foreach ($noticeActions as $action)
                <a class="sf-404__btn{{ empty($action['kind']) ? '' : ' sf-404__btn--'.$action['kind'] }}" href="{{ $action['href'] }}">@if (! empty($action['icon']))@include('theme::partials.sf-notice-icon', ['name' => $action['icon'], 'size' => 20, 'stroke' => 2])@endif{{ $action['label'] }}</a>
@endforeach
            </div>
@endif
@if (! empty($notice['contacts']))
            <ul class="sf-404__contacts">
@foreach ($notice['contacts'] as $contact)
                <li><a class="sf-404__contact" href="{{ $contact['href'] }}">@include('theme::partials.sf-notice-icon', ['name' => $contact['icon'], 'size' => 20, 'stroke' => 2])<span dir="ltr">{{ $contact['label'] }}</span></a></li>
@endforeach
            </ul>
@endif
@if (! empty($suggestions))
            <nav class="sf-404__more" aria-labelledby="sf-404-more">
                <p class="sf-404__more-label" id="sf-404-more">{{ __('storefront.not_found.suggest') }}</p>
                <ul class="sf-404__links">
@foreach ($suggestions as $link)
                    <li><a class="sf-404__link" href="{{ $link['url'] }}">{{ $link['label'] }}</a></li>
@endforeach
                </ul>
            </nav>
@endif
        </div>
    </main>
    @include('theme::partials.footer', ['menu' => $menu ?? [], 'brand' => $brand ?? null])
</body>
</html>
