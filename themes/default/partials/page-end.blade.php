{{--
    The end of a page that has no footer («Không chân trang»). What every page of a website must carry stays:
    the platform's block and line on a free-trial website, the links to the privacy and terms pages and to
    the cookie choice, and after them what the footer prints last on any other page (the contact buttons,
    the visit counter, the consent dialog).
--}}
@if (! empty($trial['ad']))
@include('theme::partials.trial-ad')
@endif
@php($sfEnd = trim(view('theme::partials.consent-links', ['lang' => $lang ?? 'vi'])->render()))
@if ($sfEnd !== '' || ! empty($trial['line']))
<footer class="sf-page-end">
{!! $sfEnd !!}
@if (! empty($trial['line']))
@include('theme::partials.trial-line')
@endif
</footer>
@endif
@php($sfChat = app(\App\Modules\Storefront\Tracking\ChatWidget::class)->take())
@include('theme::partials.floating-contact')
@include('theme::partials.web-analytics')
@include('theme::partials.consent')
