{{--
    The platform's public price page (owner's board «Bảng giá công khai», c-bang-gia-cong-khai). Both the
    monthly and the yearly prices are in the HTML: each part that differs is printed twice, marked data-bill,
    and the two radio buttons show one of them by CSS alone. What it prints is PricePageContent's; it is
    kept as a whole page, so nothing here may depend on who is asking.
--}}
@use('App\Modules\Admin\Support\PricePage')
@extends('admin::price-page-frame')
@section('head')
    <meta name="description" content="{{ $description }}">
    <link rel="canonical" href="{{ PricePage::url($locale) }}">
    @foreach (PricePage::urls() as $language => $address)
        <link rel="alternate" hreflang="{{ $language }}" href="{{ $address }}">
    @endforeach
    <link rel="alternate" hreflang="x-default" href="{{ PricePage::url('vi') }}">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ __('price_page.title', ['brand' => $brand['name']]) }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ PricePage::url($locale) }}">
    <meta property="og:locale" content="{{ $locale === 'vi' ? 'vi_VN' : 'en_US' }}">
    <script type="application/ld+json">{!! $jsonLd !!}</script>
@endsection
@section('main')
    <section class="bp-hero">
        <div class="bp-wrap">
            <h1>{{ __('price_page.heading') }}</h1>
            <p>{{ $lead }}</p>
            @if ($yearly)
                <div class="bp-seg" role="radiogroup" aria-label="{{ __('price_page.billing') }}">
                    <label><input type="radio" name="ky" id="bp-month" value="month" autocomplete="off" checked><span>{{ __('price_page.monthly') }}</span></label>
                    <label><input type="radio" name="ky" id="bp-year" value="year" autocomplete="off"><span>{{ __('price_page.yearly') }}@if ($yearOff !== null)<small>{{ $yearOff }}</small>@endif</span></label>
                </div>
            @endif
            <p class="bp-vat">{{ $vat }}</p>
        </div>
    </section>

    <section class="bp-perks" aria-labelledby="bp-perks-h">
        <div class="bp-wrap">
            <h2 id="bp-perks-h">{{ __('price_page.perks') }}</h2>
            <ul class="bp-perkl">
                @foreach ($perks as $perk)
                    <li>
                        <span class="bp-perki">@include('admin::partials.price-page-icon', ['icon' => $perk['icon']])</span>
                        <div><b>{{ $perk['title'] }}</b><small>{{ $perk['text'] }}</small></div>
                    </li>
                @endforeach
            </ul>
        </div>
    </section>

    <div class="bp-wrap">
        @if ($trial !== null)
            <aside class="bp-trial" aria-labelledby="bp-trial-h">
                <div>
                    <h2 id="bp-trial-h">{{ $trial['name'] }} · {{ __('price_page.free_price') }}</h2>
                    @if ($trial['fit'] !== null)<p>{{ $trial['fit'] }}</p>@endif
                    @if ($trial['limits'] !== null)<p>{{ $trial['limits'] }}</p>@endif
                </div>
                @if ($trial['button'] !== null)
                    <a class="bp-cta" href="{{ $trial['button']['href'] }}">{{ $trial['button']['label'] }}</a>
                @endif
            </aside>
        @endif

        <div class="bp-swipe">
            <span>{{ __('price_page.swipe') }}</span>
            <button type="button" data-bp-step="-1" aria-label="{{ __('price_page.previous') }}" title="{{ __('price_page.previous') }}" hidden>‹</button>
            <button type="button" data-bp-step="1" aria-label="{{ __('price_page.next') }}" title="{{ __('price_page.next') }}" hidden>›</button>
        </div>
        <div class="bp-cards" id="bp-cards" role="list" tabindex="0" aria-label="{{ __('price_page.cards') }}" data-bp-drag>
            @foreach ($cards as $card)
                <div class="bp-card" role="listitem" data-state="{{ $card['state'] }}" @if ($card['popular']) data-popular @endif>
                    <h2>{{ $card['name'] }}@if ($card['badge'] !== null) <span class="bp-badge">{{ $card['badge'] }}</span>@endif</h2>
                    <p class="bp-goal">{{ $card['goal'] }}</p>
                    <p class="bp-price">
                        @foreach (['month', 'year'] as $period)
                            <span data-bill="{{ $period }}"><b>{{ $card[$period] }}</b>@if ($card['per_month']){{ __('price_page.per_month') }}@endif</span>
                        @endforeach
                    </p>
                    <p class="bp-ret">
                        @foreach (['month', 'year'] as $period)<span data-bill="{{ $period }}">{{ $card['separately'][$period] }}</span>@endforeach
                    </p>
                    <p class="bp-psub">
                        @foreach (['month', 'year'] as $period)<span data-bill="{{ $period }}">{{ $card['sub'][$period] }}</span>@endforeach
                    </p>
                    <div>
                        @foreach (['month', 'year'] as $period)
                            @if ($card['button'][$period] !== null)
                                <a class="bp-cta" data-bill="{{ $period }}" href="{{ $card['button'][$period]['href'] }}" aria-label="{{ $card['button'][$period]['aria'] }}">{{ $card['button'][$period]['label'] }}</a>
                            @endif
                        @endforeach
                    </div>
                    <dl class="bp-spec">@foreach ($card['spec'] as [$term, $value])<dt>{{ $term }}</dt><dd>{{ $value }}</dd>@endforeach</dl>
                    <p class="bp-canh">{{ __('price_page.can') }}</p>
                    <ul class="bp-ben">
                        @if ($card['lead'] !== null)
                            <li>@include('admin::partials.price-page-icon', ['icon' => 'check'])<span>{{ $card['lead'] }}</span></li>
                        @endif
                        @foreach ($card['can'] as $line)
                            <li>@include('admin::partials.price-page-icon', ['icon' => 'check'])<span>{{ $line }}</span></li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
        </div>
    </div>

    @if ($free !== [])
        <section class="bp-sec">
            <div class="bp-wrap">
                <h2>{{ __('price_page.free') }}</h2>
                <p class="bp-lead">{{ $freeLead }}</p>
                <div class="bp-adds">
                    @foreach ($free as $feature)
                        <div class="bp-add"><h3>{{ $feature['name'] }}</h3>@if ($feature['text'] !== null)<p>{{ $feature['text'] }}</p>@endif</div>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    <section class="bp-sec">
        <div class="bp-wrap">
            <h2 id="bp-cmp-h">{{ __('price_page.compare') }}</h2>
            <p class="bp-lead">{{ __('price_page.compare_lead') }}</p>
            <div class="bp-tw" role="region" tabindex="0" aria-labelledby="bp-cmp-h" data-bp-drag>
                <table class="bp-tbl">
                    <caption class="bp-vh">{{ __('price_page.compare') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col"><span class="bp-vh">{{ __('price_page.feature') }}</span></th>
                            @foreach ($cards as $card)<th scope="col">{{ $card['name'] }}</th>@endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <th scope="row"><b>{{ $row['name'] }}</b>@if ($row['text'] !== null)<span class="bp-rdesc">{{ $row['text'] }}</span>@endif</th>
                                @foreach ($row['cells'] as $cell)
                                    <td>
                                        @if ($cell['kind'] === 'yes')
                                            @include('admin::partials.price-page-icon', ['icon' => 'check'])<span class="bp-vh">{{ $cell['text'] }}</span>
                                        @else
                                            <span @class(['bp-no' => $cell['kind'] === 'no'])>{{ $cell['text'] }}</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    @if ($addOns !== [] || $packs !== [])
        <section class="bp-sec" aria-labelledby="bp-add-h">
            <div class="bp-wrap">
                <h2 id="bp-add-h">{{ __('price_page.add') }}</h2>
                @if ($addOns !== [])
                    <p class="bp-lead">{{ $addOnLead }}</p>
                    <div class="bp-adds">
                        @foreach ($addOns as $group)
                            <div class="bp-add">
                                <h3>{{ $group['title'] }}</h3>
                                <ul>
                                    @foreach ($group['rows'] as $line)
                                        <li><span>{{ $line['name'] }}@if ($line['text'] !== null)<small class="bp-rdesc">{{ $line['text'] }}</small>@endif</span><b>{{ $line['price'] }}</b></li>
                                    @endforeach
                                </ul>
                            </div>
                        @endforeach
                    </div>
                @endif
                @if ($packs !== [])
                    <h3 class="bp-sub">{{ __('price_page.ai') }}</h3>
                    <p class="bp-lead">{{ __('price_page.ai_lead') }}</p>
                    <div class="bp-adds">
                        @foreach ($packs as $group)
                            <div class="bp-add">
                                <h4>{{ $group['title'] }}</h4>
                                <ul>
                                    @foreach ($group['rows'] as $line)<li><span>{{ $line['name'] }}</span><b>{{ $line['price'] }}</b></li>@endforeach
                                </ul>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>
    @endif

    @if ($services !== [])
        <section class="bp-sec" aria-labelledby="bp-svc-h">
            <div class="bp-wrap">
                <h2 id="bp-svc-h">{{ __('price_page.services') }}</h2>
                <p class="bp-lead">{{ $servicesLead }}</p>
                @foreach ($services as $group)
                    <div class="bp-sg">
                        <h3>{{ $group['title'] }}</h3>
                        <div class="bp-svcs">
                            @foreach ($group['items'] as $service)
                                <article class="bp-svc" @if (count($service['tiers']) > 3) data-wide @endif>
                                    <h4>{{ $service['name'] }}</h4>
                                    <p class="bp-svp"><b>{{ $service['price'] }}</b>{{ $service['unit'] }}</p>
                                    @if ($service['fit'] !== null)<p class="bp-svfit">{{ $service['fit'] }}</p>@endif
                                    @if ($service['can'] !== [])
                                        <ul class="bp-ben">
                                            @foreach ($service['can'] as $line)
                                                <li>@include('admin::partials.price-page-icon', ['icon' => 'check'])<span>{{ $line }}</span></li>
                                            @endforeach
                                        </ul>
                                    @endif
                                    @if ($service['tiers'] !== [])
                                        <dl class="bp-tiers">@foreach ($service['tiers'] as [$level, $price])<div><dt>{{ $level }}</dt><dd>{{ $price }}</dd></div>@endforeach</dl>
                                    @endif
                                    @if ($service['button'] !== null)
                                        <a class="bp-cta" href="{{ $service['button']['href'] }}" aria-label="{{ $service['button']['aria'] }}">{{ $service['button']['label'] }}</a>
                                    @endif
                                </article>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    <section class="bp-sec" aria-labelledby="bp-faq-h">
        <div class="bp-wrap">
            <h2 id="bp-faq-h">{{ __('price_page.faq') }}</h2>
            <div class="bp-faq">
                @foreach ($faq as $entry)
                    <details><summary>{{ $entry['q'] }}</summary><p>{{ $entry['a'] }}</p></details>
                @endforeach
            </div>
        </div>
    </section>
@endsection
