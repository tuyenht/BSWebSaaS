{{-- The product groups, opened from one button ($rwProducts: DrawerProducts::groups); each leads to its own page. --}}
<details class="sf-rw__pop{{ $rwEnd ? ' sf-rw__pop--end' : '' }}">
    <summary class="sf-rw__btn">@include('theme::partials.sf-icon', ['name' => 'menu', 'size' => 20])<span>{{ __('storefront.product_groups') }}</span>@include('theme::partials.sf-icon', ['name' => 'chevron', 'size' => 16])</summary>
    <ul class="sf-rw__panel" role="list">
        @foreach ($rwProducts['items'] as $rwGroup)
        <li><a class="sf-rw__option" href="{{ $rwGroup['url'] }}"@if (! empty($rwGroup['active'])) aria-current="page"@endif>{{ $rwGroup['label'] }}</a></li>
        @endforeach
        <li><a class="sf-rw__option" href="{{ $rwProducts['url'] }}">{{ __('storefront.products_all') }}</a></li>
    </ul>
</details>
