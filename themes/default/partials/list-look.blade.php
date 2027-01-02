{{--
    The cards of the list layouts that are not a card grid, on the shared list page (partials/list-grid).
    `look`: photo (rows with a small photo), large (two columns, large photos) or price (product rows with a
    price column). `items` are the list's cards; `firstPhoto` is the index of the card whose photo is high
    priority. Price and stock come only from the card's `offer` (CatalogMode::offer) through sf-offer.
    `askPrice`: the website offers a way to ask, so a product with no price says its price is on request,
    unless a block of the website stands in place of that sentence on the product's page (`ask` of the card).
    The title link is the card's one link and is stretched over the whole card.
--}}
@php
    $sfSizes = match ($look) {
        'photo' => '(min-width:640px) 12rem, 6.5rem',
        'large' => '(min-width:80rem) 37.25rem, (min-width:1024px) calc((100vw - 5.5rem)/2), (min-width:640px) calc((100vw - 4rem)/2), calc(100vw - 2rem)',
        default => '(min-width:1024px) 14rem, (min-width:640px) 12rem, 6.5rem',
    };
    $sfFrame = $look === 'large' ? '8x5' : '4x3';
@endphp
<ul class="sf-catlist sf-catlist--{{ $look }}">
@foreach ($items as $index => $card)
@php
    $sfUrl = \App\Modules\Shared\Support\SafeLink::href($card['url'] ?? null);
    $sfNoPhoto = \App\Modules\Shared\Support\SafeLink::href($card['image'] ?? null) === null;
    $sfExcerpt = (string) ($card['excerpt'] ?? '');
    $sfLabel = (string) ($card['label'] ?? '');
    $sfDate = (string) ($card['date'] ?? '');
    $sfCode = (string) ($card['sku'] ?? '');
    $sfSpecs = $card['specs'] ?? [];
    $sfOffer = is_array($card['offer'] ?? null) ? $card['offer'] : null;
    $sfAsk = ($askPrice ?? false) && ($card['ask'] ?? true) && ($sfOffer['price'] ?? '') === '';
@endphp
    <li class="sf-catlist__item">
        <div class="sf-catlist__photo sf-card__frame sf-card__frame--{{ $sfFrame }}{{ $sfNoPhoto ? ' sf-nopic' : '' }}">
            @include('theme::partials.sf-img', ['src' => $card['image'] ?? null, 'srcset' => $card['srcset'] ?? null, 'sizes' => $sfSizes, 'w' => 960, 'h' => $look === 'large' ? 600 : 720, 'priority' => $index === $firstPhoto ? 'high' : 'lazy', 'class' => 'sf-card__img'])
        </div>
        <div class="sf-catlist__body">
@if ($look === 'price' && $sfCode !== '')
            <p class="sf-catlist__meta">{{ __('storefront.search.suggest_sku', ['sku' => $sfCode]) }}</p>
@elseif ($look === 'photo' && ($sfLabel !== '' || $sfDate !== ''))
            <p class="sf-catlist__meta">{{ $sfLabel }}@if ($sfLabel !== '' && $sfDate !== '') · @endif{{ '' }}@if ($sfDate !== '')<time datetime="{{ $card['datetime'] ?? '' }}">{{ $sfDate }}</time>@endif</p>
@elseif ($look === 'large' && $sfLabel !== '')
            <p class="sf-catlist__meta">{{ $sfLabel }}</p>
@endif
            <h2 class="sf-catlist__title">@if ($sfUrl !== null)<a class="sf-catlist__link" href="{{ $sfUrl }}">{{ $card['title'] ?? '' }}</a>@else{{ $card['title'] ?? '' }}@endif</h2>
@if ($sfExcerpt !== '')
            <p class="sf-catlist__sum">{{ $sfExcerpt }}</p>
@endif
@if ($look === 'price' && $sfSpecs !== [])
            <dl class="sf-catlist__specs">
@foreach ($sfSpecs as $sfSpec)
                <div><dt>{{ $sfSpec['name'] }}</dt><dd>{{ $sfSpec['value'] }}</dd></div>
@endforeach
            </dl>
@endif
@if ($look === 'large' && $sfDate !== '')
            <p class="sf-catlist__date"><time datetime="{{ $card['datetime'] ?? '' }}">{{ $sfDate }}</time></p>
@endif
        </div>
@if ($look === 'price' && ($sfAsk || $sfOffer !== null))
        <div class="sf-catlist__offer">
@if ($sfAsk)
            <p class="sf-catlist__ask">{{ __('storefront.price_on_request') }}</p>
@endif
@if ($sfOffer !== null)
            @include('theme::partials.sf-offer', ['offer' => $sfOffer, 'base' => 'sf-catlist__'])
@endif
        </div>
@endif
    </li>
@endforeach
</ul>
