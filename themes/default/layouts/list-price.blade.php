{{-- Category list as product rows with a price column (list template "list-price"): the shared list layout.
     Empty, it speaks of products on either path of the controller. --}}
@include('theme::partials.list-grid', ['kind' => 'product', 'listVariant' => 'price', 'emptyKey' => $emptyKey ?? 'storefront.no_products'])
